<?php

namespace App\Services;

use App\Support\MaterialLibrary;

/**
 * Calcul d'un métré : surfaces (pans de toiture corrigés de la pente, pignons,
 * murs…), ouvertures déduites, longueurs, comptages de zinguerie, échafaudage,
 * dépose, quantités de matériaux (au m², par rangs de tuiles, en plaques sur
 * mesure…), prestations, temps de travail et coût d'achat.
 *
 * Le même calcul tourne dans le téléphone (public/js/measure-core.js), pour un
 * résultat immédiat même sans réseau : toute modification ici doit y être reportée
 * (un test compare les deux).
 */
class MeasurementCalculator
{
    /** Tuiles dont les tuiles de rive existent en gauche et en droite. */
    private const SIDED_TILES = ['tuile_meca_gm', 'tuile_meca_pm'];

    /** Cotes A et H de chaque forme de surface, pour dire laquelle manque. */
    private const DIMENSIONS = [
        'rect' => ['la longueur (A)', 'la largeur (H)'],
        'trapeze' => ['la grande base (A)', 'la hauteur (H)'],
        'triangle' => ['la base (A)', 'la hauteur (H)'],
        'gable' => ['la largeur (A)', 'la hauteur à l\'égout (H)'],
    ];

    public function __construct(private MaterialLibrary $library) {}

    /**
     * Nombre saisi (« 12,5 », « 12.5 », « 1 250 ») ou petit calcul (« 4,2×2+1,5 », « (12-0,5)/2 ») ;
     * 0 si vide ou invalide. Jamais négatif.
     */
    public static function number(mixed $value): float
    {
        $text = str_replace([' ', "\u{00A0}", "\u{202F}", ','], ['', '', '', '.'], trim((string) $value));
        if ($text === '') {
            return 0.0;
        }
        if (is_numeric($text)) {
            return max(0.0, (float) $text);
        }
        $expression = str_replace(['×', 'x', 'X', '÷', ':'], ['*', '*', '*', '/', '/'], $text);
        if (! preg_match('/^[0-9.+\-*\/()]+$/', $expression)) {
            return 0.0;
        }
        $position = 0;
        $result = self::sum($expression, $position);

        // Résultat arrondi au millionième (3 × 4,2 = 12,6 et non 12,600000000000001).
        return $result === null || $position !== strlen($expression) || ! is_finite($result) ? 0.0 : self::round(max(0.0, $result), 6);
    }

    private static function sum(string $s, int &$i): ?float
    {
        $value = self::product($s, $i);
        while ($value !== null && $i < strlen($s) && ($s[$i] === '+' || $s[$i] === '-')) {
            $operator = $s[$i++];
            $right = self::product($s, $i);
            if ($right === null) {
                return null;
            }
            $value = $operator === '+' ? $value + $right : $value - $right;
        }

        return $value;
    }

    private static function product(string $s, int &$i): ?float
    {
        $value = self::factor($s, $i);
        while ($value !== null && $i < strlen($s) && ($s[$i] === '*' || $s[$i] === '/')) {
            $operator = $s[$i++];
            $right = self::factor($s, $i);
            if ($right === null || ($operator === '/' && $right == 0.0)) {
                return null;
            }
            $value = $operator === '*' ? $value * $right : $value / $right;
        }

        return $value;
    }

    private static function factor(string $s, int &$i): ?float
    {
        if ($i >= strlen($s)) {
            return null;
        }
        if ($s[$i] === '-') {
            $i++;
            $value = self::factor($s, $i);

            return $value === null ? null : -$value;
        }
        if ($s[$i] === '(') {
            $i++;
            $value = self::sum($s, $i);
            if ($value === null || $i >= strlen($s) || $s[$i] !== ')') {
                return null;
            }
            $i++;

            return $value;
        }
        if (! preg_match('/\G(?:\d+(?:\.\d*)?|\.\d+)/', $s, $match, 0, $i)) {
            return null;
        }
        $i += strlen($match[0]);

        return (float) $match[0];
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

    /** Valeur « oui » d'une case cochée (« 1 », « on »…), comme dans le téléphone. */
    private static function flag(mixed $value): bool
    {
        return ! in_array((string) $value, ['', '0', 'false'], true);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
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
        // Fenêtres de toit, cheminées et sorties de toit : comptées pour leurs raccords ;
        // tour des cheminées (largeur et profondeur) en solin.
        $openingCounts = array_fill_keys(array_values(MaterialLibrary::OPENING_COUNTS), 0);
        $chimneyFlashing = 0.0;
        $openingNotes = [];
        foreach (array_values((array) ($data['openings'] ?? [])) as $i => $opening) {
            $opening = (array) $opening;
            $times = max(1, (int) self::number($opening['count'] ?? 1));
            $kind = (string) ($opening['kind'] ?? '');
            // Cote de plus de 20 : tapée en centimètres (fenêtre de toit 78 × 98). Lue en mètres,
            // l'ouverture couvrirait tout le pan, et ses tuiles, écran et liteaux tomberaient à 0.
            $w = self::number($opening['w'] ?? 0);
            $h = self::number($opening['h'] ?? 0);
            if ($w > 20 || $h > 20) {
                $w = $w > 20 ? $w / 100 : $w;
                $h = $h > 20 ? $h / 100 : $h;
                $label = trim((string) ($opening['label'] ?? ''));
                $openingNotes[] = 'Ouverture '.($i + 1).($label !== '' ? ' (« '.$label.' »)' : '').' : cotes lues en centimètres, soit '.self::format(self::round($w)).' × '.self::format(self::round($h)).' m.';
            }
            if (isset(MaterialLibrary::OPENING_COUNTS[$kind])) {
                $openingCounts[MaterialLibrary::OPENING_COUNTS[$kind]] += $times;
                if ($kind === 'chimney') {
                    $chimneyFlashing += 2 * ($w + $h) * $times;
                }
            }
            $area = $w * $h * $times;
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
        // Ouvertures aussi grandes que la surface : elle compterait 0 m² sans rien dire.
        foreach ($surfaces as $s) {
            if ($s['gross'] > 0 && $s['openings'] >= $s['gross']) {
                $problems[] = 'Surface '.$s['number'].' : les ouvertures ('.self::format($s['openings']).' m²) couvrent toute la surface ('.self::format($s['gross']).' m²), qui compte donc 0 m² : vérifiez leurs cotes, en mètres.';
            }
        }

        $bySurface = array_fill_keys(array_keys(MaterialLibrary::SURFACE_TYPES), 0.0);
        foreach ($surfaces as $surface) {
            $bySurface[$surface['type']] = self::round($bySurface[$surface['type']] + $surface['area']);
        }

        // Longueurs
        $lengths = [];
        $byLength = array_fill_keys(array_keys(MaterialLibrary::LENGTH_TYPES), 0.0);
        $lengthCounts = array_fill_keys(array_keys(MaterialLibrary::LENGTH_TYPES), 0);
        foreach (array_values((array) ($data['lengths'] ?? [])) as $length) {
            $length = (array) $length;
            $type = array_key_exists($length['type'] ?? '', MaterialLibrary::LENGTH_TYPES) ? $length['type'] : 'other';
            $count = max(1, (int) self::number($length['count'] ?? 1));
            $total = self::round(self::number($length['length'] ?? 0) * $count);
            $lengths[] = ['type' => $type, 'type_label' => MaterialLibrary::LENGTH_TYPES[$type], 'label' => trim((string) ($length['label'] ?? '')), 'total' => $total];
            $byLength[$type] = self::round($byLength[$type] + $total);
            if ($total > 0) {
                $lengthCounts[$type] += $count;
            }
        }
        if ($chimneyFlashing > 0) {
            $total = self::round($chimneyFlashing);
            $lengths[] = ['type' => 'flashing', 'type_label' => MaterialLibrary::LENGTH_TYPES['flashing'], 'label' => 'Tour des cheminées', 'total' => $total];
            $byLength['flashing'] = self::round($byLength['flashing'] + $total);
        }

        // Pièces comptées (saisies, sinon déduites des longueurs) : descentes, fonds et angles de gouttière ;
        // toit à croupes : une rencontre par bout de faîtage (une seule sans faîtage), un about par arêtier ;
        // abouts de faîtage aux bouts libres du faîtage ; fenêtres de toit, cheminées et sorties de toit des ouvertures.
        $given = (array) ($data['counts'] ?? []);
        $explicit = fn (string $key) => trim((string) ($given[$key] ?? '')) !== '';
        $count = fn (string $key, int $auto) => $explicit($key) ? (int) self::number($given[$key]) : $auto;
        $hipMeets = $count('hip_meets', $lengthCounts['hip'] > 0 ? ($lengthCounts['ridge'] > 0 ? min(2 * $lengthCounts['ridge'], (int) ceil($lengthCounts['hip'] / 2)) : 1) : 0);
        $counts = [
            'downpipes' => $count('downpipes', $lengthCounts['downpipe']),
            'ends' => $count('ends', 2 * $lengthCounts['eaves']),
            'corners' => $count('corners', 0),
            'ridge_ends' => $count('ridge_ends', max(0, 2 * $lengthCounts['ridge'] - $hipMeets)),
            'hip_meets' => $hipMeets,
            'hip_ends' => $count('hip_ends', $lengthCounts['hip']),
        ] + $openingCounts;

        // Échafaudage : longueur × hauteur de façade.
        $scaffold = ['area' => 0.0, 'length' => 0.0];
        foreach (array_values((array) ($data['scaffolds'] ?? [])) as $row) {
            $row = (array) $row;
            $times = max(1, (int) self::number($row['count'] ?? 1));
            $long = self::number($row['length'] ?? 0);
            $scaffold['area'] = self::round($scaffold['area'] + $long * self::number($row['height'] ?? 0) * $times);
            $scaffold['length'] = self::round($scaffold['length'] + $long * $times);
        }

        // Dépose de l'ancienne couverture : poids, volume, big bags et bennes.
        $removal = null;
        $kinds = $this->library->removal();
        $kind = (string) (((array) ($data['removal'] ?? []))['kind'] ?? '');
        if (isset($kinds[$kind]) && $bySurface['roof'] > 0) {
            $kg = self::number(((array) $data['removal'])['kg'] ?? '') ?: $kinds[$kind]['kg'];
            $weight = self::round($bySurface['roof'] * $kg, 0);
            $volume = self::round($weight / $kinds[$kind]['density'], 1);
            $removal = [
                'kind' => $kind,
                'label' => $kinds[$kind]['label'],
                'kg_per_m2' => $kg,
                'area' => $bySurface['roof'],
                'weight' => $weight,
                'volume' => $volume,
                'big_bags' => (int) ceil(self::round(max($weight / 1000, $volume), 6)),
                'skips' => (int) ceil(self::round(max($volume / 8, $weight / 8000), 6)),
            ];
        }

        // Matériaux choisis
        $library = $this->library->all();
        $choices = [];
        foreach (array_values((array) ($data['materials'] ?? [])) as $choice) {
            $choice = is_array($choice) ? $choice : ['key' => $choice];
            if (isset($library[$choice['key'] ?? ''])) {
                $choices[] = $choice;
            }
        }
        // Tuile ou ardoise posée rang par rang (la première hors option) : elle donne aussi
        // les liteaux (un par rang), les tuiles de rive (une par rang) et les crochets d'ardoise.
        $tile = null;
        foreach ($choices as $choice) {
            $m = $library[$choice['key']];
            $option = self::flag($choice['option'] ?? '');
            if ($m['mode'] === 'rows' && $m['basis'] === 'surface' && (float) $m['pureau'] > 0 && (float) $m['width'] > 0 && ($tile === null || ($tile['option'] && ! $option))) {
                $tile = $m + ['option' => $option];
            }
        }
        $materials = [];
        foreach ($choices as $choice) {
            $materials[] = $this->material($library[$choice['key']], $choice, $surfaces, $bySurface, $byLength, $counts, $margin, $tile);
        }

        // Matériau coché sans rien de mesuré pour lui : quantité 0, à compléter. Pas pour une pièce
        // que ce toit n'a pas (about, rencontre, cheminée…) ou dont le nombre est saisi à 0.
        $notes = [];
        if (array_sum($bySurface) + array_sum($byLength) > 0) {
            foreach ($materials as $material) {
                $m = $library[$material['key']];
                $applies = (array) $m['applies'];
                $zeroIsFine = $material['manual'] || ($m['basis'] === 'count'
                    && count(array_filter($applies, fn ($t) => in_array($t, MaterialLibrary::SHAPE_COUNTS, true) || $explicit($t))) === count($applies));
                if ($material['base'] <= 0 && ! $zeroIsFine) {
                    $notes[] = '« '.$material['name'].' » : quantité 0, '.self::missing($m).'.';
                }
            }
        }

        // Matériaux ajoutés au métré (pas dans la liste) : nom, quantité et unité saisis, prix facultatifs.
        foreach (array_values((array) ($data['extras'] ?? [])) as $i => $row) {
            $row = (array) $row;
            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $unit = array_key_exists((string) ($row['unit'] ?? ''), MaterialLibrary::UNITS) ? (string) $row['unit'] : 'u';
            $quantity = self::round(self::number($row['qty'] ?? ''));
            $cost = (int) round(self::number($row['cost'] ?? '') * 100);
            $price = (int) round(self::number($row['price'] ?? '') * 100);
            if ($quantity <= 0) {
                $notes[] = '« '.$name.' » : quantité 0, indiquez la quantité.';
            }
            $materials[] = [
                'key' => 'libre-'.($i + 1), 'name' => $name, 'category' => 'divers', 'mode' => 'free',
                'base' => $quantity, 'base_unit' => $unit, 'coats' => null, 'detail' => 'ajouté à ce métré',
                'quantity' => $quantity, 'unit' => $unit, 'pack' => null, 'pack_label' => null, 'packs' => null, 'loose' => null,
                'rows' => null, 'sheets' => null, 'unit_cost' => $cost > 0 ? $cost : null, 'detail_cost' => null,
                'cost' => $cost > 0 ? (int) self::round($quantity * $cost, 0) : null,
                'option' => self::flag($row['option'] ?? ''), 'catalog_item_id' => null, 'follows' => null,
                'manual' => true, 'calculated' => null, 'price' => $price > 0 ? $price : null, 'free' => true,
            ];
        }

        // Prestations du catalogue (main d'œuvre) : quantité reprise d'un total du métré.
        $bases = MaterialLibrary::serviceBases();
        $services = [];
        foreach (array_values((array) ($data['services'] ?? [])) as $service) {
            $service = (array) $service;
            $basis = array_key_exists($service['basis'] ?? '', $bases) ? $service['basis'] : 'fixed';
            $quantity = $this->basisQuantity($basis, $service['qty'] ?? '', $bySurface, $byLength, $scaffold);
            $perUnit = self::number($service['hours'] ?? '');
            $services[] = [
                'catalog_item_id' => (int) ($service['catalog_item_id'] ?? 0) ?: null,
                'basis' => $basis,
                'basis_label' => $bases[$basis],
                'quantity' => $quantity,
                'hours_per_unit' => $perUnit,
                'hours' => self::round($quantity * $perUnit),
                'option' => self::flag($service['option'] ?? ''),
            ];
        }

        // Oublis : ce qui est mesuré sans rien de prévu pour le couvrir (relecture avant d'envoyer le devis).
        $notes = array_merge($notes, $this->forgotten($library, $choices, $services, $byLength, $counts, $tile !== null, $removal !== null));

        // Temps de travail : heures des prestations (hors options), majorées si le chantier est difficile
        // (pente forte, hauteur, accès), en jours pour l'équipe.
        $team = max(1, (int) (self::number($data['team'] ?? '') ?: 2));
        $dayHours = self::number($data['day_hours'] ?? '') ?: 7.0;
        $baseHours = self::round(array_sum(array_map(fn ($s) => $s['option'] ? 0 : $s['hours'], $services)));
        $chosenDifficulty = (array) ($data['difficulty'] ?? []);
        $extra = 0.0;
        $extraLabels = [];
        foreach ($this->library->difficulty() as $key => $difficulty) {
            if (self::flag($chosenDifficulty[$key] ?? '') && $difficulty['percent'] > 0) {
                $extra += $difficulty['percent'];
                $extraLabels[] = $difficulty['short'];
            }
        }
        $hours = self::round($baseHours * (1 + $extra / 100));
        $time = [
            'hours' => $hours,
            'base_hours' => $baseHours,
            'extra' => $extra,
            'extra_labels' => $extraLabels,
            'team' => $team,
            'day_hours' => $dayHours,
            'days' => $hours > 0 ? ceil(self::round($hours / ($team * $dayHours) * 2, 6)) / 2 : 0.0,
        ];

        // Descentes : diamètre conseillé, 1 cm² de section par m² de toit en plan (règle courante).
        $plan = 0.0;
        foreach ($surfaces as $surface) {
            if ($surface['type'] === 'roof' && $surface['area'] > 0) {
                $plan += $surface['area'] / $surface['factor'];
            }
        }
        $plan = self::round($plan);
        $downpipe = null;
        if ($plan > 0 && $counts['downpipes'] > 0) {
            $per = self::round($plan / $counts['downpipes']);
            $diameter = null;
            foreach ([80, 100, 120] as $size) {
                if (M_PI * ($size / 20) ** 2 >= $per) {
                    $diameter = $size;
                    break;
                }
            }
            $downpipe = ['plan' => $plan, 'per' => $per, 'diameter' => $diameter];
        }

        // Alertes : couverture sous sa pente minimale (réglages), dépose de fibrociment (amiante).
        $warnings = $openingNotes;
        $coverings = $this->library->coverings();
        foreach ($choices as $choice) {
            $m = $library[$choice['key']];
            $min = (float) ($m['min_slope'] ?? 0);
            if ($min <= 0 || ! in_array($m['key'], $coverings, true)) {
                continue;
            }
            $low = array_filter($surfaces, fn ($s) => $s['type'] === 'roof' && $s['gross'] > 0 && $s['slope_pct'] !== null && $s['slope_pct'] < $min);
            if ($low) {
                $warnings[] = '« '.$m['name'].' » : pente minimale '.self::format($min, 1).' % (réglages) ; en dessous : '
                    .implode(', ', array_map(fn ($s) => '« '.($s['label'] !== '' ? $s['label'] : 'Surface '.$s['number']).' » ('.self::format($s['slope_pct'], 0).' %)', $low))
                    .'. Vérifiez la notice du fabricant (écran, recouvrement) ou choisissez une autre couverture.';
            }
        }
        if ($removal && $removal['kind'] === 'fibrociment') {
            $warnings[] = 'Fibrociment : les plaques posées avant juillet 1997 peuvent contenir de l\'amiante. Repérage amiante avant travaux obligatoire (à demander au client), retrait par une entreprise certifiée amiante, déchets en filière agréée avec bordereau de suivi (BSDA).';
        }

        return [
            'surfaces' => $surfaces,
            'lengths' => $lengths,
            'by_surface' => $bySurface,
            'by_length' => $byLength,
            'counts' => $counts,
            'scaffold' => $scaffold,
            'removal' => $removal,
            'materials' => $materials,
            'services' => $services,
            'time' => $time,
            'cost' => (int) array_sum(array_map(fn ($m) => $m['option'] ? 0 : (int) $m['cost'], $materials)),
            'margin' => $margin,
            'problems' => $problems,
            'notes' => $notes,
            'warnings' => $warnings,
            'downpipe' => $downpipe,
        ];
    }

    /** Ce qui couvre une longueur mesurée : conseil affiché quand rien n'est prévu. */
    private const FORGOTTEN_LENGTHS = [
        'ridge' => 'faîtières, closoir…',
        'hip' => 'arêtières, closoir…',
        'valley' => 'noue en zinc…',
        'verge' => 'tuiles de rive ou bande de rive…',
        'flashing' => 'bande de solin…',
    ];

    /** Pièce comptée → matériau qui la couvre (le second groupe seulement pour une couverture en tuiles ou ardoises). */
    private const FORGOTTEN_COUNTS = [
        'roof_windows' => 'raccords_fenetre',
        'chimneys' => 'abergements',
        'vents' => 'tuiles_douille',
    ];

    private const FORGOTTEN_TILE_COUNTS = [
        'ridge_ends' => 'abouts_faitage',
        'hip_meets' => 'rencontres',
        'hip_ends' => 'abouts_aretier',
    ];

    /**
     * Oublis : quand la couverture est refaite (couverture cochée ou dépose), les longueurs et pièces
     * mesurées sans matériau ni prestation ; quand la gouttière est cochée, les descentes.
     *
     * @param  array<string, array<string, mixed>>  $library
     * @param  list<array<string, mixed>>  $choices
     * @param  list<array<string, mixed>>  $services
     * @param  array<string, float>  $byLength
     * @param  array<string, int>  $counts
     * @return list<string>
     */
    private function forgotten(array $library, array $choices, array $services, array $byLength, array $counts, bool $tiled, bool $removal): array
    {
        $chosen = array_map(fn ($c) => $library[$c['key']], $choices);
        $lengthCovered = fn (string $type) => (bool) array_filter($chosen, fn ($m) => $m['basis'] === 'length' && in_array($type, (array) $m['applies'], true))
            || (bool) array_filter($services, fn ($s) => $s['catalog_item_id'] && in_array($s['basis'], ['length:'.$type, 'length:all'], true));
        $countCovered = fn (string $type) => (bool) array_filter($chosen, fn ($m) => $m['basis'] === 'count' && in_array($type, (array) $m['applies'], true));
        $coverings = $this->library->coverings();
        $reroof = $removal || (bool) array_filter($choices, fn ($c) => in_array($c['key'], $coverings, true) && ! self::flag($c['option'] ?? ''));

        $notes = [];
        if ($reroof) {
            foreach (self::FORGOTTEN_LENGTHS as $type => $hint) {
                if ($byLength[$type] > 0 && ! $lengthCovered($type)) {
                    $notes[] = 'Oubli ? '.MaterialLibrary::LENGTH_TYPES[$type].' : '.self::format($byLength[$type]).' ml mesurés, sans matériau ni prestation ('.$hint.').';
                }
            }
            foreach (self::FORGOTTEN_COUNTS + ($tiled ? self::FORGOTTEN_TILE_COUNTS : []) as $type => $key) {
                if ($counts[$type] > 0 && ! $countCovered($type) && ! empty($library[$key]['enabled'])) {
                    $notes[] = 'Oubli ? '.MaterialLibrary::COUNT_TYPES[$type].' : '.$counts[$type].', « '.$library[$key]['name'].' » n\'est pas coché.';
                }
            }
        }

        $gutter = (bool) array_filter($chosen, fn ($m) => $m['category'] === 'zinguerie' && $m['basis'] === 'length' && in_array('eaves', (array) $m['applies'], true));
        if ($gutter && ! $lengthCovered('downpipe')) {
            if ($counts['downpipes'] <= 0 && $byLength['downpipe'] <= 0) {
                $notes[] = 'Oubli ? Gouttière sans descente : ajoutez une longueur « Descente » (ou le nombre de descentes).';
            } elseif (! empty($library['descente']['enabled'])) {
                $notes[] = 'Oubli ? Descentes : '.($counts['downpipes'] > 0 ? $counts['downpipes'].' à poser' : self::format($byLength['downpipe']).' ml mesurés')
                    .', « '.$library['descente']['name'].' » n\'est pas coché.';
            }
        }

        return $notes;
    }

    /**
     * Ce qui manque pour calculer un matériau : « aucune longueur « Descente » saisie ».
     *
     * @param  array<string, mixed>  $m
     */
    private static function missing(array $m): string
    {
        $applies = (array) $m['applies'];

        return match ($m['basis']) {
            'count' => 'aucune pièce comptée ('.implode(', ', array_map(fn ($t) => mb_strtolower(MaterialLibrary::COUNT_TYPES[$t] ?? $t), $applies)).')',
            'length' => 'aucune longueur « '.implode(' » ou « ', array_map(fn ($t) => MaterialLibrary::LENGTH_TYPES[$t] ?? $t, $applies)).' » saisie',
            default => 'aucune surface « '.implode(' » ou « ', array_map(fn ($t) => MaterialLibrary::SURFACE_TYPES[$t] ?? $t, $applies)).' » saisie',
        };
    }

    /**
     * @param  array<string, float>  $bySurface
     * @param  array<string, float>  $byLength
     * @param  array{area: float, length: float}  $scaffold
     */
    private function basisQuantity(string $basis, mixed $fixed, array $bySurface, array $byLength, array $scaffold): float
    {
        $sum = fn (array $values) => self::round(array_sum($values));

        return match (true) {
            $basis === 'fixed' => self::round(self::number($fixed)),
            $basis === 'surface:all' => $sum($bySurface),
            $basis === 'length:all' => $sum($byLength),
            $basis === 'scaffold:area' => $scaffold['area'],
            $basis === 'scaffold:length' => $scaffold['length'],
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
        // Cote oubliée : la surface compterait 0 m² sans rien dire (et ses matériaux 0).
        if ($area <= 0 && ($a > 0 || $h > 0 || ($shape === 'trapeze' && $b > 0))) {
            $problems[] = "Surface $number : indiquez aussi ".self::DIMENSIONS[$shape][$h <= 0 ? 1 : 0].', sinon cette surface compte 0 m².';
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
            // Pour les rangs de tuiles et les plaques : largeurs et longueur du rampant (non arrondie).
            'a' => $a,
            'top' => $shape === 'trapeze' ? $b : ($shape === 'triangle' ? 0.0 : $a),
            'run' => $h * $factor,
        ];
    }

    /**
     * @param  array<string, mixed>  $m
     * @param  array<string, mixed>  $choice
     * @param  list<array<string, mixed>>  $surfaces
     * @param  array<string, float>  $bySurface
     * @param  array<string, float>  $byLength
     * @param  array<string, int>  $counts
     * @param  array<string, mixed>|null  $tile  tuile ou ardoise posée rang par rang, choisie dans ce métré
     * @return array<string, mixed>
     */
    private function material(array $m, array $choice, array $surfaces, array $bySurface, array $byLength, array $counts, float $margin, ?array $tile = null): array
    {
        $applies = (array) $m['applies'];
        $marginText = $margin > 0 ? ' + '.self::format($margin).' % de marge' : '';
        $coats = null;
        $sheets = null;
        $rows = null;
        $follows = null;
        $follow = (string) ($m['follow'] ?? '');
        $tileText = $tile ? $tile['name'].', pureau '.self::format((float) $tile['pureau'] * 100, 1).' cm' : '';

        if ($m['basis'] === 'fixed') {
            // Votre matériau « quantité fixe par chantier » : sans marge.
            $base = 1.0;
            $baseUnit = 'chantier';
            $needed = $this->roundUp((float) $m['per'], $m['unit']);
            $detail = 'quantité par chantier';
        } elseif ($m['basis'] === 'count') {
            $base = (float) array_sum(array_map(fn ($t) => $counts[$t] ?? 0, $applies));
            $baseUnit = 'u';
            $per = (float) $m['per'];
            // Pièces comptées : pas de marge.
            $needed = ceil(self::round($base * $per, 6));
            $labels = implode(' + ', array_map(fn ($t) => mb_strtolower(MaterialLibrary::COUNT_TYPES[$t] ?? $t), $applies));
            $detail = self::format($base).' ('.$labels.')'.($per !== 1.0 ? ' × '.self::format($per) : '');
        } else {
            $totals = $m['basis'] === 'length' ? $byLength : $bySurface;
            $base = self::round(array_sum(array_map(fn ($type) => $totals[$type] ?? 0, $applies)));
            $baseUnit = $m['basis'] === 'length' ? 'ml' : 'm²';
            $pureau = (float) ($m['pureau'] ?? 0);
            $width = (float) ($m['width'] ?? 0);
            $mode = $m['mode'];

            if ($follow === 'battens' && $tile && $m['basis'] === 'surface') {
                // Un liteau par rang de tuiles, plus celui de l'égout, sur chaque pan.
                [$length, $lines] = $this->battens($surfaces, $applies, (float) $tile['pureau']);
                $needed = $this->roundUp($length * (1 + $margin / 100), $m['unit']);
                $detail = 'un liteau par rang ('.$tileText.') : '.self::format($lines, 0).' lignes, '.self::format(self::round($length)).' ml'.$marginText;
                $follows = $follow;
            } elseif ($follow === 'verge' && $tile && $m['basis'] === 'length') {
                // Une tuile de rive par rang, sur chaque rive ; tuiles mécaniques : autant de gauches que de droites.
                $needed = ceil(self::round($base / (float) $tile['pureau'] * (1 + $margin / 100), 6));
                $sides = in_array($tile['key'], self::SIDED_TILES, true) && $needed > 0;
                if ($sides) {
                    $needed = 2 * ceil($needed / 2);
                }
                $detail = self::format($base).' ml de rive, une tuile par rang ('.$tileText.')'.$marginText
                    .($sides ? ' ; '.self::format($needed / 2, 0).' gauches et '.self::format($needed / 2, 0).' droites' : '');
                $follows = $follow;
            } elseif ($follow === 'fixing' && $tile && empty($tile['slate']) && $m['basis'] === 'surface') {
                // Tuiles fixées : toujours aux rives, à l'égout, au faîtage, aux arêtiers et aux noues ;
                // en partie courante selon la règle choisie (pente, zone de vent, notice du fabricant).
                [$tiles] = $this->tilesByRows($surfaces, (array) $tile['applies'], (float) $tile['pureau'], (float) $tile['width']);
                $rule = (string) ($choice['fixing'] ?? '');
                $rule = array_key_exists($rule, MaterialLibrary::FIXING) ? $rule : '';
                [, $share, $ruleText] = MaterialLibrary::FIXING[$rule];
                $verge = (int) ceil(self::round($byLength['verge'] / (float) $tile['pureau'], 6));
                $eaves = (int) ceil(self::round($byLength['eaves'] / (float) $tile['width'], 6));
                $top = (int) ceil(self::round(2 * ($byLength['ridge'] + $byLength['hip'] + $byLength['valley']) / (float) $tile['width'], 6));
                $current = max(0, (int) ceil(self::round($tiles, 6)) - $eaves - $top);
                $part = (int) ceil(self::round($current * $share, 6));
                $fixed = $verge + $eaves + $top + $part;
                $needed = ceil(self::round($fixed * (1 + $margin / 100), 6));
                $detail = 'rives '.self::format($verge, 0).' + égout '.self::format($eaves, 0).' + faîtage, arêtiers et noues '.self::format($top, 0)
                    .($share > 0 ? ' + '.$ruleText.' '.self::format($part, 0) : '')
                    .' = '.self::format($fixed, 0).($share > 0 ? '' : ', '.$ruleText).' ('.$tile['name'].')'.$marginText;
                $follows = $follow;
            } elseif ($follow === 'ardoise' && $tile && ! empty($tile['slate'])) {
                // Un crochet par ardoise.
                [$tiles] = $this->tilesByRows($surfaces, (array) $tile['applies'], (float) $tile['pureau'], (float) $tile['width']);
                $needed = ceil(self::round($tiles * (1 + $margin / 100), 6));
                $detail = 'un crochet par ardoise : '.self::format($needed, 0).' u'.($margin > 0 ? ', marge comprise' : '');
                $follows = $follow;
            } elseif ($mode === 'rows' && $m['basis'] === 'surface' && $pureau > 0 && $width > 0) {
                // Tuiles comptées rang par rang : longueur de chaque rang ÷ largeur utile.
                [$tiles, $rows] = $this->tilesByRows($surfaces, $applies, $pureau, $width);
                $needed = ceil(self::round($tiles * (1 + $margin / 100), 6));
                $detail = self::format($rows, 0).' rangs (pureau '.self::format($pureau * 100, 1).' cm, largeur utile '.self::format($width * 100, 1).' cm) : '.self::format(ceil(self::round($tiles, 6)), 0).' u'.$marginText;
            } elseif ($mode === 'sheets' && $m['basis'] === 'surface' && $width > 0) {
                // Plaques sur mesure : une longueur par rampant, sans marge (coupées à la commande).
                [$sheets, $sheetArea] = $this->sheets($surfaces, $applies, $width);
                $needed = self::round(ceil(self::round($sheetArea * 100, 6)) / 100);
                $detail = implode(' + ', array_map(fn ($s) => $s['count'].' plaque'.($s['count'] > 1 ? 's' : '').' de '.self::format($s['length']).' m', $sheets))
                    .' (largeur utile '.self::format($width).' m)';
            } elseif ($mode === 'coverage') {
                $coats = max(1, (int) (self::number($choice['coats'] ?? 0) ?: $m['coats'] ?: 1));
                $coverage = max(0.01, (float) $m['coverage']);
                $needed = $this->roundUp($base * $coats / $coverage * (1 + $margin / 100), $m['unit']);
                $detail = self::format($base).' '.$baseUnit.' × '.$coats.' couche'.($coats > 1 ? 's' : '').' ÷ '.self::format($coverage).' '.$baseUnit.'/L'.$marginText;
            } else {
                $per = (float) $m['per'];
                $needed = $this->roundUp($base * $per * (1 + $margin / 100), $m['unit']);
                $detail = ($per === 1.0 && $m['unit'] === $baseUnit
                    ? self::format($base).' '.$baseUnit
                    : self::format($base).' '.$baseUnit.' × '.self::format($per).' '.$m['unit'].'/'.$baseUnit).$marginText;
            }
        }

        // Quantité saisie dans le métré : elle remplace le calcul (gardé pour comparer).
        $calculated = $needed;
        $manual = trim((string) ($choice['qty'] ?? '')) !== '';
        if ($manual) {
            $needed = self::round(self::number($choice['qty']));
            $detail = 'quantité saisie (calcul : '.self::format($calculated).' '.$m['unit'].') · '.$detail;
            $sheets = null;
        }

        // Conditionnement (palette, rouleau, boîte…) ; s'il est aussi vendu à l'unité (palette entamée),
        // le reste au détail, sauf quand un conditionnement entier revient moins cher.
        $pack = (float) ($m['pack'] ?? 0);
        $cost = (int) ($m['cost'] ?? 0);
        $detailCost = (int) ($m['detail_cost'] ?? 0);
        $packs = null;
        $loose = null;
        if ($pack > 0 && $sheets === null) {
            $packs = (int) ceil(self::round($needed / $pack, 6));
            if ($cost > 0 && $detailCost > 0) {
                $full = (int) floor(self::round($needed / $pack, 6));
                $rest = self::round($needed - $full * $pack);
                if ($rest > 0 && $rest * $detailCost < $cost) {
                    $packs = $full;
                    $loose = $rest;
                }
            }
        }
        $amount = $cost > 0 ? (int) self::round(($packs ?? $needed) * $cost + ($loose ?? 0) * $detailCost, 0) : null;

        return [
            'key' => $m['key'],
            'name' => $m['name'],
            'category' => $m['category'],
            'mode' => $m['mode'],
            'base' => $base,
            'base_unit' => $baseUnit,
            'coats' => $coats,
            'detail' => $detail,
            'quantity' => $needed,
            'unit' => $m['unit'],
            'pack' => $pack > 0 ? $pack : null,
            'pack_label' => $m['pack_label'],
            'packs' => $packs,
            'loose' => $loose,
            'rows' => $rows,
            'sheets' => $sheets,
            'unit_cost' => $cost > 0 ? $cost : null,
            'detail_cost' => $detailCost > 0 ? $detailCost : null,
            'cost' => $amount,
            'option' => self::flag($choice['option'] ?? ''),
            'catalog_item_id' => $m['catalog_item_id'] ?? null,
            // Calculé d'après la tuile choisie (liteaux, tuiles de rive, crochets d'ardoise).
            'follows' => $follows,
            'manual' => $manual,
            'calculated' => $calculated,
            // Prix de vente HT par unité (vos matériaux), pour le devis sans prestation de la bibliothèque.
            'price' => ($price = (int) ($m['price'] ?? 0)) > 0 ? $price : null,
            'free' => false,
        ];
    }

    /**
     * Liteaux : une ligne par rang de tuiles et une à l'égout, à la largeur du pan à cette hauteur ;
     * ouvertures déduites au prorata.
     *
     * @param  list<array<string, mixed>>  $surfaces
     * @param  list<string>  $applies
     * @return array{0: float, 1: int}
     */
    private function battens(array $surfaces, array $applies, float $pureau): array
    {
        $length = 0.0;
        $lines = 0;
        foreach ($surfaces as $s) {
            if (! in_array($s['type'], $applies, true) || $s['gross'] <= 0 || $s['run'] <= 0 || $s['a'] <= 0) {
                continue;
            }
            $rows = (int) ceil(self::round($s['run'] / $pureau, 6));
            $perSurface = $s['a'];
            for ($k = 0; $k < $rows; $k++) {
                $y = min($s['run'], ($k + 0.5) * $pureau);
                $perSurface += $s['a'] - ($s['a'] - $s['top']) * $y / $s['run'];
            }
            $length += $perSurface * $s['count'] * $s['area'] / $s['gross'];
            $lines += ($rows + 1) * $s['count'];
        }

        return [$length, $lines];
    }

    /** m², ml, litres, kg, m³ : au centième supérieur ; pièces, sacs, rouleaux… : nombre entier. */
    private function roundUp(float $value, string $unit): float
    {
        return in_array($unit, MaterialLibrary::DECIMAL_UNITS, true) ? self::round(ceil(self::round($value * 100, 6)) / 100) : ceil(self::round($value, 6));
    }

    /**
     * Tuiles rang par rang sur chaque pan concerné ; ouvertures déduites au prorata.
     *
     * @param  list<array<string, mixed>>  $surfaces
     * @param  list<string>  $applies
     * @return array{0: float, 1: int}
     */
    private function tilesByRows(array $surfaces, array $applies, float $pureau, float $width): array
    {
        $tiles = 0.0;
        $rowsTotal = 0;
        foreach ($surfaces as $s) {
            if (! in_array($s['type'], $applies, true) || $s['gross'] <= 0 || $s['run'] <= 0 || $s['a'] <= 0) {
                continue;
            }
            $rows = (int) ceil(self::round($s['run'] / $pureau, 6));
            $perSurface = 0;
            for ($k = 0; $k < $rows; $k++) {
                $y = min($s['run'], ($k + 0.5) * $pureau);
                $length = $s['a'] - ($s['a'] - $s['top']) * $y / $s['run'];
                $perSurface += (int) ceil(self::round($length / $width, 6));
            }
            $tiles += $perSurface * $s['count'] * $s['area'] / $s['gross'];
            $rowsTotal += $rows * $s['count'];
        }

        return [$tiles, $rowsTotal];
    }

    /**
     * Plaques d'un pan, posées depuis son milieu : [[nombre, longueur], …]. Rectangle : toutes à la longueur du rampant.
     * Trapèze ou triangle (croupe, long pan d'un toit à 4 pans) : chaque plaque à la longueur du pan à son endroit le plus
     * haut, puis coupée en biais sur place. $first : 0 (un joint au milieu) ou 0,5 (une plaque à cheval sur le milieu).
     *
     * @param  array<string, mixed>  $s
     * @return list<array{0: int, 1: float}>
     */
    private function sheetLayout(array $s, float $width, float $first): array
    {
        $half = max($s['a'], $s['top']) / 2;
        // Cône d'une tour : chaque plaque, taillée en pointe, monte jusqu'au sommet.
        $flat = str_contains($s['label'], '(cône)') ? $half : min($s['a'], $s['top']) / 2;
        $list = $first > 0 ? [[1, $s['run']]] : [];
        $side = max(0, (int) ceil(self::round($half / $width - $first, 6)));
        for ($k = 0; $k < $side; $k++) {
            $inner = ($k + $first) * $width;
            $list[] = [2, $inner <= $flat ? $s['run'] : $s['run'] * ($half - $inner) / ($half - $flat)];
        }
        // Au centimètre supérieur ; moins de 10 cm : prise dans une chute.
        $list = array_map(fn ($x) => [$x[0], ceil(self::round($x[1] * 100, 6)) / 100], $list);

        return array_values(array_filter($list, fn ($x) => $x[1] >= 0.1));
    }

    /**
     * Plaques sur mesure : par pan, la pose qui demande le moins de métal (un joint au milieu, ou une plaque à cheval).
     *
     * @param  list<array<string, mixed>>  $surfaces
     * @param  list<string>  $applies
     * @return array{0: list<array{length: float, count: int}>, 1: float}
     */
    private function sheets(array $surfaces, array $applies, float $width): array
    {
        $byLength = [];
        $area = 0.0;
        $metres = fn (array $list) => self::round(array_sum(array_map(fn ($x) => $x[0] * $x[1], $list)), 6);
        foreach ($surfaces as $s) {
            if (! in_array($s['type'], $applies, true) || $s['gross'] <= 0 || $s['run'] <= 0) {
                continue;
            }
            $joint = $this->sheetLayout($s, $width, 0);
            $astride = $this->sheetLayout($s, $width, 0.5);
            foreach ($metres($astride) < $metres($joint) ? $astride : $joint as [$count, $length]) {
                $key = number_format($length, 2, '.', '');
                $byLength[$key] = ($byLength[$key] ?? 0) + $count * $s['count'];
                $area += $count * $s['count'] * $width * $length;
            }
        }
        $list = [];
        foreach ($byLength as $length => $count) {
            $list[] = ['length' => (float) $length, 'count' => $count];
        }
        usort($list, fn ($x, $y) => $y['length'] <=> $x['length']);

        return [$list, $area];
    }
}
