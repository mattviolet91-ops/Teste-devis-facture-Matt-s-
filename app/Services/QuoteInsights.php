<?php

namespace App\Services;

use App\Models\Measurement;
use App\Models\Quote;
use App\Models\Worksite;
use App\Support\MaterialLibrary;

/**
 * Repères pour le gérant avant d'envoyer un devis issu d'un métré (jamais imprimés) :
 * prix HT au m² de toiture comparé aux devis acceptés du même genre de travaux,
 * et travaux qui changent l'aspect du toit (déclaration préalable en mairie).
 */
class QuoteInsights
{
    public const KINDS = [
        'reroof' => 'réfection de couverture',
        'treatment' => 'traitement ou peinture de toiture',
        'other' => 'autres travaux de toiture',
    ];

    /** Couverture cochée dans le métré → type de couverture du chantier. */
    private const ROOF_TYPES = [
        'tuile_meca_gm' => 'tuile_mecanique',
        'tuile_meca_pm' => 'tuile_mecanique',
        'tuile_plate' => 'tuile_plate',
        'tuile_canal' => 'tuile_canal',
        'ardoise' => 'ardoise',
        'bac_acier' => 'bac_acier',
        'shingle' => 'shingle',
    ];

    /** @var array<int, array<string, mixed>|null> */
    private array $results = [];

    public function __construct(private MeasurementCalculator $calculator, private MaterialLibrary $library) {}

    /** Résultat du métré relié (calculé une fois par page). */
    private function result(?int $measurementId): ?array
    {
        if (! $measurementId) {
            return null;
        }
        if (! array_key_exists($measurementId, $this->results)) {
            $measurement = Measurement::query()->find($measurementId);
            $this->results[$measurementId] = $measurement ? $this->calculator->calculate((array) $measurement->data) : null;
        }

        return $this->results[$measurementId];
    }

    /**
     * Genre de travaux d'après le métré : couverture refaite (couverture cochée ou dépose),
     * traitement ou peinture de la toiture, ou autre.
     *
     * @param  array<string, mixed>  $result
     */
    public function kind(array $result): string
    {
        $library = $this->library->all();
        $firm = array_filter($result['materials'], fn ($m) => ! $m['option']);
        $coverings = $this->library->coverings();
        if ($result['removal'] || array_filter($firm, fn ($m) => in_array($m['key'], $coverings, true))) {
            return 'reroof';
        }
        if (array_filter($firm, fn ($m) => in_array($m['category'], ['traitement', 'peinture'], true) && in_array('roof', (array) ($library[$m['key']]['applies'] ?? []), true))) {
            return 'treatment';
        }

        return 'other';
    }

    /**
     * Prix HT au m² de toiture du devis, et fourchette des devis acceptés du même genre
     * (au moins deux pour comparer).
     *
     * @return array{area: float, kind: string, kind_label: string, price: int, range: ?array{min: int, max: int, median: int, count: int, usual: bool}, position: ?string}|null
     */
    public function pricePerArea(Quote $quote): ?array
    {
        $result = $this->result($quote->measurement_id);
        $area = $result ? (float) $result['by_surface']['roof'] : 0.0;
        if ($area <= 0 || $quote->total_ht <= 0) {
            return null;
        }
        $kind = $this->kind($result);

        $values = [];
        $accepted = Quote::query()->where('status', 'accepted')->whereNotNull('measurement_id')->whereKeyNot($quote->id)
            ->where('total_ht', '>', 0)->latest('accepted_at')->latest('id')->limit(40)->get(['id', 'measurement_id', 'total_ht']);
        foreach ($accepted as $other) {
            $otherResult = $this->result((int) $other->measurement_id);
            $otherArea = $otherResult ? (float) $otherResult['by_surface']['roof'] : 0.0;
            if ($otherArea > 0 && $this->kind($otherResult) === $kind) {
                $values[] = (int) round($other->total_ht / $otherArea);
            }
        }
        sort($values);
        $count = count($values);
        // À partir de 4 devis : sans le quart le plus bas ni le quart le plus haut (devis atypiques), sinon du plus bas au plus haut.
        $usual = $count >= 4;
        $trim = $usual ? intdiv($count, 4) : 0;
        $range = $count >= 2 ? [
            'min' => $values[$trim],
            'max' => $values[$count - 1 - $trim],
            'median' => $count % 2 ? $values[intdiv($count, 2)] : (int) round(($values[$count / 2 - 1] + $values[$count / 2]) / 2),
            'count' => $count,
            'usual' => $usual,
        ] : null;
        $price = (int) round($quote->total_ht / $area);

        return [
            'area' => $area,
            'kind' => $kind,
            'kind_label' => self::KINDS[$kind],
            'price' => $price,
            'range' => $range,
            'position' => $range ? ($price < $range['min'] ? 'low' : ($price > $range['max'] ? 'high' : 'within')) : null,
        ];
    }

    /**
     * Ce qui change l'aspect extérieur dans ce devis : nouvelle couverture, fenêtre de toit,
     * couleur (peinture, simulation jointe). Ces travaux demandent une déclaration préalable.
     *
     * @return list<string>
     */
    public function permitReasons(Quote $quote): array
    {
        $reasons = [];
        $result = $this->result($quote->measurement_id);
        if ($result) {
            $firm = collect($result['materials'])->reject(fn ($m) => $m['option'] || $m['quantity'] <= 0);
            $covering = $firm->first(fn ($m) => isset(self::ROOF_TYPES[$m['key']]));
            $worksite = $quote->worksite ?? Measurement::query()->find($quote->measurement_id)?->worksite;
            $current = $worksite?->roof_type;
            if ($covering && $current && $current !== 'autre' && self::ROOF_TYPES[$covering['key']] !== $current) {
                $reasons[] = 'nouvelle couverture ('.mb_strtolower(Worksite::ROOF_TYPES[$current] ?? $current).' → '.mb_strtolower(Worksite::ROOF_TYPES[self::ROOF_TYPES[$covering['key']]]).')';
            }
            if ($firm->contains('key', 'raccords_fenetre')) {
                $reasons[] = 'fenêtre de toit (si elle est ajoutée ou agrandie)';
            }
            if ($firm->contains(fn ($m) => in_array($m['key'], ['peinture_toiture', 'peinture_facade'], true))) {
                $reasons[] = 'peinture (si la couleur change)';
            }
        }
        if ($quote->photos()->where('category', 'simulation')->exists()) {
            $reasons[] = 'simulation de couleur jointe (si la couleur change)';
        }

        return $reasons;
    }
}
