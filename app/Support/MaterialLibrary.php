<?php

namespace App\Support;

use App\Services\MeasurementCalculator;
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
        'flashing' => 'Solin',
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
        $bases['scaffold:area'] = 'Échafaudage (m²)';
        $bases['scaffold:length'] = 'Échafaudage (ml)';
        $bases['fixed'] = 'Quantité saisie';

        return $bases;
    }

    public const CATEGORIES = [
        'couverture' => 'Couverture',
        'zinguerie' => 'Zinguerie',
        'traitement' => 'Traitement',
        'peinture' => 'Peinture',
        'isolation' => 'Isolation',
        'fixations' => 'Fixations et consommables',
        'divers' => 'Divers',
    ];

    /** Unités proposées pour vos matériaux et les matériaux ajoutés au métré. */
    public const UNITS = [
        'u' => 'pièce (u)', 'm²' => 'm²', 'ml' => 'ml', 'L' => 'litre (L)', 'kg' => 'kg', 'm³' => 'm³',
        'sac' => 'sac', 'rouleau' => 'rouleau', 'boîte' => 'boîte', 'seau' => 'seau', 'bidon' => 'bidon',
        'botte' => 'botte', 'paquet' => 'paquet', 'lot' => 'lot', 'palette' => 'palette',
    ];

    /** Unités au centième (les autres se comptent en entiers : pièces, sacs, rouleaux…). */
    public const DECIMAL_UNITS = ['m²', 'ml', 'L', 'kg', 'm³'];

    /** Vos matériaux : façon de calculer la quantité. */
    public const CUSTOM_RULES = [
        'per' => 'Quantité par m², par ml ou par pièce',
        'coverage' => 'Rendement (peinture, traitement)',
        'rows' => 'Tuile ou ardoise, rang par rang',
        'fixed' => 'Quantité fixe par chantier',
    ];

    /** Réglages : vos matériaux (clé « perso_N »). */
    public const CUSTOM_SETTING = 'metre.custom_materials';

    /** Pièces comptées : saisies, ou déduites des longueurs et des ouvertures. */
    public const COUNT_TYPES = [
        'downpipes' => 'Descentes',
        'ends' => 'Fonds de gouttière',
        'corners' => 'Angles de gouttière',
        'ridge_ends' => 'Abouts de faîtage',
        'hip_meets' => 'Rencontres d\'arêtiers',
        'hip_ends' => 'Abouts d\'arêtier',
        'roof_windows' => 'Fenêtres de toit',
        'chimneys' => 'Cheminées',
        'vents' => 'Sorties de toit',
    ];

    /** Pièces comptées modifiables dans le métré (les autres viennent des ouvertures). */
    public const COUNT_INPUTS = ['downpipes', 'ends', 'corners', 'ridge_ends', 'hip_meets', 'hip_ends'];

    /** Pièces liées à la forme du toit ou aux ouvertures : 0 est normal (ce toit n'en a pas). */
    public const SHAPE_COUNTS = ['ridge_ends', 'hip_meets', 'hip_ends', 'roof_windows', 'chimneys', 'vents'];

    /** Ouvertures : type, et pièce comptée pour leurs raccords. */
    public const OPENING_KINDS = [
        '' => 'Fenêtre, porte… (déduite)',
        'roof_window' => 'Fenêtre de toit',
        'chimney' => 'Cheminée',
        'vent' => 'Sortie de toit (ventilation)',
    ];

    /** @var array<string, string> */
    public const OPENING_COUNTS = ['roof_window' => 'roof_windows', 'chimney' => 'chimneys', 'vent' => 'vents'];

    /**
     * Portes et fenêtres courantes, ajoutées d'un geste au métré (largeur × hauteur en cm, à corriger si besoin).
     *
     * @var list<array{label: string, kind: string, w: int, h: int}>
     */
    public const QUICK_OPENINGS = [
        ['label' => 'Fenêtre', 'kind' => '', 'w' => 120, 'h' => 135],
        ['label' => 'Porte', 'kind' => '', 'w' => 90, 'h' => 215],
        ['label' => 'Porte-fenêtre', 'kind' => '', 'w' => 120, 'h' => 215],
        ['label' => 'Porte de garage', 'kind' => '', 'w' => 240, 'h' => 200],
        ['label' => 'Fenêtre de toit', 'kind' => 'roof_window', 'w' => 78, 'h' => 98],
    ];

    /**
     * Fixation des tuiles en partie courante (rives, égout, faîtage, arêtiers et noues toujours fixés) :
     * libellé du choix, part des autres tuiles fixées, texte du détail.
     *
     * @var array<string, array{0: string, 1: float, 2: string}>
     */
    public const FIXING = [
        '' => ['Rives, égout et faîtage seulement', 0.0, 'partie courante non fixée'],
        'third' => ['Et 1 tuile sur 3 ailleurs', 1 / 3, '1 tuile sur 3 ailleurs'],
        'half' => ['Et 1 tuile sur 2 ailleurs', 0.5, '1 tuile sur 2 ailleurs'],
        'all' => ['Toutes les tuiles', 1.0, 'toutes les autres'],
    ];

    /**
     * Difficulté du chantier : majoration du temps de main d'œuvre (en %), modifiable dans les réglages.
     *
     * @var array<string, array{0: string, 1: string, 2: float}>
     */
    public const DIFFICULTY = [
        'steep' => ['Pente forte (plus de 45°)', 'pente forte', 15],
        'high' => ['Hauteur : R+2 et plus', 'R+2 et plus', 10],
        'access' => ['Accès difficile (rue étroite, cour, toiture fragile…)', 'accès difficile', 20],
    ];

    /**
     * Dépose de l'ancienne couverture : poids au m² (kg) et densité en vrac (kg/m³), modifiables dans les réglages.
     *
     * @var array<string, array{0: string, 1: float, 2: float}>
     */
    public const REMOVAL = [
        'tuile_meca' => ['Tuiles mécaniques', 45, 1000],
        'tuile_plate' => ['Tuiles plates', 70, 1100],
        'ardoise' => ['Ardoises', 30, 1300],
        'bac_acier' => ['Bac acier', 10, 150],
        'fibrociment' => ['Plaques fibrociment (amiante possible)', 17, 1100],
        'autre' => ['Autre couverture', 40, 1000],
    ];

    /**
     * basis « surface » ou « length » ; applies : types concernés ;
     * mode « per » : per unités par m² (ou par ml) ; mode « coverage » : coverage m² par litre × coats couches.
     *
     * @var array<string, array<string, mixed>>
     */
    public const DEFAULTS = [
        // Couverture (pans de toiture)
        'tuile_meca_gm' => ['name' => 'Tuiles mécaniques grand moule', 'category' => 'couverture', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'rows', 'per' => 10, 'pureau' => 0.40, 'width' => 0.25, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'tuile_meca_pm' => ['name' => 'Tuiles mécaniques petit moule', 'category' => 'couverture', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'rows', 'per' => 22, 'pureau' => 0.27, 'width' => 0.17, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'tuile_plate' => ['name' => 'Tuiles plates', 'category' => 'couverture', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'rows', 'per' => 61, 'pureau' => 0.10, 'width' => 0.165, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'tuile_canal' => ['name' => 'Tuiles canal', 'category' => 'couverture', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'per', 'per' => 28, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'ardoise' => ['name' => 'Ardoises naturelles 32 × 22', 'category' => 'couverture', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'rows', 'per' => 38, 'pureau' => 0.12, 'width' => 0.22, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'bac_acier' => ['name' => 'Bac acier (plaques sur mesure)', 'category' => 'couverture', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'sheets', 'per' => 1.1, 'width' => 1.0, 'unit' => 'm²', 'pack' => null, 'pack_label' => null],
        'shingle' => ['name' => 'Bardeaux bitumés (shingle)', 'category' => 'couverture', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'per', 'per' => 1, 'unit' => 'm²', 'pack' => 3, 'pack_label' => 'paquet de 3 m²'],
        'ecran' => ['name' => 'Écran sous-toiture', 'category' => 'couverture', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'per', 'per' => 1.1, 'unit' => 'm²', 'pack' => 75, 'pack_label' => 'rouleau de 75 m²'],
        // Liteaux, tuiles de rive, crochets d'ardoise : comptés d'après la tuile ou l'ardoise choisie (follow) ; sinon « per ».
        'liteaux' => ['name' => 'Liteaux', 'category' => 'couverture', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'per', 'per' => 3, 'follow' => 'battens', 'unit' => 'ml', 'pack' => 4, 'pack_label' => 'longueur de 4 m'],
        'contre_liteaux' => ['name' => 'Contre-liteaux', 'category' => 'couverture', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'per', 'per' => 1.7, 'unit' => 'ml', 'pack' => 4, 'pack_label' => 'longueur de 4 m'],
        // Couverture (longueurs et pièces comptées)
        'faitieres' => ['name' => 'Faîtières', 'category' => 'couverture', 'basis' => 'length', 'applies' => ['ridge'], 'mode' => 'per', 'per' => 2.5, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'aretieres' => ['name' => 'Arêtières', 'category' => 'couverture', 'basis' => 'length', 'applies' => ['hip'], 'mode' => 'per', 'per' => 2.5, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'abouts_faitage' => ['name' => 'Abouts de faîtage', 'category' => 'couverture', 'basis' => 'count', 'applies' => ['ridge_ends'], 'mode' => 'per', 'per' => 1, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'rencontres' => ['name' => 'Rencontres (faîtage et arêtiers)', 'category' => 'couverture', 'basis' => 'count', 'applies' => ['hip_meets'], 'mode' => 'per', 'per' => 1, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'abouts_aretier' => ['name' => 'Abouts d\'arêtier', 'category' => 'couverture', 'basis' => 'count', 'applies' => ['hip_ends'], 'mode' => 'per', 'per' => 1, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'closoir' => ['name' => 'Closoir ventilé', 'category' => 'couverture', 'basis' => 'length', 'applies' => ['ridge', 'hip'], 'mode' => 'per', 'per' => 1, 'unit' => 'ml', 'pack' => 5, 'pack_label' => 'rouleau de 5 m'],
        'tuiles_rive' => ['name' => 'Tuiles de rive', 'category' => 'couverture', 'basis' => 'length', 'applies' => ['verge'], 'mode' => 'per', 'per' => 3, 'follow' => 'verge', 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'bande_egout' => ['name' => 'Bande d\'égout (sous l\'écran)', 'category' => 'couverture', 'basis' => 'length', 'applies' => ['eaves'], 'mode' => 'per', 'per' => 1, 'unit' => 'ml', 'pack' => 2, 'pack_label' => 'longueur de 2 m'],
        'peigne_egout' => ['name' => 'Peigne d\'égout (grille anti-oiseaux)', 'category' => 'couverture', 'basis' => 'length', 'applies' => ['eaves'], 'mode' => 'per', 'per' => 1, 'unit' => 'ml', 'pack' => 1, 'pack_label' => 'longueur de 1 m'],
        'chatieres' => ['name' => 'Chatières (ventilation de la toiture)', 'category' => 'couverture', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'per', 'per' => 0.07, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'raccords_fenetre' => ['name' => 'Raccords de fenêtre de toit', 'category' => 'couverture', 'basis' => 'count', 'applies' => ['roof_windows'], 'mode' => 'per', 'per' => 1, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'tuiles_douille' => ['name' => 'Tuiles à douille (sorties de toit)', 'category' => 'couverture', 'basis' => 'count', 'applies' => ['vents'], 'mode' => 'per', 'per' => 1, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        // Zinguerie
        'noue_zinc' => ['name' => 'Noue en zinc', 'category' => 'zinguerie', 'basis' => 'length', 'applies' => ['valley'], 'mode' => 'per', 'per' => 1, 'unit' => 'ml', 'pack' => 2, 'pack_label' => 'longueur de 2 m'],
        'gouttiere' => ['name' => 'Gouttière', 'category' => 'zinguerie', 'basis' => 'length', 'applies' => ['eaves'], 'mode' => 'per', 'per' => 1, 'unit' => 'ml', 'pack' => 4, 'pack_label' => 'longueur de 4 m'],
        'crochets' => ['name' => 'Crochets de gouttière (tous les 50 cm)', 'category' => 'zinguerie', 'basis' => 'length', 'applies' => ['eaves'], 'mode' => 'per', 'per' => 2, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'descente' => ['name' => 'Tuyau de descente', 'category' => 'zinguerie', 'basis' => 'length', 'applies' => ['downpipe'], 'mode' => 'per', 'per' => 1, 'unit' => 'ml', 'pack' => 2, 'pack_label' => 'longueur de 2 m'],
        'bande_rive' => ['name' => 'Bande de rive', 'category' => 'zinguerie', 'basis' => 'length', 'applies' => ['verge'], 'mode' => 'per', 'per' => 1, 'unit' => 'ml', 'pack' => 2, 'pack_label' => 'longueur de 2 m'],
        'bande_solin' => ['name' => 'Bande de solin (zinc ou plomb)', 'category' => 'zinguerie', 'basis' => 'length', 'applies' => ['flashing'], 'mode' => 'per', 'per' => 1, 'unit' => 'ml', 'pack' => 2, 'pack_label' => 'longueur de 2 m'],
        'abergements' => ['name' => 'Abergements de cheminée', 'category' => 'zinguerie', 'basis' => 'count', 'applies' => ['chimneys'], 'mode' => 'per', 'per' => 1, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'naissances' => ['name' => 'Naissances (une par descente)', 'category' => 'zinguerie', 'basis' => 'count', 'applies' => ['downpipes'], 'mode' => 'per', 'per' => 1, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'crapaudines' => ['name' => 'Crapaudines (une par descente)', 'category' => 'zinguerie', 'basis' => 'count', 'applies' => ['downpipes'], 'mode' => 'per', 'per' => 1, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'coudes' => ['name' => 'Coudes de descente', 'category' => 'zinguerie', 'basis' => 'count', 'applies' => ['downpipes'], 'mode' => 'per', 'per' => 2, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'colliers' => ['name' => 'Colliers de descente (tous les 2 m)', 'category' => 'zinguerie', 'basis' => 'length', 'applies' => ['downpipe'], 'mode' => 'per', 'per' => 0.5, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'fonds' => ['name' => 'Fonds de gouttière', 'category' => 'zinguerie', 'basis' => 'count', 'applies' => ['ends'], 'mode' => 'per', 'per' => 1, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'angles' => ['name' => 'Angles de gouttière', 'category' => 'zinguerie', 'basis' => 'count', 'applies' => ['corners'], 'mode' => 'per', 'per' => 1, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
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
        // Fixations et consommables
        'vis_bac' => ['name' => 'Vis de fixation bac acier', 'category' => 'fixations', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'per', 'per' => 6, 'unit' => 'u', 'pack' => 250, 'pack_label' => 'boîte de 250'],
        'crochets_ardoise' => ['name' => 'Crochets d\'ardoise (un par ardoise)', 'category' => 'fixations', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'per', 'per' => 38, 'follow' => 'ardoise', 'unit' => 'u', 'pack' => 1000, 'pack_label' => 'boîte de 1000'],
        // Fixation des tuiles : rives, égout, faîtage, arêtiers et noues, plus la partie courante choisie (1 sur 3, 1 sur 2, toutes).
        'fixations_tuiles' => ['name' => 'Crochets ou clous de fixation des tuiles', 'category' => 'fixations', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'per', 'per' => 3, 'follow' => 'fixing', 'unit' => 'u', 'pack' => 250, 'pack_label' => 'boîte de 250'],
        'pointes_liteaux' => ['name' => 'Pointes pour liteaux et contre-liteaux', 'category' => 'fixations', 'basis' => 'surface', 'applies' => ['roof'], 'mode' => 'per', 'per' => 9, 'unit' => 'u', 'pack' => 500, 'pack_label' => 'boîte de 500'],
        'mastic' => ['name' => 'Mastic d\'étanchéité (cartouches)', 'category' => 'fixations', 'basis' => 'length', 'applies' => ['valley', 'other'], 'mode' => 'per', 'per' => 0.17, 'unit' => 'u', 'pack' => null, 'pack_label' => null],
        'bande_alu' => ['name' => 'Bande d\'étanchéité alu (solins)', 'category' => 'fixations', 'basis' => 'length', 'applies' => ['flashing', 'other'], 'mode' => 'per', 'per' => 1.1, 'unit' => 'ml', 'pack' => 10, 'pack_label' => 'rouleau de 10 m'],
    ];

    /** Matériaux de couverture : un ensemble de couverture remplace celle déjà cochée. */
    public const COVERINGS = ['tuile_meca_gm', 'tuile_meca_pm', 'tuile_plate', 'tuile_canal', 'ardoise', 'bac_acier', 'shingle'];

    /** Ensembles de matériaux cochés d'un geste dans le métré (on décoche ensuite ce qui ne sert pas). */
    public const PACKS = [
        'tuiles' => ['label' => 'Tuiles mécaniques', 'keys' => ['tuile_meca_gm', 'ecran', 'liteaux', 'contre_liteaux', 'faitieres', 'abouts_faitage', 'closoir', 'tuiles_rive', 'bande_egout', 'peigne_egout', 'chatieres', 'fixations_tuiles', 'pointes_liteaux']],
        'tuiles_plates' => ['label' => 'Tuiles plates', 'keys' => ['tuile_plate', 'ecran', 'liteaux', 'contre_liteaux', 'faitieres', 'abouts_faitage', 'closoir', 'tuiles_rive', 'bande_egout', 'chatieres', 'fixations_tuiles', 'pointes_liteaux']],
        'ardoises' => ['label' => 'Ardoises', 'keys' => ['ardoise', 'crochets_ardoise', 'ecran', 'liteaux', 'contre_liteaux', 'faitieres', 'abouts_faitage', 'closoir', 'bande_egout', 'chatieres', 'pointes_liteaux']],
        'bac_acier' => ['label' => 'Bac acier', 'keys' => ['bac_acier', 'vis_bac', 'closoir', 'bande_rive']],
        'zinguerie' => ['label' => 'Gouttières et descentes', 'keys' => ['gouttiere', 'crochets', 'descente', 'naissances', 'crapaudines', 'coudes', 'colliers', 'fonds']],
        'traitement' => ['label' => 'Démoussage et hydrofuge', 'keys' => ['demoussant', 'hydrofuge']],
        'facade' => ['label' => 'Peinture de façade', 'keys' => ['fixateur', 'peinture_facade']],
    ];

    /** Champs modifiables dans les réglages. */
    public const EDITABLE = ['name', 'per', 'coverage', 'coats', 'pureau', 'width', 'min_slope', 'pack', 'pack_label', 'cost', 'detail_cost', 'catalog_item_id', 'enabled'];

    /** Valeurs du calcul : un réglage vide ou à 0 (anciens réglages) garde la valeur par défaut. */
    private const CALC_FIELDS = ['per', 'coverage', 'coats', 'pureau', 'width'];

    public function __construct(private Settings $settings) {}

    /** Couverture montrée par la maison 3D (motif du toit) pour chaque matériau de couverture de la liste. */
    public const COVERING_3D = [
        'tuile_meca_gm' => 'mecanique', 'tuile_meca_pm' => 'mecanique', 'tuile_plate' => 'plate', 'tuile_canal' => 'canal',
        'ardoise' => 'ardoise', 'bac_acier' => 'bac_acier', 'shingle' => 'shingle',
    ];

    /**
     * Matériau → couverture de la maison 3D : ceux de la liste, et vos matériaux de couverture d'après leur nom
     * (« ardoise », « zinc », « bac acier »…).
     *
     * @return array<string, string>
     */
    public function coverings3d(): array
    {
        $map = [];
        foreach ($this->all() as $key => $m) {
            if (isset(self::COVERING_3D[$key])) {
                $map[$key] = self::COVERING_3D[$key];
            } elseif (! empty($m['custom']) && ($m['category'] ?? '') === 'couverture') {
                $name = mb_strtolower((string) ($m['name'] ?? ''));
                $found = match (true) {
                    str_contains($name, 'ardoise') => 'ardoise',
                    str_contains($name, 'zinc') => 'zinc',
                    (bool) preg_match('/\bbac\b|acier|t[ôo]le/u', $name) => 'bac_acier',
                    (bool) preg_match('/canal|romane/u', $name) => 'canal',
                    (bool) preg_match('/shingle|bardeau/u', $name) => 'shingle',
                    str_contains($name, 'tuile') && str_contains($name, 'plate') => 'plate',
                    (bool) preg_match('/^tuiles?\b/u', $name) => 'mecanique',
                    default => null,
                };
                if ($found !== null) {
                    $map[$key] = $found;
                }
            }
        }

        return $map;
    }

    /**
     * Couverture d'un métré pour la maison 3D : le premier matériau de couverture coché (hors options d'abord).
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string>|null  $map  coverings3d(), s'il est déjà connu
     */
    public function coveringOf(array $data, ?array $map = null): ?string
    {
        $map ??= $this->coverings3d();
        $chosen = array_values(array_filter((array) ($data['materials'] ?? []), fn ($c) => is_array($c) && isset($map[$c['key'] ?? ''])));
        usort($chosen, fn ($a, $b) => (int) ! empty($a['option']) <=> (int) ! empty($b['option']));

        return $chosen ? $map[$chosen[0]['key']] : null;
    }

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
            $material = $default + ['coverage' => null, 'coats' => null, 'per' => null, 'pureau' => null, 'width' => null, 'min_slope' => null, 'follow' => null, 'cost' => null, 'detail_cost' => null, 'catalog_item_id' => null, 'enabled' => true];
            foreach (self::EDITABLE as $field) {
                if (! array_key_exists($field, (array) ($custom[$key] ?? []))) {
                    continue;
                }
                $value = $custom[$key][$field];
                if (in_array($field, self::CALC_FIELDS, true) && ! (is_numeric($value) && (float) $value > 0)) {
                    continue;
                }
                $material[$field] = $value;
            }
            $materials[$key] = $material + ['key' => $key, 'custom' => false, 'deleted' => false, 'slate' => $key === 'ardoise', 'price' => null];
        }
        // Vos matériaux, après ceux de la liste (même ceux retirés : les anciens métrés les calculent encore).
        foreach ($this->custom() as $key => $definition) {
            $materials[$key] = self::customEntry($key, (array) $definition);
        }

        return $materials;
    }

    /**
     * Vos matériaux tels qu'enregistrés dans les réglages.
     *
     * @return array<string, array<string, mixed>>
     */
    public function custom(): array
    {
        return array_filter((array) $this->settings->get(self::CUSTOM_SETTING, []), fn ($d, $k) => is_array($d) && preg_match('/^perso_\d+$/', (string) $k), ARRAY_FILTER_USE_BOTH);
    }

    /** @param  array<string, array<string, mixed>>  $definitions */
    public function saveCustom(array $definitions): void
    {
        $this->settings->set([self::CUSTOM_SETTING => $definitions]);
    }

    /** Clé du prochain matériau perso : « perso_1 », « perso_2 »… (jamais réutilisée). */
    public function nextCustomKey(): string
    {
        $numbers = array_map(fn ($k) => (int) substr((string) $k, 6), array_keys($this->custom()));

        return 'perso_'.(($numbers ? max($numbers) : 0) + 1);
    }

    /**
     * Ajoute un matériau perso et renvoie sa clé.
     *
     * @param  array<string, mixed>  $definition
     */
    public function addCustom(array $definition): string
    {
        $key = $this->nextCustomKey();
        $all = $this->custom();
        $all[$key] = $definition + ['enabled' => true, 'deleted' => false];
        $this->saveCustom($all);

        return $key;
    }

    /**
     * Libellé des prix du métré et de ses matériaux : en franchise de TVA, il n'y a pas de TVA,
     * les prix saisis et affichés sont donc TTC ; une entreprise assujettie garde le HT.
     */
    public static function priceTax(): string
    {
        return app(Settings::class)->get('vat.regime') === 'franchise' ? 'TTC' : 'HT';
    }

    /**
     * Ce qu'il manque à un matériau perso pour être calculé (sinon 0 dans le métré), ou null s'il est complet.
     *
     * @param  array<string, mixed>  $m  définition enregistrée ou entrée de la bibliothèque
     */
    public static function customMissing(array $m): ?string
    {
        $positive = fn (string $field) => is_numeric($m[$field] ?? null) && (float) $m[$field] > 0;

        return match ($m['rule'] ?? 'per') {
            'fixed' => $positive('per') ? null : 'la quantité par chantier',
            'coverage' => $positive('coverage') ? null : 'le rendement',
            'rows' => ($positive('pureau') && $positive('width')) || $positive('per') ? null : 'le pureau et la largeur utile',
            default => $positive('per') ? null : 'la quantité par m², par ml ou par pièce',
        };
    }

    /**
     * « Calculé sur » d'un matériau perso : surface, longueur ou pièce comptée.
     *
     * @return array<string, string>
     */
    public static function customBases(): array
    {
        $bases = [];
        foreach (self::SURFACE_TOTALS as $type => $label) {
            $bases["surface:$type"] = "$label (m²)";
        }
        $bases['surface:all'] = 'Toutes les surfaces (m²)';
        foreach (self::LENGTH_TYPES as $type => $label) {
            $bases["length:$type"] = "$label (ml)";
        }
        foreach (self::COUNT_TYPES as $type => $label) {
            $bases["count:$type"] = "$label (par pièce)";
        }

        return $bases;
    }

    /**
     * Matériau perso, dans la même forme que ceux de la liste (calcul, métré, réglages).
     *
     * @param  array<string, mixed>  $d
     * @return array<string, mixed>
     */
    public static function customEntry(string $key, array $d): array
    {
        $rule = array_key_exists((string) ($d['rule'] ?? ''), self::CUSTOM_RULES) ? (string) $d['rule'] : 'per';
        $base = array_key_exists((string) ($d['base'] ?? ''), self::customBases()) ? (string) $d['base'] : 'surface:roof';
        [$basis, $type] = explode(':', $rule === 'rows' ? 'surface:roof' : $base, 2);
        $applies = $basis === 'surface' && $type === 'all' ? array_keys(self::SURFACE_TYPES) : [$type];
        $number = fn ($v) => is_numeric($v) && $v > 0 ? (float) $v : null;
        $pureau = $number($d['pureau'] ?? null);
        $width = $number($d['width'] ?? null);
        $unit = match ($rule) {
            'rows' => 'u',
            'coverage' => 'L',
            default => array_key_exists((string) ($d['unit'] ?? ''), self::UNITS) ? (string) $d['unit'] : 'u',
        };

        return [
            'key' => $key,
            'name' => trim((string) ($d['name'] ?? '')) ?: 'Matériau perso',
            'category' => array_key_exists((string) ($d['category'] ?? ''), self::CATEGORIES) ? (string) $d['category'] : 'divers',
            'basis' => $rule === 'fixed' ? 'fixed' : $basis,
            'applies' => $rule === 'fixed' ? [] : $applies,
            'mode' => match ($rule) {
                'coverage' => 'coverage',
                'rows' => 'rows',
                default => 'per',
            },
            // Tuile sans pureau ou largeur : quantité au m² ; sinon la quantité au m² se déduit des dimensions.
            'per' => $number($d['per'] ?? null) ?? ($rule === 'rows' && $pureau && $width ? round(1 / ($pureau * $width), 2) : 1.0),
            'pureau' => $rule === 'rows' ? $pureau : null,
            'width' => $rule === 'rows' ? $width : null,
            'coverage' => $rule === 'coverage' ? ($number($d['coverage'] ?? null) ?? 1.0) : null,
            'coats' => $rule === 'coverage' ? max(1, min(9, (int) ($d['coats'] ?? 1))) : null,
            'min_slope' => $rule === 'rows' ? $number($d['min_slope'] ?? null) : null,
            'follow' => null,
            'unit' => $unit,
            'pack' => $pack = $number($d['pack'] ?? null),
            // Conditionnement sans nom : « palette de 240 » pour une tuile, « lot de 25 sac » sinon.
            'pack_label' => $pack ? (trim((string) ($d['pack_label'] ?? '')) ?: ($rule === 'rows' ? 'palette de ' : 'lot de ').MeasurementCalculator::format($pack).($rule === 'rows' ? '' : ' '.$unit)) : null,
            'cost' => ($cost = (int) ($d['cost'] ?? 0)) > 0 ? $cost : null,
            'detail_cost' => ($detail = (int) ($d['detail_cost'] ?? 0)) > 0 ? $detail : null,
            // Prix de vente HT par unité pour le devis (si pas de prestation de la bibliothèque).
            'price' => ($price = (int) ($d['price'] ?? 0)) > 0 ? $price : null,
            'catalog_item_id' => ($id = (int) ($d['catalog_item_id'] ?? 0)) > 0 ? $id : null,
            'enabled' => (bool) ($d['enabled'] ?? true),
            'deleted' => (bool) ($d['deleted'] ?? false),
            'custom' => true,
            'slate' => $rule === 'rows' && ! empty($d['slate']),
            'rule' => $rule,
            'base' => $rule === 'fixed' ? null : ($rule === 'rows' ? 'surface:roof' : $base),
        ];
    }

    /**
     * Couvertures : celles de la liste et vos tuiles ou ardoises (un ensemble de couverture remplace
     * la couverture déjà cochée ; une couverture cochée = couverture refaite).
     *
     * @return list<string>
     */
    public function coverings(): array
    {
        $own = array_keys(array_filter($this->custom(), fn ($d) => ($d['rule'] ?? '') === 'rows'));

        return array_values(array_merge(self::COVERINGS, $own));
    }

    /**
     * Dépose : libellé, poids au m² et densité, avec les poids réglés par l'entreprise.
     *
     * @return array<string, array{label: string, kg: float, density: float}>
     */
    public function removal(): array
    {
        $custom = (array) $this->settings->get('metre.removal', []);
        $out = [];
        foreach (self::REMOVAL as $key => [$label, $kg, $density]) {
            $value = (float) ($custom[$key] ?? 0);
            $out[$key] = ['label' => $label, 'kg' => $value > 0 ? $value : (float) $kg, 'density' => (float) $density];
        }

        return $out;
    }

    /**
     * Difficulté du chantier : libellé, mot court et majoration du temps (%), avec les réglages de l'entreprise.
     *
     * @return array<string, array{label: string, short: string, percent: float}>
     */
    public function difficulty(): array
    {
        $custom = (array) $this->settings->get('metre.difficulty', []);
        $out = [];
        foreach (self::DIFFICULTY as $key => [$label, $short, $percent]) {
            $value = $custom[$key] ?? null;
            $out[$key] = ['label' => $label, 'short' => $short, 'percent' => is_numeric($value) && $value >= 0 ? (float) $value : (float) $percent];
        }

        return $out;
    }

    /**
     * Données du calcul pour le téléphone (public/js/measure-core.js) : les mêmes que le serveur.
     *
     * @return array<string, mixed>
     */
    public function calcConfig(): array
    {
        return [
            'library' => $this->all(),
            'surfaceTypes' => self::SURFACE_TYPES,
            'lengthTypes' => self::LENGTH_TYPES,
            'countTypes' => self::COUNT_TYPES,
            'serviceBases' => self::serviceBases(),
            'removal' => $this->removal(),
            'coverings' => $this->coverings(),
            'units' => self::UNITS,
            'shapeCounts' => self::SHAPE_COUNTS,
            'openingCounts' => self::OPENING_COUNTS,
            'fixing' => self::FIXING,
            'difficulty' => $this->difficulty(),
        ];
    }

    /** Matériaux proposés dans le métré (ni retirés, ni supprimés). */
    public function enabled(): array
    {
        return array_filter($this->all(), fn (array $m) => (bool) $m['enabled'] && ! $m['deleted']);
    }
}
