<?php

namespace App\Support;

use App\Services\Settings;

/**
 * Matériaux du métré : quantité au m² ou au mètre linéaire, ou rendement pour les
 * peintures et traitements, et conditionnement. Valeurs par défaut courantes, à
 * ajuster dans Réglages → Matériaux (elles varient selon les modèles et marques).
 */
final class MaterialLibrary
{
    /** Types de surfaces du métré. */
    public const SURFACE_TYPES = [
        'roof' => 'Pan de toiture',
        'gable' => 'Pignon',
        'wall' => 'Mur / façade',
        'wood' => 'Boiseries (rives, dessous de toit, volets…)',
        'other' => 'Autre surface',
    ];

    /** Types de longueurs du métré. */
    public const LENGTH_TYPES = [
        'ridge' => 'Faîtage',
        'eaves' => 'Égout / gouttière',
        'verge' => 'Rive',
        'hip' => 'Arêtier',
        'valley' => 'Noue',
        'downpipe' => 'Descente',
        'other' => 'Autre longueur',
    ];

    /** Totaux par type de surface (libellés du résultat). */
    public const SURFACE_TOTALS = [
        'roof' => 'Toiture',
        'gable' => 'Pignons',
        'wall' => 'Murs et façades',
        'wood' => 'Boiseries',
        'other' => 'Autres surfaces',
    ];

    /**
     * Quantité d'une prestation du catalogue reprise du métré.
     *
     * @return array<string, string>
     */
    public static function serviceBases(): array
    {
        $bases = [];
        foreach (self::SURFACE_TOTALS as $type => $label) {
            $bases["surface:$type"] = "$label (m²)";
        }
        $bases['surface:all'] = 'Toutes les surfaces (m²)';
        foreach (self::LENGTH_TYPES as $type => $label) {
            $bases["length:$type"] = "$label (ml)";
        }
        $bases['length:all'] = 'Toutes les longueurs (ml)';
        $bases['fixed'] = 'Quantité saisie';

        return $bases;
    }

    public const CATEGORIES = [
        'couverture' => 'Couverture',
        'zinguerie' => 'Zinguerie',
        'traitement' => 'Traitement',
        'peinture' => 'Peinture',
        'isolation' => 'Isolation',
    ];

    /**
     * basis « surface » ou « length » ; applies : types concernés ;
     * mode « per » : per unités par m² (ou par ml) ; mode « coverage » : coverage m² par litre × coats couches.
     *
     * @var array<string, array<string, mixed>>
     */
    public const DEFAULTS = [
        // Couverture (pans de toiture)
        'tuile_meca_gm' => ['name' => 'Tuiles mécaniques grand moule', 'category' => 'couverture', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'per', 'per' => 10, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'tuile_meca_pm' => ['name' => 'Tuiles mécaniques petit moule', 'category' => 'couverture', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'per', 'per' => 22, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'tuile_plate' => ['name' => 'Tuiles plates', 'category' => 'couverture', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'per', 'per' => 65, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'tuile_canal' => ['name' => 'Tuiles canal', 'category' => 'couverture', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'per', 'per' => 28, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'ardoise' => ['name' => 'Ardoises naturelles 32 × 22', 'category' => 'couverture', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'per', 'per' => 37, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'bac_acier' => ['name' => 'Bac acier (recouvrements compris)', 'category' => 'couverture', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'per', 'per' => 1.1, 'unit' => 'm²', 'pack' => null, 'pack_label' => null],
        'shingle' => ['name' => 'Bardeaux bitumés (shingle)', 'category' => 'couverture', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'per', 'per' => 1, 'unit' => 'm²', 'pack' => 3, 'pack_label' => 'paquet de 3 m²'],
        'ecran' => ['name' => 'Écran sous-toiture', 'category' => 'couverture', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'per', 'per' => 1.1, 'unit' => 'm²', 'pack' => 75, 'pack_label' => 'rouleau de 75 m²'],
        'liteaux' => ['name' => 'Liteaux', 'category' => 'couverture', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'per', 'per' => 3, 'unit' => 'ml', 'pack' => 4, 'pack_label' => 'longueur de 4 m'],
        'contre_liteaux' => ['name' => 'Contre-liteaux', 'category' => 'couverture', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'per', 'per' => 1.7, 'unit' => 'ml', 'pack' => 4, 'pack_label' => 'longueur de 4 m'],
        // Couverture (longueurs)
        'faitieres' => ['name' => 'Faîtières', 'category' => 'couverture', 'basis' => 'length', 'applies' => ['ridge'], 'mode' => 'per', 'per' => 2.5, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'aretieres' => ['name' => 'Arêtières', 'category' => 'couverture', 'basis' => 'length', 'applies' => ['hip'], 'mode' => 'per', 'per' => 2.5, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'closoir' => ['name' => 'Closoir ventilé', 'category' => 'couverture', 'basis' => 'length', 'applies' => ['ridge', 'hip'], 'mode' => 'per', 'per' => 1, 'unit' => 'ml', 'pack' => 5, 'pack_label' => 'rouleau de 5 m'],
        'tuiles_rive' => ['name' => 'Tuiles de rive', 'category' => 'couverture', 'basis' => 'length', 'applies' => ['verge'], 'mode' => 'per', 'per' => 3, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        // Zinguerie
        'noue_zinc' => ['name' => 'Noue en zinc', 'category' => 'zinguerie', 'basis' => 'length', 'applies' => ['valley'], 'mode' => 'per', 'per' => 1, 'unit' => 'ml', 'pack' => 2, 'pack_label' => 'longueur de 2 m'],
        'gouttiere' => ['name' => 'Gouttière', 'category' => 'zinguerie', 'basis' => 'length', 'applies' => ['eaves'], 'mode' => 'per', 'per' => 1, 'unit' => 'ml', 'pack' => 4, 'pack_label' => 'longueur de 4 m'],
        'crochets' => ['name' => 'Crochets de gouttière (tous les 50 cm)', 'category' => 'zinguerie', 'basis' => 'length', 'applies' => ['eaves'], 'mode' => 'per', 'per' => 2, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'descente' => ['name' => 'Tuyau de descente', 'category' => 'zinguerie', 'basis' => 'length', 'applies' => ['downpipe'], 'mode' => 'per', 'per' => 1, 'unit' => 'ml', 'pack' => 2, 'pack_label' => 'longueur de 2 m'],
        'bande_rive' => ['name' => 'Bande de rive', 'category' => 'zinguerie', 'basis' => 'length', 'applies' => ['verge'], 'mode' => 'per', 'per' => 1, 'unit' => 'ml', 'pack' => 2, 'pack_label' => 'longueur de 2 m'],
        // Traitements
        'demoussant' => ['name' => 'Démoussant', 'category' => 'traitement', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'coverage', 'coverage' => 5, 'coats' => 1, 'unit' => 'L', 'pack' => 20, 'pack_label' => 'bidon de 20 L'],
        'hydrofuge' => ['name' => 'Hydrofuge', 'category' => 'traitement', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'coverage', 'coverage' => 4, 'coats' => 1, 'unit' => 'L', 'pack' => 20, 'pack_label' => 'bidon de 20 L'],
        'hydrofuge_facade' => ['name' => 'Hydrofuge façade', 'category' => 'traitement', 'basis' => 'surface', 'applies' => ['wall', 'gable'], 'mode' => 'coverage', 'coverage' => 4, 'coats' => 1, 'unit' => 'L', 'pack' => 20, 'pack_label' => 'bidon de 20 L'],
        // Peintures
        'peinture_toiture' => ['name' => 'Peinture de toiture', 'category' => 'peinture', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'coverage', 'coverage' => 6, 'coats' => 2, 'unit' => 'L', 'pack' => 15, 'pack_label' => 'pot de 15 L'],
        'fixateur' => ['name' => 'Fixateur / sous-couche façade', 'category' => 'peinture', 'basis' => 'surface', 'applies' => ['wall', 'gable'], 'mode' => 'coverage', 'coverage' => 8, 'coats' => 1, 'unit' => 'L', 'pack' => 15, 'pack_label' => 'pot de 15 L'],
        'peinture_facade' => ['name' => 'Peinture de façade', 'category' => 'peinture', 'basis' => 'surface', 'applies' => ['wall', 'gable'], 'mode' => 'coverage', 'coverage' => 6, 'coats' => 2, 'unit' => 'L', 'pack' => 15, 'pack_label' => 'pot de 15 L'],
        'peinture_boiserie' => ['name' => 'Peinture boiseries', 'category' => 'peinture', 'basis' => 'surface', 'applies' => ['wood'], 'mode' => 'coverage', 'coverage' => 12, 'coats' => 2, 'unit' => 'L', 'pack' => 2.5, 'pack_label' => 'pot de 2,5 L'],
        'lasure' => ['name' => 'Lasure boiseries', 'category' => 'peinture', 'basis' => 'surface', 'applies' => ['wood'], 'mode' => 'coverage', 'coverage' => 12, 'coats' => 3, 'unit' => 'L', 'pack' => 2.5, 'pack_label' => 'pot de 2,5 L'],
        'peinture_zinguerie' => ['name' => 'Peinture gouttières et descentes', 'category' => 'peinture', 'basis' => 'length', 'applies' => ['eaves', 'downpipe'], 'mode' => 'coverage', 'coverage' => 18, 'coats' => 2, 'unit' => 'L', 'pack' => 2.5, 'pack_label' => 'pot de 2,5 L'], // rendement en mètres par litre
        // Isolation
        'isolant' => ['name' => 'Isolant en rouleau', 'category' => 'isolation', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'per', 'per' => 1, 'unit' => 'm²', 'pack' => 4.5, 'pack_label' => 'rouleau de 4,5 m²'],
    ];

    /** Champs modifiables dans les réglages. */
    public const EDITABLE = ['name', 'per', 'coverage', 'coats', 'pack', 'pack_label', 'catalog_item_id', 'enabled'];

    public function __construct(private Settings $settings) {}

    /**
     * Matériaux avec les réglages de l'entreprise appliqués.
     *
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        $custom = (array) $this->settings->get('metre.materials', []);
        $materials = [];
        foreach (self::DEFAULTS as $key => $default) {
            $material = $default + ['coverage' => null, 'coats' => null, 'per' => null, 'catalog_item_id' => null, 'enabled' => true];
            foreach (self::EDITABLE as $field) {
                if (array_key_exists($field, (array) ($custom[$key] ?? []))) {
                    $material[$field] = $custom[$key][$field];
                }
            }
            $materials[$key] = $material + ['key' => $key];
        }

        return $materials;
    }

    /** @return array<string, array<string, mixed>> */
    public function enabled(): array
    {
        return array_filter($this->all(), fn (array $m) => (bool) $m['enabled']);
    }
}
