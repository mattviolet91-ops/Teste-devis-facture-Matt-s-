<?php

namespace App\Support;

use App\Models\CatalogItem;
use App\Services\MeasurementCalculator;

/**
 * Passage du métré au devis : quantité d'une fourniture reliée à la bibliothèque et
 * prix de vente estimé (même règle pour le devis, la page du métré et le téléphone).
 */
final class MeasurementQuote
{
    /** Unités comparables : « m2 » = « m² », « L » = « l », « m » = « ml ». */
    public static function unitKey(?string $unit): string
    {
        $unit = mb_strtolower(trim((string) $unit));

        return match ($unit) {
            'm2', 'm²' => 'm²',
            'm', 'ml', 'mètre', 'mètres' => 'ml',
            'l', 'litre', 'litres' => 'l',
            'u', 'unité', 'unités', 'pièce', 'pièces', 'pce', 'pcs' => 'u',
            default => $unit,
        };
    }

    /**
     * Quantité de la ligne de devis : dans l'unité du matériau si la prestation reliée a la même
     * unité (ml, m², L…), sinon en nombre de conditionnements (bidons, rouleaux…).
     *
     * @param  array<string, mixed>  $material
     */
    public static function quantity(array $material, ?CatalogItem $item): float
    {
        // Palettes entières, et la palette entamée en fraction (6 palettes + 131 tuiles de 240 = 6,55 palettes).
        $packs = $material['packs'] !== null
            ? (float) $material['packs'] + (($material['loose'] ?? null) && ($material['pack'] ?? 0) > 0 ? round($material['loose'] / $material['pack'], 2) : 0.0)
            : null;
        if ($item && self::unitKey($item->unit) !== self::unitKey($material['unit']) && $packs !== null) {
            return $packs;
        }
        // Sans prestation reliée : en conditionnements entiers seulement (sinon dans l'unité du matériau).
        if (! $item && $packs !== null && empty($material['loose']) && empty($material['price'])) {
            return $packs;
        }

        return (float) $material['quantity'];
    }

    /**
     * « 7 × palette de 240 », « 6 × palette de 240 + 131 u au détail », « 131 u au détail », ou null.
     *
     * @param  array<string, mixed>  $material
     */
    public static function packText(array $material): ?string
    {
        if (($material['packs'] ?? null) === null) {
            return null;
        }
        $loose = ($material['loose'] ?? null) ? MeasurementCalculator::format((float) $material['loose']).' '.$material['unit'].' au détail' : '';
        if ($material['packs'] <= 0) {
            return $loose !== '' ? $loose : null;
        }

        return $material['packs'].' × '.$material['pack_label'].($loose !== '' ? ' + '.$loose : '');
    }

    /**
     * Prix de vente HT (centimes) d'une fourniture reliée à la bibliothèque, sinon null.
     *
     * @param  array<string, mixed>  $material
     */
    public static function selling(array $material, ?CatalogItem $item): ?int
    {
        if ($item) {
            return (int) round(self::quantity($material, $item) * $item->unit_price);
        }

        // Votre prix de vente (matériau perso ou ajouté au métré), par unité.
        return ($material['price'] ?? null) ? (int) round((float) $material['quantity'] * $material['price']) : null;
    }
}
