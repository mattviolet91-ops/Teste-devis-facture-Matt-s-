<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesPeriod;
use App\Models\ActivityLog;
use App\Models\Attachment;
use App\Models\Expense;
use App\Models\Intervention;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\Quote;
use App\Models\QuoteRequest;
use App\Services\InsuranceService;
use App\Services\ProposalService;
use App\Services\RoadPermits;
use App\Services\Settings;
use App\Services\WeatherService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class DashboardController extends Controller
{
    use ResolvesPeriod;

    public const PERIODS = [
        'jour' => 'Aujourd\'hui',
        'semaine' => 'Semaine',
        'mois' => 'Mois',
        'annee' => 'Année',
    ];

    public function __invoke(Request $request, InsuranceService $insurance): View
    {
        [$period, $from, $to] = $this->period($request);

        $open = Invoice::query()->invoices()->whereIn('status', Invoice::OPEN);
        $collected = (int) Payment::query()->counted()->whereDate('paid_at', '>=', $from)->whereDate('paid_at', '<=', $to)->sum('amount');
        // Frais de la période (chantiers et frais généraux), TTC comme les encaissements.
        $spent = (int) Expense::query()->whereDate('spent_on', '>=', $from)->whereDate('spent_on', '<=', $to)->sum('amount_ttc');

        return view('dashboard', [
            'insuranceAlert' => $insurance->message(),
            'insuranceLevel' => $insurance->level(),
            // Rappel hebdomadaire : télécharger une copie de la sauvegarde.
            'backupReminder' => ($last = app(Settings::class)->get('backups.last_download_at'))
                ? Carbon::parse($last)->lt(now()->subDays(7))
                : ActivityLog::query()->oldest('id')->value('created_at')?->lt(now()->subDays(7)) ?? false,
            'period' => $period,
            'from' => $from,
            'to' => $to,
            'kpis' => [
                'to_collect' => (int) (clone $open)->selectRaw('COALESCE(SUM(total_ttc - amount_paid), 0) as due')->value('due'),
                // Plusieurs propositions pour le même travail : un seul devis en attente (le montant le plus haut).
                'pending_quotes' => (int) Quote::query()->pending()->selectRaw('COUNT(DISTINCT '.ProposalService::offerKeySql().') as n')->value('n'),
                'pending_amount' => (int) Quote::query()->pending()->get(['id', 'proposal_group', 'total_ttc'])
                    ->groupBy(fn (Quote $q) => ProposalService::offerKey($q))->sum(fn ($offer) => (int) $offer->max('total_ttc')),
                'revenue' => $this->revenue($from, $to),
                'collected' => $collected,
                'spent' => $spent,
                // Gain TTC : ce qui est encaissé, moins les frais payés sur la période.
                'gain' => $collected - $spent,
            ],
            'stats' => [
                'sent_quotes' => (int) Quote::query()->whereNotNull('sent_at')->whereBetween('sent_at', [$from, $to->copy()->endOfDay()])->selectRaw('COUNT(DISTINCT '.ProposalService::offerKeySql().') as n')->value('n'),
                'accepted_quotes' => Quote::query()->where('status', 'accepted')->whereBetween('accepted_at', [$from, $to->copy()->endOfDay()])->count(),
                'accepted_amount' => (int) Quote::query()->where('status', 'accepted')->whereBetween('accepted_at', [$from, $to->copy()->endOfDay()])->sum('total_ttc'),
                'refused_quotes' => Quote::query()->where('status', 'refused')->whereBetween('refused_at', [$from, $to->copy()->endOfDay()])->count(),
                'paid_invoices' => Invoice::query()->invoices()->where('status', 'paid')->whereDate('paid_at', '>=', $from)->whereDate('paid_at', '<=', $to)->count(),
                'unpaid_invoices' => (clone $open)->count(),
                'overdue_invoices' => Invoice::query()->overdue()->count(),
                'year_revenue' => $this->revenue(today()->startOfYear(), today()),
            ],
            'overdue' => Invoice::query()->overdue()->with('client', 'quote.client')->orderBy('due_date')->limit(8)->get()
                ->reject(fn (Invoice $invoice) => $invoice->paymentWaitUntil())->take(5)->values(),
            'toFollowUp' => Quote::query()->visibleTo($request->user())->where('status', 'sent')->where('sent_at', '<=', now()->subDays(7))->with('client')->orderBy('sent_at')->limit(20)->get()
                ->unique(fn (Quote $q) => ProposalService::offerKey($q))->take(5)->values(),
            // Documents en attente de signature (ceux d'une facture : gérant seulement) et liens de paiement en attente.
            'toSign' => Attachment::query()->whereNotNull('signature_requested_at')->whereNotNull('public_token')->whereNull('signed_at')
                ->whereHas('client', fn ($q) => $q->whereNull('deleted_at'))->with(['client', 'quote', 'invoice'])->oldest('signature_requested_at')->limit(30)->get()
                ->filter(fn (Attachment $a) => $request->user()->canSee($a->quote ?? $a->invoice))->take(5)->values(),
            'toAttach' => $request->user()->isAdmin()
                ? Payment::query()->unallocated()->whereHas('client')->with('client')->oldest('paid_at')->limit(5)->get()
                : collect(),
            'toCollect' => $request->user()->isAdmin()
                ? PaymentRequest::query()->where('status', 'pending')->whereHas('client', fn ($q) => $q->whereNull('deleted_at'))->with('client')->oldest('id')->limit(5)->get()
                : collect(),
            // Chantiers des 3 prochaines semaines avec benne ou échafaudage : autorisation de voirie à demander.
            'toPermit' => app(RoadPermits::class)->upcoming($request->user()),
            'newRequests' => QuoteRequest::query()->where('status', 'new')->whereHas('client')->count(),
            'latestRequests' => QuoteRequest::query()->where('status', 'new')->whereHas('client')->with(['client', 'worksite'])->latest('id')->limit(5)->get(),
            'nextInterventions' => Intervention::query()->active()->where('status', 'planned')
                ->whereDate('ends_on', '>=', today())->visible()->visibleTo($request->user())->with(['client', 'worksite', 'user'])
                ->orderBy('starts_on')->orderBy('start_time')->limit(5)->get(),
            // Bloc « Aujourd'hui » : rendez-vous et chantiers du jour, avec météo (cache) et itinéraire.
            'today' => $today = Intervention::query()->active()->where('status', 'planned')->between(today(), today())->visible()->visibleTo($request->user())
                ->with(['client', 'worksite', 'user'])->orderBy('start_time')->get(),
            'todayWeather' => $today->mapWithKeys(fn (Intervention $i) => [$i->id => app(WeatherService::class)->forDay($i, today())])->filter(),
            'lastPayments' => Payment::query()->counted()->with(['client', 'invoice'])->latest('paid_at')->latest('id')->limit(5)->get(),
        ]);
    }

    /**
     * Chiffre d'affaires HT facturé sur la période. Une facture supprimée
     * (annulée par avoir) ne compte pas du tout, pas plus que son avoir.
     */
    private function revenue(Carbon $from, Carbon $to): int
    {
        $invoiced = (int) Invoice::query()->invoices()->issued()->where('status', '!=', 'cancelled')
            ->whereDate('issue_date', '>=', $from)->whereDate('issue_date', '<=', $to)->sum('total_ht');
        // Avoirs isolés (sans facture annulée associée) : déduits.
        $credited = (int) Invoice::query()->credits()->issued()->whereNull('cancels_id')
            ->whereDate('issue_date', '>=', $from)->whereDate('issue_date', '<=', $to)->sum('total_ht');

        return $invoiced - $credited;
    }
}
