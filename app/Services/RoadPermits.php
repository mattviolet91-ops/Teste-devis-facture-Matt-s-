<?php

namespace App\Services;

use App\Models\Intervention;
use App\Models\Measurement;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Autorisation de voirie (arrêté de stationnement) : un chantier planifié dont le métré prévoit
 * un échafaudage ou une benne est rappelé trois semaines avant, jusqu'à « Demandée » ou « Pas besoin ».
 * Le choix est gardé dans les réglages (pas de changement de la base de données).
 */
class RoadPermits
{
    /** Délai courant des mairies : rappel trois semaines avant le chantier. */
    public const DAYS_BEFORE = 21;

    public const STATES = ['done' => 'Demandée', 'skip' => 'Pas besoin'];

    private const SETTING = 'planning.road_permits';

    public function __construct(private MeasurementCalculator $calculator, private Settings $settings) {}

    /**
     * Ce qui peut occuper la voie publique d'après le métré du devis du chantier.
     *
     * @return list<string>
     */
    public function reasons(Intervention $intervention): array
    {
        if ($intervention->kind !== 'chantier' || ! $intervention->quote_id) {
            return [];
        }
        $measurementId = $intervention->quote?->measurement_id;
        $measurement = $measurementId ? Measurement::query()->find($measurementId) : null;
        if (! $measurement) {
            return [];
        }
        $result = $this->calculator->calculate((array) $measurement->data);
        $reasons = [];
        if ($result['scaffold']['area'] > 0) {
            $reasons[] = 'échafaudage ('.MeasurementCalculator::format($result['scaffold']['length']).' ml de façade)';
        }
        if ($result['removal']) {
            $reasons[] = 'benne pour la dépose ('.$result['removal']['skips'].' × 8 m³)';
        }

        return $reasons;
    }

    public function state(Intervention $intervention): ?string
    {
        $state = ((array) $this->settings->get(self::SETTING, []))[(string) $intervention->id] ?? null;

        return isset(self::STATES[$state]) ? $state : null;
    }

    /** « Demandée », « Pas besoin », ou rien (le rappel revient). Les chantiers passés sont oubliés. */
    public function mark(Intervention $intervention, ?string $state): void
    {
        $states = (array) $this->settings->get(self::SETTING, []);
        if ($state !== null && isset(self::STATES[$state])) {
            $states[(string) $intervention->id] = $state;
        } else {
            unset($states[(string) $intervention->id]);
        }
        $current = Intervention::query()->whereIn('id', array_map('intval', array_keys($states)))
            ->whereDate('ends_on', '>=', today()->subDays(30))->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->settings->set([self::SETTING => array_intersect_key($states, array_flip($current))]);
    }

    /**
     * Chantiers des trois prochaines semaines dont l'autorisation reste à demander.
     *
     * @return Collection<int, array{intervention: Intervention, reasons: list<string>}>
     */
    public function upcoming(User $user): Collection
    {
        return Intervention::query()->active()->where('kind', 'chantier')->where('status', 'planned')->whereNotNull('quote_id')
            ->whereDate('starts_on', '>=', today())->whereDate('starts_on', '<=', today()->addDays(self::DAYS_BEFORE))
            ->visibleTo($user)->with(['client', 'quote'])->orderBy('starts_on')->limit(20)->get()
            ->filter(fn (Intervention $i) => $this->state($i) === null)
            ->map(fn (Intervention $i) => ['intervention' => $i, 'reasons' => $this->reasons($i)])
            ->filter(fn (array $row) => $row['reasons'] !== [])
            ->take(5)->values();
    }
}
