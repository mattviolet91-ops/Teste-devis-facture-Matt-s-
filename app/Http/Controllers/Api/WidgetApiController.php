<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Intervention;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Quote;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

/**
 * Pour le widget iPhone « Mon activité » du gérant : ce qui reste à encaisser, les factures en retard,
 * les devis en attente de réponse et l'agenda du jour. Lecture seule ; montants en centimes TTC ;
 * 10 lignes au plus par liste.
 */
class WidgetApiController extends Controller
{
    private const MAX = 10;

    public function __invoke(): JsonResponse
    {
        $today = today();
        $overdue = fn () => Invoice::query()->overdue();
        $pending = fn () => Quote::query()->pending();
        $due = 'COALESCE(SUM(total_ttc - amount_paid), 0) as due';

        return response()->json([
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'to_collect' => (int) Invoice::query()->invoices()->whereIn('status', Invoice::OPEN)->selectRaw($due)->value('due'),
                'overdue_count' => $overdue()->count(),
                'overdue_amount' => (int) $overdue()->selectRaw($due)->value('due'),
                'pending_count' => $pending()->count(),
                'pending_amount' => (int) $pending()->sum('total_ttc'),
                'collected_month' => (int) Payment::query()->counted()
                    ->whereDate('paid_at', '>=', $today->copy()->startOfMonth()->toDateString())
                    ->whereDate('paid_at', '<=', $today->copy()->endOfMonth()->toDateString())
                    ->sum('amount'),
            ],
            // Les plus anciennes d'abord : ce sont celles à relancer.
            'overdue' => $overdue()->with('client')->orderBy('due_date')->orderBy('id')->limit(self::MAX)->get()
                ->map(fn (Invoice $invoice) => [
                    'number' => $invoice->number,
                    'client' => $invoice->client?->displayName(),
                    'due' => (int) ($invoice->total_ttc - $invoice->amount_paid),
                    'days_late' => (int) $invoice->due_date->diffInDays($today),
                    'url' => route('invoices.show', $invoice),
                ]),
            // Ceux dont la validité finit le plus tôt d'abord ; les devis déjà expirés à la fin.
            'pending' => $pending()->with('client')
                ->orderByRaw('CASE WHEN valid_until IS NULL THEN 1 WHEN valid_until < ? THEN 2 ELSE 0 END', [$today->toDateString()])
                ->orderBy('valid_until')->orderBy('id')->limit(self::MAX)->get()
                ->map(fn (Quote $quote) => [
                    'number' => $quote->number,
                    'client' => $quote->client?->displayName(),
                    'amount' => (int) $quote->total_ttc,
                    'valid_until' => $quote->valid_until?->toDateString(),
                    'url' => route('quotes.show', $quote),
                ]),
            // Chantiers, rendez-vous et rappels du jour de toute l'équipe (ni absences, ni annulés).
            'today' => Intervention::query()->active()->visible()->between($today, $today)
                ->whereIn('kind', ['chantier', 'rdv', 'rappel'])->with(['client', 'worksite'])
                ->orderByRaw('start_time IS NULL')->orderBy('start_time')->orderBy('id')->limit(self::MAX)->get()
                ->map(fn (Intervention $item) => [
                    'kind' => $item->kind,
                    'what' => $item->title ?: Intervention::KINDS[$item->kind],
                    'client' => $item->client?->displayName(),
                    'time' => $this->time($item, $today),
                    'place' => $item->worksite?->city ?: $item->client?->city,
                    'done' => $item->status === 'done',
                    'url' => route('planning.show', $item),
                ]),
        ])->header('Cache-Control', 'no-store');
    }

    /** « 9h00 – 10h00 », « 8h00 », « jour 2/3 » pour un chantier commencé avant aujourd'hui, vide sans heure. */
    private function time(Intervention $item, Carbon $today): string
    {
        if (! $item->starts_on->isSameDay($today)) {
            return 'jour '.((int) $item->starts_on->diffInDays($today) + 1).'/'.$item->days();
        }
        $end = $item->isAppointment() && $item->end_time ? ' – '.$item->timeLabel($item->end_time) : '';

        return $item->start_time ? $item->timeLabel().$end : '';
    }
}
