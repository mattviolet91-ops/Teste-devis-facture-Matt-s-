<?php

namespace App\Support;

use App\Models\CatalogItem;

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
        if ($item && self::unitKey($item->unit) !== self::unitKey($material['unit']) && $material['packs'] !== null) {
            return (float) $material['packs'];
        }

        return (float) ($item ? $material['quantity'] : ($material['packs'] ?? $material['quantity']));
    }

    /**
     * Prix de vente HT (centimes) d'une fourniture reliée à la bibliothèque, sinon null.
     *
     * @param  array<string, mixed>  $material
     */
    public static function selling(array $material, ?CatalogItem $item): ?int
    {
        return $item ? (int) round(self::quantity($material, $item) * $item->unit_price) : null;
    }
}
