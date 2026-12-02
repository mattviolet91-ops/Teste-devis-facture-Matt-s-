<?php

namespace App\Services;

use App\Support\MaterialLibrary;

/**
 * Calcul d'un métré : surfaces (pans de toiture corrigés de la pente, pignons,
 * murs…), ouvertures déduites, longueurs, puis quantités de matériaux.
 * Les saisies sont des textes (virgule acceptée) ; les résultats sont arrondis au centième.
 */
class MeasurementCalculator
{
    public function __construct(private MaterialLibrary $library) {}

    /** Nombre décimal saisi (« 12,5 », « 12.5 », « 1 250 ») ; 0 si vide ou invalide. */
    public static function number(mixed $value): float
    {
        $text = str_replace([' ', "\u{00A0}", "\u{202F}", ','], ['', '', '', '.'], trim((string) $value));
        if ($text === '' || ! is_numeric($text)) {
            return 0.0;
        }

        return max(0.0, (float) $text);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{surfaces: list<array<string, mixed>>, lengths: list<array<string, mixed>>, by_surface: array<string, float>, by_length: array<string, float>, materials: list<array<string, mixed>>, margin: float, problems: list<string>}
     */
    public function calculate(array $data): array
    {
        $problems = [];
        $margin = min(100.0, self::number($data['margin'] ?? 0));

        // Surfaces
        $surfaces = [];
        foreach (array_values((array) ($data['surfaces'] ?? [])) as $i => $surface) {
            $surfaces[] = $this->surface((array) $surface, $i + 1, $problems);
        }

        // Ouvertures déduites de la surface choisie (fenêtres, portes, velux, cheminée…).
        foreach (array_values((array) ($data['openings'] ?? [])) as $opening) {
            $opening = (array) $opening;
            $area = self::number($opening['w'] ?? 0) * self::number($opening['h'] ?? 0) * max(1, (int) self::number($opening['count'] ?? 1));
            if ($area <= 0) {
                continue;
            }
            $target = (int) ($opening['surface'] ?? 0) - 1;
            if (! isset($surfaces[$target])) {
                $problems[] = 'Ouverture « '.($opening['label'] ?? '').' » : choisissez la surface dont elle est déduite.';

                continue;
            }
            $surfaces[$target]['openings'] = round($surfaces[$target]['openings'] + $area, 2);
            $surfaces[$target]['area'] = round(max(0, $surfaces[$target]['gross'] - $surfaces[$target]['openings']), 2);
        }

        $bySurface = array_fill_keys(array_keys(MaterialLibrary::SURFACE_TYPES), 0.0);
        foreach ($surfaces as $surface) {
            $bySurface[$surface['type']] = round($bySurface[$surface['type']] + $surface['area'], 2);
        }

        // Longueurs
        $lengths = [];
        $byLength = array_fill_keys(array_keys(MaterialLibrary::LENGTH_TYPES), 0.0);
        foreach (array_values((array) ($data['lengths'] ?? [])) as $length) {
            $length = (array) $length;
            $type = array_key_exists($length['type'] ?? '', MaterialLibrary::LENGTH_TYPES) ? $length['type'] : 'other';
            $total = round(self::number($length['length'] ?? 0) * max(1, (int) self::number($length['count'] ?? 1)), 2);
            $lengths[] = ['type' => $type, 'type_label' => MaterialLibrary::LENGTH_TYPES[$type], 'label' => trim((string) ($length['label'] ?? '')), 'total' => $total];
            $byLength[$type] = round($byLength[$type] + $total, 2);
        }

        // Matériaux choisis
        $library = $this->library->all();
        $materials = [];
        foreach (array_values((array) ($data['materials'] ?? [])) as $choice) {
            $choice = is_array($choice) ? $choice : ['key' => $choice];
            $material = $library[$choice['key'] ?? ''] ?? null;
            if (! $material) {
                continue;
            }
            $materials[] = $this->material($material, $choice, $bySurface, $byLength, $margin);
        }

        return [
            'surfaces' => $surfaces,
            'lengths' => $lengths,
            'by_surface' => $bySurface,
            'by_length' => $byLength,
            'materials' => $materials,
            'margin' => $margin,
            'problems' => $problems,
        ];
    }

    /**
     * Une surface : rectangle, trapèze, triangle ou pignon (rectangle + triangle).
     * Pan de toiture mesuré au sol : la pente agrandit la surface (÷ cosinus de l'angle).
     *
     * @param  array<string, mixed>  $s
     * @param  list<string>  $problems
     * @return array<string, mixed>
     */
    private function surface(array $s, int $number, array &$problems): array
    {
        $type = array_key_exists($s['type'] ?? '', MaterialLibrary::SURFACE_TYPES) ? $s['type'] : 'other';
        $shape = in_array($s['shape'] ?? '', ['rect', 'trapeze', 'triangle', 'gable'], true) ? $s['shape'] : 'rect';
        $a = self::number($s['a'] ?? 0);
        $b = self::number($s['b'] ?? 0);
        $h = self::number($s['h'] ?? 0);
        $h2 = self::number($s['h2'] ?? 0);
        $count = max(1, (int) self::number($s['count'] ?? 1));

        $area = match ($shape) {
            'trapeze' => ($a + $b) / 2 * $h,
            'triangle' => $a * $h / 2,
            'gable' => $a * min($h, $h2) + $a * max(0, $h2 - $h) / 2,
            default => $a * $h,
        };
        if ($shape === 'gable' && $h2 > 0 && $h2 < $h) {
            $problems[] = "Surface $number : la hauteur au faîtage est plus petite que la hauteur à l'égout.";
        }

        $factor = 1.0;
        $slope = self::number($s['slope'] ?? 0);
        if ($type === 'roof' && $slope > 0) {
            $angle = ($s['slope_unit'] ?? 'deg') === 'pct' ? atan($slope / 100) : deg2rad($slope);
            if ($angle >= deg2rad(85)) {
                $problems[] = "Surface $number : pente trop forte (85° maximum).";
            } else {
                $factor = 1 / cos($angle);
            }
        }

        $gross = round($area * $factor * $count, 2);

        return [
            'number' => $number,
            'type' => $type,
            'type_label' => MaterialLibrary::SURFACE_TYPES[$type],
            'shape' => $shape,
            'label' => trim((string) ($s['label'] ?? '')),
            'factor' => round($factor, 3),
            'count' => $count,
            'gross' => $gross,
            'openings' => 0.0,
            'area' => $gross,
        ];
    }

    /**
     * @param  array<string, mixed>  $m
     * @param  array<string, mixed>  $choice
     * @param  array<string, float>  $bySurface
     * @param  array<string, float>  $byLength
     * @return array<string, mixed>
     */
    private function material(array $m, array $choice, array $bySurface, array $byLength, float $margin): array
    {
        $totals = $m['basis'] === 'length' ? $byLength : $bySurface;
        $base = round(array_sum(array_map(fn ($type) => $totals[$type] ?? 0, (array) $m['applies'])), 2);
        $baseUnit = $m['basis'] === 'length' ? 'ml' : 'm²';

        if ($m['mode'] === 'coverage') {
            $coats = max(1, (int) (self::number($choice['coats'] ?? 0) ?: $m['coats'] ?: 1));
            $coverage = max(0.01, (float) $m['coverage']);
            $raw = $base * $coats / $coverage;
            $detail = $this->format($base).' '.$baseUnit.' × '.$coats.' couche'.($coats > 1 ? 's' : '').' ÷ '.$this->format($coverage).' '.$baseUnit.'/L';
        } else {
            $coats = null;
            $raw = $base * (float) $m['per'];
            $detail = (float) $m['per'] === 1.0 && $m['unit'] === $baseUnit
                ? $this->format($base).' '.$baseUnit
                : $this->format($base).' '.$baseUnit.' × '.$this->format((float) $m['per']).' '.$m['unit'].'/'.$baseUnit;
        }

        $needed = $raw * (1 + $margin / 100);
        // Pièces : nombre entier ; mètres, m² et litres : au centième.
        $needed = $m['unit'] === 'u' ? (float) ceil(round($needed, 6)) : round(ceil(round($needed * 100, 6)) / 100, 2);
        $pack = (float) ($m['pack'] ?? 0);
        $packs = $pack > 0 ? (int) ceil(round($needed / $pack, 6)) : null;

        return [
            'key' => $m['key'],
            'name' => $m['name'],
            'category' => $m['category'],
            'base' => $base,
            'base_unit' => $baseUnit,
            'coats' => $coats,
            'detail' => $detail.($margin > 0 ? ' + '.$this->format($margin).' % de marge' : ''),
            'quantity' => $needed,
            'unit' => $m['unit'],
            'pack' => $pack > 0 ? $pack : null,
            'pack_label' => $m['pack_label'],
            'packs' => $packs,
            'catalog_item_id' => $m['catalog_item_id'] ?? null,
        ];
    }

    private function format(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, ',', "\u{202F}"), '0'), ',');
    }
}
