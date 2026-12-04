<?php

namespace App\Support;

use App\Models\Intervention;
use Illuminate\Support\Carbon;

/** Format iCalendar (.ics) des éléments du planning : un rendez-vous seul ou l'agenda d'une personne. */
final class Ics
{
    public static function escape(?string $text): string
    {
        return str_replace(['\\', ';', ',', "\r\n", "\n"], ['\\\\', '\;', '\,', '\n', '\n'], (string) $text);
    }

    /**
     * Lignes d'un événement (de UID à DESCRIPTION), sans BEGIN/END:VEVENT.
     *
     * @return list<string>
     */
    public static function eventLines(Intervention $intervention, string $summaryPrefix = ''): array
    {
        $uid = 'intervention-'.$intervention->id.'@'.parse_url((string) config('app.url'), PHP_URL_HOST);

        if ($intervention->start_time && ! $intervention->isAbsence()) {
            $start = Carbon::parse($intervention->starts_on->toDateString().' '.$intervention->start_time, config('app.timezone'));
            $dates = 'DTSTART;TZID=Europe/Paris:'.$start->format('Ymd\THis')."\r\n"
                .'DTEND;TZID=Europe/Paris:'.($intervention->end_time
                    ? Carbon::parse($intervention->ends_on->toDateString().' '.$intervention->end_time, config('app.timezone'))
                    : ($intervention->isAppointment() ? $start->copy()->addHour() : $intervention->ends_on->copy()->setTime(17, 0)))->format('Ymd\THis');
        } else {
            $dates = 'DTSTART;VALUE=DATE:'.$intervention->starts_on->format('Ymd')."\r\n"
                .'DTEND;VALUE=DATE:'.$intervention->ends_on->copy()->addDay()->format('Ymd');
        }
        $summary = match ($intervention->kind) {
            'absence' => 'Absence — '.$intervention->title,
            'rappel' => 'Rappel : '.$intervention->title.($intervention->client ? ' – '.$intervention->client->displayName() : ''),
            default => $intervention->title.($intervention->client ? ' – '.$intervention->client->displayName() : ''),
        };

        return [
            'UID:'.$uid, 'DTSTAMP:'.now()->utc()->format('Ymd\THis\Z'), $dates,
            'SUMMARY:'.self::escape($summaryPrefix.$summary),
            'LOCATION:'.self::escape($intervention->address()),
            'DESCRIPTION:'.self::escape(trim(($intervention->client?->phone ? 'Tél. '.$intervention->client->phone."\n" : '').$intervention->notes)),
        ];
    }
}
