<?php

namespace App\Services;

use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Measurement;
use App\Models\Project;
use App\Models\Quote;
use App\Models\WorkHour;
use App\Support\LaborTeam;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Frais classés par chantier. Un chantier regroupe un ou plusieurs devis acceptés
 * et toutes leurs factures (acompte, situation, solde…), ou des factures faites sans
 * devis. Chaque devis accepté a d'abord son propre chantier ; on peut le rattacher
 * au chantier d'un autre devis du même client. Les frais se notent à tout moment.
 * Les frais sans chantier (outillage, carburant…) sont des « frais généraux ».
 */
class JobCostService
{
    /** Un devis devient un chantier (frais possibles) dès qu'il est accepté ou facturé. */
    public function isJob(Quote $quote): bool
    {
        return $quote->status === 'accepted' || $quote->invoices()->whereIn('status', Invoice::ISSUED)->exists();
    }

    /** Chantier d'un devis (créé à la première demande). */
    public function projectForQuote(Quote $quote): Project
    {
        if ($quote->project_id && $quote->project) {
            return $quote->project;
        }

        return DB::transaction(function () use ($quote) {
            $project = Project::query()->create([
                'client_id' => $quote->client_id,
                'worksite_id' => $quote->worksite_id,
                'title' => mb_substr(trim((string) $quote->title) ?: 'Devis '.$quote->number, 0, 160),
            ]);
            $quote->forceFill(['project_id' => $project->id])->saveQuietly();
            Invoice::query()->where('quote_id', $quote->id)->whereNull('project_id')->update(['project_id' => $project->id]);
            Expense::query()->where('quote_id', $quote->id)->whereNull('project_id')->update(['project_id' => $project->id]);
            $quote->setRelation('project', $project);

            return $project;
        });
    }

    /** Chantier d'une facture : celui de son devis, sinon le sien. */
    public function projectForInvoice(Invoice $invoice): Project
    {
        if ($invoice->project_id && $invoice->project) {
            return $invoice->project;
        }
        if ($invoice->quote_id && $invoice->quote) {
            $project = $this->projectForQuote($invoice->quote);
        } else {
            $project = Project::query()->create([
                'client_id' => $invoice->client_id,
                'worksite_id' => $invoice->worksite_id,
                'title' => mb_substr(trim((string) $invoice->title) ?: 'Facture '.($invoice->number ?? ''), 0, 160),
            ]);
            Expense::query()->whereNull('project_id')->whereNull('quote_id')->where('invoice_id', $invoice->id)->update(['project_id' => $project->id]);
        }
        $invoice->forceFill(['project_id' => $project->id])->saveQuietly();
        $invoice->setRelation('project', $project);

        return $project;
    }

    /**
     * Range un devis (et ses factures, et ses frais) dans un autre chantier du même client.
     * $target null : le devis repart dans son propre chantier.
     */
    public function attachQuote(Quote $quote, ?Project $target): Project
    {
        return DB::transaction(function () use ($quote, $target) {
            $old = $this->projectForQuote($quote);
            // Déjà seul dans son chantier : « à part » ne change rien (et garde son nom).
            if ($target === null && ! $old->quotes()->whereKeyNot($quote->id)->exists()
                && ! $old->invoices()->where(fn ($q) => $q->whereNull('quote_id')->orWhere('quote_id', '!=', $quote->id))->exists()) {
                return $old;
            }
            $target ??= Project::query()->create([
                'client_id' => $quote->client_id, 'worksite_id' => $quote->worksite_id,
                'title' => mb_substr(trim((string) $quote->title) ?: 'Devis '.$quote->number, 0, 160),
            ]);
            if ($target->is($old)) {
                return $old;
            }
            $quote->forceFill(['project_id' => $target->id])->saveQuietly();
            Invoice::query()->where('quote_id', $quote->id)->update(['project_id' => $target->id]);
            Expense::query()->where('quote_id', $quote->id)->update(['project_id' => $target->id]);
            $this->dropIfEmpty($old, $target);

            return $target;
        });
    }

    /** Même chose pour une facture faite sans devis. */
    public function attachInvoice(Invoice $invoice, ?Project $target): Project
    {
        return DB::transaction(function () use ($invoice, $target) {
            $old = $this->projectForInvoice($invoice);
            if ($target === null && ! $old->quotes()->exists() && ! $old->invoices()->whereKeyNot($invoice->id)->exists()) {
                return $old;
            }
            $target ??= Project::query()->create([
                'client_id' => $invoice->client_id, 'worksite_id' => $invoice->worksite_id,
                'title' => mb_substr(trim((string) $invoice->title) ?: 'Facture '.$invoice->number, 0, 160),
            ]);
            if ($target->is($old)) {
                return $old;
            }
            $invoice->forceFill(['project_id' => $target->id])->saveQuietly();
            Expense::query()->whereNull('quote_id')->where('invoice_id', $invoice->id)->update(['project_id' => $target->id]);
            $this->dropIfEmpty($old, $target);

            return $target;
        });
    }

    /** Autres chantiers du même client, pour y rattacher un devis ou une facture. */
    public function otherProjects(?int $clientId, Project $except): Collection
    {
        return $clientId
            ? Project::query()->where('client_id', $clientId)->whereKeyNot($except->id)->latest('id')->get()
            : collect();
    }

    /**
     * Chantiers en cours ou facturés, du plus récent au plus ancien.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function jobs(?string $search = null): Collection
    {
        $this->ensureProjects();

        $projects = Project::query()
            ->with(['client', 'worksite', 'quotes', 'invoices', 'expenses', 'workHours'])
            ->when($search, function ($query) use ($search) {
                $query->where(fn ($w) => $w->where('title', 'like', '%'.$search.'%')
                    ->orWhereHas('client', fn ($c) => $c->search($search))
                    ->orWhereHas('quotes', fn ($q) => $q->search($search))
                    ->orWhereHas('invoices', fn ($i) => $i->search($search)));
            })
            ->get();

        return $projects
            ->map(fn (Project $p) => $this->summaryOf($p))
            ->filter(fn (array $job) => $job['quotes']->isNotEmpty() || $job['invoices']->isNotEmpty())
            ->sortByDesc('last')
            ->values();
    }

    /** Devis acceptés et factures émises sans chantier encore : rangés maintenant. */
    public function ensureProjects(?int $clientId = null): void
    {
        $billedQuoteIds = Invoice::query()->whereIn('status', Invoice::ISSUED)->whereNotNull('quote_id')->pluck('quote_id')->unique();
        Quote::query()->whereNull('project_id')
            ->when($clientId, fn ($q) => $q->where('client_id', $clientId))
            ->where(fn ($q) => $q->where('status', 'accepted')->orWhereIn('id', $billedQuoteIds))
            ->get()->each(fn (Quote $q) => $this->projectForQuote($q));
        Invoice::query()->whereNull('project_id')->whereIn('status', Invoice::ISSUED)->where('kind', '!=', 'credit')
            ->when($clientId, fn ($q) => $q->where('client_id', $clientId))
            ->get()->each(fn (Invoice $i) => $this->projectForInvoice($i));
    }

    /** Un chantier, avec ses frais (du plus récent au plus ancien). */
    public function job(Project $project): array
    {
        $project->load([
            'client', 'worksite', 'quotes', 'invoices',
            'expenses' => fn ($q) => $q->with('invoice', 'quote')->latest('spent_on')->latest('id'),
            'workHours' => fn ($q) => $q->latest('worked_on')->latest('id'),
        ]);

        return $this->summaryOf($project) + ['expenses' => $project->expenses, 'work_hours' => $project->workHours];
    }

    /**
     * Rentabilité : prévu (d'après le métré des devis acceptés) et réel (frais et heures
     * saisis), montants HT. Le prévu n'existe que si un devis a été préparé depuis un métré.
     *
     * @param  array<string, mixed>  $job  résultat de job()
     * @return array<string, mixed>
     */
    public function profitability(array $job): array
    {
        $team = app(LaborTeam::class);
        $calculator = app(MeasurementCalculator::class);
        $measurementIds = $job['quotes']->pluck('measurement_id')->filter()->unique()->values();
        $measurements = $measurementIds->isEmpty() ? collect() : Measurement::query()->whereIn('id', $measurementIds)->get();

        $plannedHours = 0.0;
        $plannedMaterials = 0;
        $materialsPriced = false;
        foreach ($measurements as $measurement) {
            $result = $calculator->calculate((array) $measurement->data);
            $plannedHours += $result['time']['hours'];
            $plannedMaterials += $result['cost'];
            $materialsPriced = $materialsPriced || collect($result['materials'])->contains(fn ($m) => ! $m['option'] && $m['cost'] !== null);
        }

        $sale = (int) $job['planned'];
        $rate = $team->averageRate();
        $plannedLabor = $rate !== null ? (int) round($plannedHours * $rate) : null;
        $planned = $measurements->isNotEmpty() ? [
            'hours' => MeasurementCalculator::round($plannedHours),
            'materials' => $materialsPriced ? $plannedMaterials : null,
            'labor' => $plannedHours > 0 ? $plannedLabor : null,
        ] : null;
        if ($planned) {
            $planned['margin'] = $sale - (int) $planned['materials'] - (int) $planned['labor'];
        }

        $real = [
            'hours' => MeasurementCalculator::round((float) $job['hours']),
            'costs' => (int) $job['expenses_total'],
            'labor' => (int) $job['labor'],
        ];
        $real['margin'] = $sale - $real['costs'] - $real['labor'];

        return [
            'sale' => $sale,
            'planned' => $planned,
            'real' => $real,
            'rate' => $rate,
            'missing_rates' => (int) $job['labor_missing'],
            'measurements' => $measurements,
            'gap' => $planned ? $real['margin'] - $planned['margin'] : null,
        ];
    }

    /** Chantier d'une facture (pour la section « Frais » de la page facture). */
    public function forInvoice(Invoice $invoice): array
    {
        return $this->job($this->projectForInvoice($invoice));
    }

    /** Frais généraux : sans chantier. */
    public function general(): array
    {
        $expenses = Expense::query()->whereNull('project_id')->whereNull('quote_id')->whereNull('invoice_id')->latest('spent_on')->latest('id')->get();

        return [
            'expenses' => $expenses,
            'expenses_total' => (int) $expenses->sum(fn (Expense $e) => $e->amountHt()),
            'expenses_ttc' => (int) $expenses->sum('amount_ttc'),
        ];
    }

    /** @return array<string, mixed> */
    private function summaryOf(Project $project): array
    {
        $quotes = $project->quotes->where('status', 'accepted')->sortBy('id')->values();
        $invoices = $project->invoices->whereIn('status', Invoice::ISSUED)->where('kind', '!=', 'credit')->sortBy('id')->values();
        $expenses = $project->expenses;

        $invoiced = (int) $invoices->sum('total_ht');
        // Prévu : les devis acceptés, plus les factures faites sans devis.
        $planned = (int) $quotes->sum('total_ht') + (int) $invoices->whereNull('quote_id')->sum('total_ht');
        $planned = max($planned, $invoiced);
        $costs = (int) $expenses->sum(fn (Expense $e) => $e->amountHt());
        // Les mêmes montants TTC (ce qui est réellement encaissé et payé) : affichés au gérant.
        $invoicedTtc = (int) $invoices->sum('total_ttc');
        $plannedTtc = max((int) $quotes->sum('total_ttc') + (int) $invoices->whereNull('quote_id')->sum('total_ttc'), $invoicedTtc);
        $costsTtc = (int) $expenses->sum('amount_ttc');
        $first = $quotes->first() ?? $invoices->first() ?? $project->quotes->first();
        $hours = $project->workHours;

        return [
            'key' => 'chantier-'.$project->id,
            'project' => $project,
            'client' => $project->client,
            'title' => $project->title,
            'address' => $project->worksite?->fullAddress(),
            'quotes' => $quotes,
            'invoices' => $invoices,
            'numbers' => $invoices->pluck('number')->filter()->implode(', '),
            'planned' => $planned,
            'invoiced' => $invoiced,
            'billed' => $invoiced > 0,
            'fully' => $invoiced > 0 && $invoiced >= $planned,
            'percent' => $planned > 0 ? min(100, (int) round($invoiced * 100 / $planned)) : 100,
            'expenses_total' => $costs,
            'expenses_count' => $expenses->count(),
            'remaining' => $invoiced - $costs,
            'expected' => $planned - $costs,
            'invoiced_ttc' => $invoicedTtc,
            'planned_ttc' => $plannedTtc,
            'expenses_ttc' => $costsTtc,
            'remaining_ttc' => $invoicedTtc - $costsTtc,
            'expected_ttc' => $plannedTtc - $costsTtc,
            'franchise' => $first ? $first->isFranchise() : true,
            // Heures passées et leur coût (HT, au coût horaire de chaque personne).
            'hours' => (float) $hours->sum('hours'),
            'labor' => (int) $hours->sum(fn (WorkHour $h) => (int) $h->cost()),
            'labor_missing' => $hours->filter(fn (WorkHour $h) => $h->hourly_cost === null)->count(),
            'last' => $invoices->max('issue_date') ?? $quotes->max('accepted_at') ?? $project->updated_at,
            'url' => route('expenses.project', $project),
        ];
    }

    /** Ancien chantier vidé : ses frais restants suivent dans le nouveau, puis il disparaît. */
    private function dropIfEmpty(Project $project, Project $target): void
    {
        if (! $project->quotes()->exists() && ! $project->invoices()->exists()) {
            $project->expenses()->update(['project_id' => $target->id]);
            $project->workHours()->update(['project_id' => $target->id]);
            $project->delete();
        }
    }
}
