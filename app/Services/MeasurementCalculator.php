<?php

namespace App\Services;

use App\Support\MaterialLibrary;

/**
 * Calcul d'un métré : surfaces (pans de toiture corrigés de la pente, pignons,
 * murs…), ouvertures déduites, longueurs, quantités de matériaux et de prestations.
 *
 * Le même calcul tourne dans le téléphone (public/js/measure-core.js), pour un
 * résultat immédiat même sans réseau : toute modification ici doit y être reportée
 * (un test compare les deux).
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

    /** Arrondi au plus proche d'un nombre positif, fait exactement comme dans le téléphone. */
    public static function round(float $value, int $decimals = 2): float
    {
        $factor = 10 ** $decimals;

        return floor($value * $factor + 0.5 + 1e-9) / $factor;
    }

    /** « 1 250,5 » : deux décimales au plus, zéros inutiles retirés. */
    public static function format(float $value, int $decimals = 2): string
    {
        $text = number_format($value, $decimals, ',', "\u{202F}");

        return $decimals > 0 ? rtrim(rtrim($text, '0'), ',') : $text;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{surfaces: list<array<string, mixed>>, lengths: list<array<string, mixed>>, by_surface: array<string, float>, by_length: array<string, float>, materials: list<array<string, mixed>>, services: list<array<string, mixed>>, margin: float, problems: list<string>}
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
            $surfaces[$target]['openings'] = self::round($surfaces[$target]['openings'] + $area);
            $surfaces[$target]['area'] = self::round(max(0, $surfaces[$target]['gross'] - $surfaces[$target]['openings']));
        }

        $bySurface = array_fill_keys(array_keys(MaterialLibrary::SURFACE_TYPES), 0.0);
        foreach ($surfaces as $surface) {
            $bySurface[$surface['type']] = self::round($bySurface[$surface['type']] + $surface['area']);
        }

        // Longueurs
        $lengths = [];
        $byLength = array_fill_keys(array_keys(MaterialLibrary::LENGTH_TYPES), 0.0);
        foreach (array_values((array) ($data['lengths'] ?? [])) as $length) {
            $length = (array) $length;
            $type = array_key_exists($length['type'] ?? '', MaterialLibrary::LENGTH_TYPES) ? $length['type'] : 'other';
            $total = self::round(self::number($length['length'] ?? 0) * max(1, (int) self::number($length['count'] ?? 1)));
            $lengths[] = ['type' => $type, 'type_label' => MaterialLibrary::LENGTH_TYPES[$type], 'label' => trim((string) ($length['label'] ?? '')), 'total' => $total];
            $byLength[$type] = self::round($byLength[$type] + $total);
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

        // Prestations du catalogue (main d'œuvre) : quantité reprise d'un total du métré.
        $bases = MaterialLibrary::serviceBases();
        $services = [];
        foreach (array_values((array) ($data['services'] ?? [])) as $service) {
            $service = (array) $service;
            $basis = array_key_exists($service['basis'] ?? '', $bases) ? $service['basis'] : 'fixed';
            $services[] = [
                'catalog_item_id' => (int) ($service['catalog_item_id'] ?? 0) ?: null,
                'basis' => $basis,
                'basis_label' => $bases[$basis],
                'quantity' => $this->basisQuantity($basis, $service['qty'] ?? '', $bySurface, $byLength),
            ];
        }

        return [
            'surfaces' => $surfaces,
            'lengths' => $lengths,
            'by_surface' => $bySurface,
            'by_length' => $byLength,
            'materials' => $materials,
            'services' => $services,
            'margin' => $margin,
            'problems' => $problems,
        ];
    }

    /**
     * @param  array<string, float>  $bySurface
     * @param  array<string, float>  $byLength
     */
    private function basisQuantity(string $basis, mixed $fixed, array $bySurface, array $byLength): float
    {
        $sum = fn (array $values) => self::round(array_sum($values));

        return match (true) {
            $basis === 'fixed' => self::round(self::number($fixed)),
            $basis === 'surface:all' => $sum($bySurface),
            $basis === 'length:all' => $sum($byLength),
            str_starts_with($basis, 'surface:') => $bySurface[substr($basis, 8)] ?? 0.0,
            default => $byLength[substr($basis, 7)] ?? 0.0,
        };
    }

    /**
     * Une surface : rectangle, trapèze, triangle ou pignon (rectangle + triangle).
     * Pan de toiture mesuré au sol : la pente agrandit la surface (÷ cosinus de l'angle).
     * La pente se donne en degrés, en %, ou par la hauteur (dénivelé sur la profondeur H).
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
        // Pignon sans hauteur au faîtage : simple rectangle.
        $top = $h2 > 0 ? $h2 : $h;

        $area = match ($shape) {
            'trapeze' => ($a + $b) / 2 * $h,
            'triangle' => $a * $h / 2,
            'gable' => $a * min($h, $top) + $a * max(0, $top - $h) / 2,
            default => $a * $h,
        };
        if ($shape === 'gable' && $top < $h) {
            $problems[] = "Surface $number : la hauteur au faîtage est plus petite que la hauteur à l'égout.";
        }

        $factor = 1.0;
        $angle = null;
        $slope = self::number($s['slope'] ?? 0);
        if ($type === 'roof' && $slope > 0) {
            $unit = $s['slope_unit'] ?? 'deg';
            if ($unit === 'rise') {
                $angle = $h > 0 ? atan($slope / $h) : null;
            } else {
                $angle = $unit === 'pct' ? atan($slope / 100) : $slope / 180 * M_PI;
            }
            if ($angle !== null && $angle >= 85 / 180 * M_PI) {
                $problems[] = "Surface $number : pente trop forte (85° maximum).";
                $angle = null;
            }
            if ($angle !== null) {
                $factor = 1 / cos($angle);
            }
        }

        $gross = self::round($area * $factor * $count);

        return [
            'number' => $number,
            'type' => $type,
            'type_label' => MaterialLibrary::SURFACE_TYPES[$type],
            'shape' => $shape,
            'label' => trim((string) ($s['label'] ?? '')),
            'factor' => self::round($factor, 3),
            'count' => $count,
            'gross' => $gross,
            'openings' => 0.0,
            'area' => $gross,
            // Pan de toiture : longueur réelle du rampant et pente, pour vérifier la saisie.
            'rampant' => $angle !== null ? self::round($h * $factor) : null,
            'slope_deg' => $angle !== null ? self::round($angle * 180 / M_PI, 1) : null,
            'slope_pct' => $angle !== null ? self::round(tan($angle) * 100, 0) : null,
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
        $base = self::round(array_sum(array_map(fn ($type) => $totals[$type] ?? 0, (array) $m['applies'])));
        $baseUnit = $m['basis'] === 'length' ? 'ml' : 'm²';

        if ($m['mode'] === 'coverage') {
            $coats = max(1, (int) (self::number($choice['coats'] ?? 0) ?: $m['coats'] ?: 1));
            $coverage = max(0.01, (float) $m['coverage']);
            $raw = $base * $coats / $coverage;
            $detail = self::format($base).' '.$baseUnit.' × '.$coats.' couche'.($coats > 1 ? 's' : '').' ÷ '.self::format($coverage).' '.$baseUnit.'/L';
        } else {
            $coats = null;
            $per = (float) $m['per'];
            $raw = $base * $per;
            $detail = $per === 1.0 && $m['unit'] === $baseUnit
                ? self::format($base).' '.$baseUnit
                : self::format($base).' '.$baseUnit.' × '.self::format($per).' '.$m['unit'].'/'.$baseUnit;
        }

        $needed = $raw * (1 + $margin / 100);
        // Pièces : nombre entier ; mètres, m² et litres : au centième supérieur.
        $needed = $m['unit'] === 'u' ? ceil(self::round($needed, 6)) : self::round(ceil(self::round($needed * 100, 6)) / 100);
        $pack = (float) ($m['pack'] ?? 0);
        $packs = $pack > 0 ? (int) ceil(self::round($needed / $pack, 6)) : null;

        return [
            'key' => $m['key'],
            'name' => $m['name'],
            'category' => $m['category'],
            'base' => $base,
            'base_unit' => $baseUnit,
            'coats' => $coats,
            'detail' => $detail.($margin > 0 ? ' + '.self::format($margin).' % de marge' : ''),
            'quantity' => $needed,
            'unit' => $m['unit'],
            'pack' => $pack > 0 ? $pack : null,
            'pack_label' => $m['pack_label'],
            'packs' => $packs,
            'catalog_item_id' => $m['catalog_item_id'] ?? null,
        ];
    }
}
