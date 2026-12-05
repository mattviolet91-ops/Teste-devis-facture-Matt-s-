<?php

namespace App\Http\Controllers;

use App\Models\Intervention;
use App\Models\User;
use App\Services\Settings;
use App\Support\Ics;
use Symfony\Component\HttpFoundation\Response;

/**
 * Agenda d'une personne au format .ics, pour l'abonnement du calendrier du téléphone
 * (Agenda de l'iPhone, Google Agenda). Lien secret personnel, activé depuis « Mon compte » :
 * un commercial y voit son agenda, le gérant celui de toute l'équipe.
 */
class CalendarFeedController extends Controller
{
    public function show(string $token, Settings $settings): Response
    {
        $user = User::query()->where('calendar_token', $token)->whereNull('disabled_at')->first();
        abort_unless($user, 404);

        $items = Intervention::query()->visible()->where('status', '!=', 'cancelled')
            ->whereDate('ends_on', '>=', today()->subDays(60))->whereDate('starts_on', '<=', today()->addYear())
            ->when(! $user->isAdmin(), fn ($q) => $q->involving($user->id))
            ->with(['client', 'worksite', 'user', 'participants'])->orderBy('starts_on')->limit(3000)->get();

        $trade = (string) $settings->get('company.trade_name');
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//'.Ics::escape($trade).'//Agenda//FR', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
            'X-WR-CALNAME:'.Ics::escape($trade.' — '.($user->isAdmin() ? 'Agenda de l\'équipe' : 'Agenda de '.$user->name)),
            'X-WR-TIMEZONE:Europe/Paris', 'REFRESH-INTERVAL;VALUE=DURATION:PT1H', 'X-PUBLISHED-TTL:PT1H'];
        foreach ($items as $item) {
            // Les autres personnes devant le titre : « [Léo Vendeur] » (agenda de l'équipe) ou « [avec Léo Vendeur] ».
            $people = $item->people();
            $others = $people->reject(fn ($p) => (int) $p->id === (int) $user->id)->pluck('name');
            $prefix = $others->isEmpty() ? '' : '['.($people->contains('id', $user->id) ? 'avec ' : '').$others->implode(', ').'] ';
            $lines = [...$lines, 'BEGIN:VEVENT', ...Ics::eventLines($item, $prefix), 'LAST-MODIFIED:'.$item->updated_at?->utc()->format('Ymd\THis\Z'), 'END:VEVENT'];
        }
        $lines[] = 'END:VCALENDAR';

        return response(implode("\r\n", $lines)."\r\n", 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Cache-Control' => 'private, max-age=0, no-store',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
