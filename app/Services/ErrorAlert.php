<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Alerte sur le téléphone du gérant quand l'application rencontre une erreur (page ou tâche automatique) :
 * la page en cause et l'heure, sans le détail de l'erreur (il peut contenir des données de clients) ni les
 * liens secrets des clients. La même erreur au plus une fois par heure, et 5 alertes par heure au plus.
 * Les pages introuvables, refusées ou expirées ne sont pas des erreurs (Laravel ne les signale pas).
 */
class ErrorAlert
{
    private const PER_HOUR = 5;

    public function __construct(private readonly PushService $push) {}

    public function report(Throwable $e): void
    {
        try {
            if (! Cache::add('error-alert:'.sha1(get_class($e).'|'.$e->getFile().'|'.$e->getLine()), 1, now()->addHour())) {
                return;
            }
            $hour = 'error-alert:hour:'.now()->format('YmdH');
            Cache::add($hour, 0, now()->addHours(2));
            if (Cache::increment($hour) > self::PER_HOUR) {
                return;
            }
            $this->push->send(
                'Erreur sur l\'application',
                $this->where().' à '.now()->format('H:i').' : l\'erreur est notée dans le journal du serveur. Si elle revient, signalez-la à votre développeur.',
                route('dashboard'),
            );
        } catch (Throwable) {
            // Jamais d'erreur en signalant une erreur.
        }
    }

    /** « Page /devis/12 » (liens secrets masqués), ou « Tâche automatique (app:reminders) ». */
    private function where(): string
    {
        if (request()->route() === null) {
            $command = (string) ($_SERVER['argv'][1] ?? '');

            return 'Tâche automatique'.(str_contains($command, ':') ? ' ('.$command.')' : '');
        }
        $path = preg_replace('#/[A-Za-z0-9_-]{20,}#', '/…', '/'.ltrim(request()->path(), '/'));

        return 'Page '.mb_substr((string) $path, 0, 80);
    }
}
