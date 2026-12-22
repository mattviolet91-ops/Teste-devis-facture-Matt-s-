<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ProvidesEditorData;
use App\Http\Requests\InvoiceRequest;
use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Project;
use App\Models\Quote;
use App\Services\ActivityLogger;
use App\Services\CatalogKeeper;
use App\Services\InvoiceService;
use App\Services\JobCostService;
use App\Services\Settings;
use App\Support\ListSort;
use App\Support\Money;
use App\Support\Percent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class InvoiceController extends Controller
{
    use ProvidesEditorData;

    public const FILTERS = [
        'all' => 'Toutes',
        'draft' => 'Brouillons',
        'unpaid' => 'À encaisser',
        'overdue' => 'En retard',
        'paid' => 'Payées',
        'credit' => 'Avoirs',
        'cancelled' => 'Annulées',
    ];

    /** Tris de la liste : libellé, sens au premier choix, ordre décrit dans chaque sens. */
    public const SORTS = [
        'recent' => ['label' => 'Récentes', 'dir' => 'desc', 'desc' => 'dernières modifiées d\'abord', 'asc' => 'plus anciennes modifications d\'abord'],
        'date' => ['label' => 'Date de facture', 'dir' => 'desc', 'desc' => 'plus récentes d\'abord', 'asc' => 'plus anciennes d\'abord'],
        'echeance' => ['label' => 'Échéance', 'dir' => 'asc', 'asc' => 'échéance la plus proche d\'abord', 'desc' => 'échéance la plus lointaine d\'abord'],
        'reste' => ['label' => 'Reste à payer', 'dir' => 'desc', 'desc' => 'le plus à encaisser d\'abord', 'asc' => 'le moins à encaisser d\'abord'],
        'montant' => ['label' => 'Montant', 'dir' => 'desc', 'desc' => 'du plus élevé au plus faible', 'asc' => 'du plus faible au plus élevé'],
        'client' => ['label' => 'Client A → Z', 'labels' => ['asc' => 'Client A → Z', 'desc' => 'Client Z → A'], 'dir' => 'asc', 'asc' => 'clients de A à Z', 'desc' => 'clients de Z à A'],
    ];

    public function __construct(private readonly InvoiceService $invoices) {}

    public function index(Request $request): View
    {
        $request->session()->put('documents_tab', 'invoices');
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(array_keys(self::FILTERS))],
        ]);
        $filters['status'] ??= 'all';
        $sort = ListSort::from($request, 'invoices', self::SORTS);

        $invoices = Invoice::query()
            ->visibleTo($request->user())
            ->with(['client', 'creator', 'quote.client'])
            ->when($filters['q'] ?? null, fn ($query, $q) => $query->search($q))
            ->when($filters['status'], fn ($query, $status) => match ($status) {
                'draft' => $query->where('status', 'draft'),
                'unpaid' => $query->invoices()->whereIn('status', Invoice::OPEN),
                'overdue' => $query->overdue(),
                'paid' => $query->invoices()->where('status', 'paid'),
                'credit' => $query->credits(),
                'cancelled' => $query->where('status', 'cancelled'),
                // Liste principale : sans les factures annulées ni leurs avoirs.
                default => $query->where('status', '!=', 'cancelled')
                    ->where(fn ($q) => $q->where('kind', '!=', 'credit')->orWhereNull('cancels_id')),
            })
            ->tap(function (Builder $query) use ($sort) {
                // Reste à payer : factures envoyées ou payées en partie (brouillons, payées, annulées et
                // avoirs comptent pour 0). Sans date (brouillon) : la date de modification, comme dans la
                // liste. Sans client ou sans échéance : en dernier.
                match ($sort->key) {
                    'date' => $query->orderByRaw('COALESCE(issue_date, updated_at) '.$sort->dir),
                    'echeance' => $query->orderByRaw('due_date IS NULL')->orderBy('due_date', $sort->dir),
                    'reste' => $query->orderByRaw('CASE WHEN kind <> ? AND status IN (?, ?) THEN total_ttc - amount_paid ELSE 0 END '.$sort->dir, ['credit', ...Invoice::OPEN]),
                    'montant' => $query->orderBy('total_ttc', $sort->dir),
                    'client' => $query->orderByRaw('client_id IS NULL')->orderBy(Client::sortNameOf('invoices.client_id'), $sort->dir),
                    default => $query->orderBy('updated_at', $sort->dir),
                };
                $query->orderBy('id', $sort->dir);
            })
            ->paginate(25)
            ->withQueryString();

        return view('invoices.index', compact('invoices', 'filters', 'sort'));
    }

    public function create(Request $request, Settings $settings): View
    {
        $client = $request->integer('client') ? Client::query()->find($request->integer('client')) : null;
        $invoice = $this->invoices->blank($client?->id, $client?->worksites()->value('id'));

        return view('invoices.edit', ['invoice' => $invoice] + $this->editorData($invoice, $settings));
    }

    public function store(InvoiceRequest $request, CatalogKeeper $keeper): RedirectResponse
    {
        $invoice = $this->invoices->saveDraft($this->invoices->blank(), $request->invoiceAttributes(), $request->lines());
        $this->applyProject($invoice, $request->input('project'));
        ActivityLogger::log('invoice.created', 'Facture créée (brouillon)', $invoice);
        $kept = $request->user()?->canOpen('catalog.create') ? $keeper->keep($invoice, $request->keepInCatalog()) : '';

        return redirect()->route('invoices.show', $invoice)->with('status', trim('Brouillon enregistré. '.$kept));
    }

    public function show(Invoice $invoice): View
    {
        $invoice->load(['client', 'worksite', 'lines', 'quote', 'cancels', 'corrects', 'creditNote', 'correction', 'payments']);

        $history = ActivityLog::query()
            ->where('subject_type', $invoice->getMorphClass())
            ->where('subject_id', $invoice->id)
            ->latest('id')
            ->limit(20)
            ->get();

        return view('invoices.show', [
            'invoice' => $invoice,
            'totals' => $this->invoices->breakdown($invoice),
            'problems' => $invoice->isDraft() ? $this->invoices->sendingProblems($invoice) : [],
            'history' => $history,
        ]);
    }

    public function edit(Invoice $invoice, Settings $settings): View|RedirectResponse
    {
        if (! $invoice->isDraft() || $invoice->isCredit()) {
            return redirect()->route('invoices.show', $invoice)
                ->with('status', 'Une facture envoyée ne se modifie plus directement : utilisez « Modifier » (avoir + facture corrigée).');
        }

        return view('invoices.edit', ['invoice' => $invoice->load('lines')] + $this->editorData($invoice, $settings));
    }

    public function update(InvoiceRequest $request, Invoice $invoice, CatalogKeeper $keeper): RedirectResponse
    {
        abort_unless($invoice->isDraft() && ! $invoice->isCredit(), 403, 'Seul un brouillon peut être modifié.');

        $this->invoices->saveDraft($invoice, $request->invoiceAttributes(), $request->lines());
        $this->applyProject($invoice, $request->input('project'));
        ActivityLogger::log('invoice.updated', 'Brouillon de facture modifié', $invoice);
        $kept = $request->user()?->canOpen('catalog.create') ? $keeper->keep($invoice, $request->keepInCatalog()) : '';

        return redirect()->route('invoices.show', $invoice)->with('status', trim('Brouillon enregistré. '.$kept));
    }

    /**
     * Facture sans devis : rangée dans le chantier choisi (une nouvelle facture n'est pas
     * forcément un nouveau chantier). Une facture de devis suit toujours son devis.
     */
    private function applyProject(Invoice $invoice, ?string $choice): void
    {
        if ($invoice->quote_id || $choice === null || $choice === '') {
            return;
        }
        $jobs = app(JobCostService::class);
        if ($choice === 'new') {
            // Chantier à part, créé tout de suite : le choix est retrouvé en rouvrant le brouillon.
            $invoice->project_id ? $jobs->attachInvoice($invoice, null) : $jobs->projectForInvoice($invoice);

            return;
        }
        $project = Project::query()->where('client_id', $invoice->client_id)->find((int) $choice);
        if (! $project || $project->id === $invoice->project_id) {
            return;
        }
        $invoice->project_id
            ? $jobs->attachInvoice($invoice, $project)
            : $invoice->forceFill(['project_id' => $project->id])->saveQuietly();
    }

    public function destroy(Invoice $invoice): RedirectResponse
    {
        abort_unless($invoice->isDraft(), 403, 'Seul un brouillon peut être supprimé : une facture envoyée est conservée.');

        $invoice->delete();
        ActivityLogger::log('invoice.deleted', 'Brouillon de facture mis à la corbeille', $invoice);

        return redirect()->route('invoices.index')->with('status', 'Brouillon placé dans la corbeille.');
    }

    public function send(Invoice $invoice): RedirectResponse
    {
        abort_unless($invoice->isDraft(), 403);

        $problems = $this->invoices->sendingProblems($invoice->load('lines'));
        if ($problems !== []) {
            return back()->withErrors(['send' => $problems[0]]);
        }

        $this->invoices->send($invoice);

        return redirect()->route('invoices.show', $invoice)->with('status', "Facture {$invoice->number} marquée comme envoyée.");
    }

    /** « Modifier » une facture envoyée : avoir d'annulation + brouillon corrigé. */
    public function correct(Invoice $invoice): RedirectResponse
    {
        abort_unless($invoice->isCorrectable(), 403);

        $number = $invoice->number;
        $draft = $this->invoices->correct($invoice);

        return redirect()->route('invoices.edit', $draft)
            ->with('status', "Avoir {$invoice->creditNote()->value('number')} émis pour annuler la facture {$number}. Corrigez la facture ci-dessous : elle recevra un nouveau numéro à l'envoi.");
    }

    public function cancel(Request $request, Invoice $invoice): RedirectResponse
    {
        abort_unless($invoice->isCancellable(), 403);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);

        $credit = $this->invoices->cancel($invoice, $data['reason'] ?? null);

        return redirect()->route('invoices.index')->with('status', "Facture {$invoice->number} supprimée : annulée par l'avoir {$credit->number} (visible dans le filtre « Annulées »).");
    }

    /** Facturation d'un devis accepté (acompte, situation, solde, facture complète). */
    public function fromQuote(Request $request, Quote $quote): RedirectResponse
    {
        abort_unless($quote->isInvoiceable(), 403, 'Seul un devis accepté peut être facturé.');

        $partial = in_array($request->input('kind'), ['deposit', 'progress'], true);
        $inEuros = $partial && $request->input('mode') === 'amount';
        $data = $request->validate([
            'kind' => ['required', Rule::in(['deposit', 'progress', 'final', 'standard'])],
            'mode' => ['nullable', Rule::in(['percent', 'amount'])],
            'percent' => [Rule::requiredIf($partial && ! $inEuros), 'nullable', 'string', 'max:10'],
            'amount' => [Rule::requiredIf($inEuros), 'nullable', 'string', 'max:15'],
        ], [
            'percent.required' => 'Indiquez le pourcentage à facturer.',
            'amount.required' => 'Indiquez le montant TTC à facturer.',
        ]);

        $percent = null;
        $amount = null;
        if ($inEuros) {
            $amount = Money::parse($data['amount']);
            $remaining = $this->invoices->remainingToInvoice($quote);
            if (! $amount || $amount <= 0) {
                return back()->withErrors(['percent' => 'Montant invalide (ex. 1500 ou 1 500,50).'])->withInput();
            }
            if ($amount > $remaining) {
                return back()->withErrors(['percent' => 'Ce montant dépasse ce qu\'il reste à facturer sur le devis ('.Money::format($remaining).').'])->withInput();
            }
        } elseif ($partial) {
            $percent = Percent::parse($data['percent']);
            if (! $percent || $percent > 10000) {
                return back()->withErrors(['percent' => 'Pourcentage invalide (ex. 40 ou 33,5).'])->withInput();
            }
        }

        $invoice = $this->invoices->createFromQuote($quote, $data['kind'], $percent, $amount);

        $message = 'Brouillon préparé depuis le devis : vérifiez-le puis enregistrez.';
        if ($invoice->lines()->where('is_optional', true)->exists()) {
            // Une facture ne peut pas contenir d'option : à trier avant l'envoi.
            $message .= ' Le devis contenait des options : décochez « Option » sur celles choisies par le client et supprimez les autres.';
        }

        return redirect()->route('invoices.edit', $invoice)->with('status', $message);
    }
}
