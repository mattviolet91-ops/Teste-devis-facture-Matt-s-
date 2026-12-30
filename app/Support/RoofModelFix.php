<?php

namespace App\Support;

use App\Models\CatalogItem;
use App\Models\Measurement;
use App\Models\User;
use App\Services\MeasurementCalculator as Calc;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Anciens métrés à corriger. Avant le 30 décembre 2026, trois modèles de toiture comptaient faux :
 * - appentis : débord compté aussi en haut, contre le mur (toit trop grand) ;
 * - toit en L : mur caché derrière l'aile compté dans les façades (façades trop grandes) ;
 * - mansarde : pignons oubliés, et « hauteur du faîtage » lue sans le brisis (pente du haut trop forte).
 *
 * Les lignes écrites par ces modèles sont reconnues à leur nom et à leurs cotes, avec la maison 3D du métré
 * (gardée depuis le 21 décembre) ou sans elle, puis remises comme les écrit le modèle corrigé
 * (public/js/measure-core.js, un test compare les deux). Une ligne ajoutée ou changée à la main n'est jamais
 * touchée, et rien n'est enregistré ici : la correction est proposée, l'utilisateur décide.
 */
final class RoofModelFix
{
    /** Premier jour des modèles corrigés (mis en ligne la veille au soir). */
    public const SINCE = '2026-12-30 00:00:00';

    /** Ce qui était faux, pour la page du métré. */
    public const REASONS = [
        'shed' => 'Appentis : le débord était compté aussi en haut, contre le mur. Le toit était trop grand.',
        'lshape' => 'Toit en L : le mur caché derrière l\'aile était compté. Les façades étaient trop grandes.',
        'mansard' => 'Mansarde : les deux pignons manquaient.',
        'slope' => 'Mansarde : la pente du haut était trop forte (la hauteur du faîtage comprend déjà la partie raide).',
    ];

    /** Saisies du métré que la correction peut changer. */
    private const LINES = ['surfaces', 'openings', 'lengths'];

    /** @var list<array<string, mixed>> */
    private array $surfaces;

    /** @var list<array<string, mixed>> */
    private array $openings;

    /** @var list<array<string, mixed>> */
    private array $lengths;

    /** @var array<string, mixed> */
    private array $house;

    /** @var list<string> */
    private array $reasons = [];

    private bool $ask = false;

    /**
     * @param  array<string, mixed>  $data  saisies du métré
     * @param  bool  $untouched  toutes ses lignes datent des anciens modèles
     * @param  float|null  $overhang  débord indiqué par l'utilisateur quand le métré ne le garde pas
     */
    private function __construct(array $data, private bool $untouched, private ?float $overhang)
    {
        $rows = fn (string $key) => array_map(fn ($row) => is_array($row) ? $row : [], array_values((array) ($data[$key] ?? [])));
        $this->surfaces = $rows('surfaces');
        $this->openings = $rows('openings');
        $this->lengths = $rows('lengths');
        $this->house = (array) ($data['house'] ?? []);
        // Le premier modèle appliqué enregistre sa maison 3D : sans maison, le modèle corrigé n'est jamais passé.
        $this->untouched = $untouched || empty($this->house['kind']);
        // Du bas vers le haut : une ligne insérée ne décale pas celles qui restent à voir.
        for ($i = count($this->surfaces) - 1; $i >= 0; $i--) {
            $this->shed($i);
            $this->lShape($i);
            $this->mansard($i);
        }
    }

    /**
     * Correction proposée pour ce métré, ou null s'il est juste (déjà corrigé, ou créé avec les modèles corrigés).
     * ask : le métré ne garde pas le débord de toit, il faut le demander. kept : l'utilisateur le laisse tel quel.
     *
     * @return array{reasons: array<string, string>, ask: bool, kept: bool, data: array<string, mixed>}|null
     */
    public static function for(Measurement $measurement, ?float $overhang = null): ?array
    {
        $data = (array) $measurement->data;
        $state = $data['roof_fix']['state'] ?? null;
        $since = Carbon::parse(self::SINCE);
        if ($state === 'done' || ($measurement->created_at >= $since && empty($data['copied_from']))) {
            return null;
        }
        $fix = self::find($data, $measurement->updated_at < $since, $overhang);

        return $fix === null ? null : $fix + ['kept' => $state === 'kept'];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{reasons: array<string, string>, ask: bool, data: array<string, mixed>}|null
     */
    public static function find(array $data, bool $untouched = true, ?float $overhang = null): ?array
    {
        $fix = new self($data, $untouched, $overhang);

        return $fix->reasons === [] && ! $fix->ask ? null : [
            'reasons' => array_intersect_key(self::REASONS, array_flip($fix->reasons)),
            'ask' => $fix->ask,
            'data' => ['surfaces' => $fix->surfaces, 'openings' => $fix->openings, 'lengths' => $fix->lengths] + $data,
        ];
    }

    /**
     * Métrés à corriger que cette personne peut voir, du plus récent au plus ancien (seuls ceux d'avant les modèles
     * corrigés et les copies sont relus).
     *
     * @return Collection<int, array{measurement: Measurement, ask: bool}>
     */
    public static function pending(?User $user): Collection
    {
        return Measurement::query()->visibleTo($user)
            ->where(fn ($query) => $query->where('created_at', '<', self::SINCE)->orWhereNotNull('data->copied_from'))
            ->latest('id')->get(['id', 'title', 'data', 'created_at', 'updated_at'])
            ->map(fn (Measurement $m) => ['measurement' => $m, 'fix' => self::for($m)])
            ->filter(fn (array $row) => $row['fix'] !== null && ! $row['fix']['kept'])
            ->mapWithKeys(fn (array $row) => [$row['measurement']->id => ['measurement' => $row['measurement'], 'ask' => $row['fix']['ask']]]);
    }

    /** Corrige le métré ; ses anciennes lignes sont gardées à côté, pour pouvoir y revenir. */
    public static function apply(Measurement $measurement, ?float $overhang = null): bool
    {
        $fix = self::for($measurement, $overhang);
        if ($fix === null || $fix['ask']) {
            return false;
        }
        $before = array_intersect_key($measurement->data, array_flip(self::LINES)) + ['updated_at' => (string) $measurement->updated_at];
        $measurement->data = ['roof_fix' => ['state' => 'done', 'at' => (string) now(), 'before' => $before, 'after' => self::lines($fix['data'])]] + $fix['data'];

        return $measurement->save();
    }

    /** « Laisser tel quel » : plus de repère. La date du métré ne change pas : elle dit de quand datent ses lignes. */
    public static function keep(Measurement $measurement): bool
    {
        if (self::for($measurement) === null) {
            return false;
        }
        $measurement->data = ['roof_fix' => ['state' => 'kept']] + $measurement->data;

        return Measurement::withoutTimestamps(fn () => $measurement->save());
    }

    /** Le métré a été corrigé, et ses lignes n'ont pas été modifiées depuis : on peut revenir aux anciennes. */
    public static function undoable(Measurement $measurement): bool
    {
        $fix = (array) ($measurement->data['roof_fix'] ?? []);

        return ($fix['state'] ?? null) === 'done' && isset($fix['before']) && ($fix['after'] ?? null) === self::lines($measurement->data);
    }

    /** Remet les anciennes lignes (et la date du métré) ; il n'a plus de repère, la correction reste possible. */
    public static function undo(Measurement $measurement): bool
    {
        if (! self::undoable($measurement)) {
            return false;
        }
        $before = $measurement->data['roof_fix']['before'];
        $measurement->data = ['roof_fix' => ['state' => 'kept']] + array_intersect_key($before, array_flip(self::LINES)) + $measurement->data;
        $measurement->updated_at = $before['updated_at'];

        return Measurement::withoutTimestamps(fn () => $measurement->save());
    }

    /**
     * Empreinte des lignes d'un métré (l'ordre des champs d'une ligne ne compte pas).
     *
     * @param  array<string, mixed>  $data
     */
    private static function lines(array $data): string
    {
        $rows = array_map(fn (string $key) => array_map(function ($row) {
            $row = (array) $row;
            ksort($row);

            return $row;
        }, array_values((array) ($data[$key] ?? []))), self::LINES);

        return md5((string) json_encode($rows));
    }

    /** Débord tapé par l'utilisateur, en mètres (« 0,30 », ou « 30 » pour 30 cm) ; null s'il n'est pas lisible. */
    public static function overhang(mixed $value): ?float
    {
        if (! is_string($value) || ! preg_match('/\d/', $value)) {
            return null;
        }
        $meters = Calc::number($value);
        $meters = Calc::round($meters > 3 ? $meters / 100 : $meters);

        return $meters <= 2 ? $meters : null;
    }

    /**
     * Ce que la correction change dans le résultat, en [nom, avant, après] : les totaux, puis le temps, les
     * prestations et les matériaux.
     *
     * @param  array<string, mixed>  $before  résultat du calcul (MeasurementCalculator::calculate)
     * @param  array<string, mixed>  $after
     * @param  Collection<int, CatalogItem>  $catalog  prestations par numéro
     * @return array{totals: list<array{string, string, string}>, items: list<array{string, string, string}>}
     */
    public static function changes(array $before, array $after, Collection $catalog): array
    {
        $row = fn (string $name, float $x, float $y, ?string $unit) => abs($x - $y) < 0.0001 ? null
            : [$name, Calc::format($x).' '.$unit, Calc::format($y).' '.$unit];
        $totals = [];
        foreach (MaterialLibrary::SURFACE_TOTALS as $type => $label) {
            $totals[] = $row($label, $before['by_surface'][$type], $after['by_surface'][$type], 'm²');
        }
        foreach (MaterialLibrary::LENGTH_TYPES as $type => $label) {
            $totals[] = $row($label, $before['by_length'][$type], $after['by_length'][$type], 'ml');
        }
        $items = [$row('Temps de travail', $before['time']['hours'], $after['time']['hours'], 'h')];
        foreach ($before['services'] as $i => $service) {
            $item = $catalog->get($service['catalog_item_id']);
            $items[] = $item ? $row($item->name, $service['quantity'], $after['services'][$i]['quantity'] ?? 0, $item->unit) : null;
        }
        $quantities = array_column($after['materials'], 'quantity', 'key');
        foreach ($before['materials'] as $material) {
            $items[] = $row($material['name'], $material['quantity'], $quantities[$material['key']] ?? 0, $material['unit']);
        }

        return ['totals' => array_values(array_filter($totals)), 'items' => array_values(array_filter($items))];
    }

    /** Appentis : le débord n'existe pas en haut, contre le mur. */
    private function shed(int $i): void
    {
        $pan = $this->surfaces[$i];
        $a = $this->value($pan, 'a');
        $h = $this->value($pan, 'h');
        $tan = $this->tan($pan);
        if (! $this->is($pan, 'roof', 1) || $a <= 0 || $h <= 0 || $tan === null) {
            return;
        }
        // Mesure automatique : le débord du haut n'y était pas compté (sa maison garde les cotes sans les débords).
        $auto = $this->houseOf('shed', true);
        if ($auto && abs($a - $auto['length'] - $auto['overhang']) <= $auto['overhang'] + 0.006 && abs($h - $auto['width'] - $auto['overhang']) <= $auto['overhang'] + 0.006) {
            return;
        }
        $rampant = $h * sqrt(1 + $tan * $tan);
        // Longueurs du même appentis : « Haut de pente », puis « Rives », puis « Descentes » si les murs étaient mesurés.
        $top = $this->length('/^Haut de pente \((solin|contre le mur)\)$/u', 1, $a);
        if ($this->label($pan) !== 'Pan de toiture' && $top === null) {
            return;
        }
        $verges = $this->length('/^Rives$/u', 2, $rampant, 0.011);
        $pipes = $verges !== null && $this->label($this->lengths[$verges + 1] ?? []) === 'Descentes';
        $front = $side = null;
        foreach ($this->walls($i) as $j) {
            $front ??= $this->label($this->surfaces[$j]) === 'Façade basse' ? $this->value($this->surfaces[$j], 'a') : null;
            $side ??= $this->label($this->surfaces[$j]) === 'Murs de côté' ? $this->value($this->surfaces[$j], 'h') : null;
        }

        $d = null;
        $house = $this->houseOf('shed');
        if ($house && $this->near($a, $house['length'] + 2 * $house['overhang'])) {
            // Dimensions tapées dans la 3D sur une mesure automatique (descentes, mais pas de murs du modèle) : déjà juste.
            $measured = ($house['source'] ?? '') !== 'modele' && $pipes && $front === null && $side === null;
            $d = $this->near($h, $house['width'] + 2 * $house['overhang']) ? $house['overhang'] : null;
            // Déjà le nouveau modèle, ou profondeur changée à la main.
            if ($measured || $this->near($h, $house['width'] + $house['overhang']) || ($d === null && $front === null && $side === null)) {
                return;
            }
        }
        if ($d === null && $front !== null && $side !== null) {
            $d = ($a - $front) / 2;
            if (! $this->near($h, $side + 2 * $d, 0.011)) {
                return;
            }
        } elseif ($d === null && ($front !== null || $side !== null)) {
            $d = $this->untouched ? ($front !== null ? ($a - $front) / 2 : ($h - $side) / 2) : 0.0;
        } elseif ($d === null) {
            // Ni maison 3D ni murs : le débord n'est écrit nulle part. (Avec des descentes, c'est une mesure automatique : juste.)
            if ($top === null || $pipes || ! $this->untouched) {
                return;
            }
            if ($this->overhang === null) {
                $this->ask = true;

                return;
            }
            $d = $this->overhang;
        }
        if ($d < 0.005 || $d > 2 || $h - $d < 0.1) {
            return;
        }
        $this->surfaces[$i]['h'] = self::input($h - $d);
        if ($verges !== null) {
            $this->lengths[$verges]['length'] = self::input(($h - $d) * sqrt(1 + $tan * $tan));
        }
        $this->reasons[] = 'shed';
    }

    /** Toit en L : du côté de l'aile, la façade du corps principal s'arrête contre elle. */
    private function lShape(int $i): void
    {
        $front = $this->surfaces[$i];
        $long = $this->value($front, 'a');
        if ($this->label($front) !== 'Façades du corps principal' || ! $this->is($front, 'wall', 2) || $long <= 0) {
            return;
        }
        $house = $this->houseOf('lshape');
        $wing = $house && $this->near($long, $house['length']) ? $house['wingWidth'] : null;
        if ($wing === null) {
            foreach ($this->walls($i) as $j) {
                $wing ??= $this->label($this->surfaces[$j]) === 'Pignon de l\'aile' ? $this->value($this->surfaces[$j], 'a') : null;
            }
            // Les deux pans juste avant donnent aussi le débord et la largeur de l'aile : ils doivent tomber d'accord.
            [$main, $side] = [$this->surfaces[$i - 2] ?? [], $this->surfaces[$i - 1] ?? []];
            if ($this->label($main) === 'Pans du corps principal' && $this->label($side) === 'Pans de l\'aile') {
                $wide = 2 * $this->value($side, 'h') - ($this->value($main, 'a') - $long);
                if ($wing !== null && ! $this->near($wing, $wide, 0.03)) {
                    return;
                }
                $wing ??= $wide;
            }
        }
        if ($wing === null || $wing <= 0) {
            return;
        }
        $this->surfaces[$i] = array_replace($front, ['label' => 'Façade du corps principal', 'count' => '1']);
        if ($long - $wing > 0.005) {
            $this->insert($i, [array_replace($front, ['label' => 'Façade du corps principal, côté aile', 'a' => self::input($long - $wing), 'count' => '1'])]);
        }
        $this->reasons[] = 'lshape';
    }

    /** Mansarde : ses deux pignons, et la pente du haut quand la hauteur du faîtage avait été tapée. */
    private function mansard(int $i): void
    {
        $steep = $this->surfaces[$i];
        $upper = $this->surfaces[$i + 1] ?? [];
        $tan = $this->tan($upper);
        $steepTan = $this->tan($steep);
        if ($this->label($steep) !== 'Brisis (partie raide)' || $this->label($upper) !== 'Terrassons (partie haute)'
            || ! $this->is($steep, 'roof', 2) || ! $this->is($upper, 'roof', 2) || ! $tan || ! $steepTan) {
            return;
        }
        $a = $this->value($steep, 'a');
        $lower = $this->value($steep, 'h');
        $high = $this->value($upper, 'h');
        // Le modèle corrigé écrit le brisis au millimètre : ce métré vient déjà de lui.
        if ($a <= 0 || $lower <= 0 || $high <= 0 || ! $this->near($lower, Calc::round($lower), 0.0001)) {
            return;
        }
        $front = null;
        foreach ($this->walls($i + 1) as $j) {
            $front ??= $this->label($this->surfaces[$j]) === 'Façades' && $this->is($this->surfaces[$j], 'wall', 2) ? $j : null;
        }
        $cos = 1 / sqrt(1 + $tan * $tan);
        $sin = $steepTan / sqrt(1 + $steepTan * $steepTan);
        // Ses rives : le brisis puis le haut du toit (d'autres toits du métré ont aussi des « Rives »).
        $rampant = $lower * $steepTan / $sin + $high / $cos;
        $verges = $this->length('/^Rives$/u', 4, $rampant, 0.01 + 0.005 * ($steepTan / $sin + 1 / $cos));

        // Dimensions tapées : celles de la maison 3D, sinon retrouvées d'après les lignes.
        $house = $this->houseOf('mansard');
        $typed = null;
        if ($house && $this->near($a, $house['length'] + 2 * $house['overhang']) && $this->near($lower, $house['brisisHeight'] / $steepTan)
            && $this->near($high, $house['width'] / 2 + $house['overhang'] - $house['brisisHeight'] / $steepTan)) {
            [$d, $wide, $steepHeight] = [$house['overhang'], $house['width'], $house['brisisHeight']];
            $typed = ($house['slopeUnit'] ?? 'deg') === 'rise' ? $house['slope'] : null;
        } elseif ($front !== null || ($this->untouched && $this->computed($upper))) {
            // Sans murs, seule la pente du haut peut être fausse, et le débord n'est écrit nulle part.
            if ($front === null && $this->overhang === null) {
                $this->ask = true;

                return;
            }
            $d = $front !== null ? ($a - $this->value($this->surfaces[$front], 'a')) / 2 : $this->overhang;
            $wide = 2 * ($lower + $high - $d);
            // (Avec des pignons, le modèle corrigé est déjà passé, ou ils ont été ajoutés à la main.)
            if ($d < -0.005 || $d > 2 || $wide <= 0 || $this->hasGables($i + 1, $wide)) {
                return;
            }
            $steepHeight = $lower * $steepTan;
            $margin = 0.005 * $steepTan;
            if ($verges !== null) {
                $steepHeight = ($this->value($this->lengths[$verges], 'length') - $high / $cos) * $sin;
                $margin = (0.005 + 0.005 / $cos) * $sin;
            }
            $steepHeight = self::roundest($steepHeight, $margin);
            $typed = $this->computed($upper) ? $this->ridge($tan, $wide) : null;
            $wide = $typed !== null ? 2 * $typed / $tan : $wide;
            $wide = self::roundest($wide, $typed !== null ? 0.002 : 0.01);
        } else {
            return;
        }
        $run = $steepHeight / $steepTan;
        $terrace = $wide / 2 + $d - $run;
        if ($wide <= 0 || $terrace <= 0) {
            return;
        }

        $reasons = [];
        // « Hauteur du faîtage » : elle comprend le brisis ; le reste est la montée du haut du toit.
        if ($typed !== null && $typed - $steepHeight > 0.005 && $this->near($tan, $typed / ($wide / 2), 0.001)) {
            $tan = ($typed - $steepHeight) / $terrace;
            if ($verges !== null) {
                $this->lengths[$verges]['length'] = self::input($steepHeight / $sin + $terrace * sqrt(1 + $tan * $tan));
            }
            $this->surfaces[$i + 1]['slope'] = self::input(atan($tan) * 180 / M_PI);
            $reasons[] = 'slope';
        }
        if ($front !== null && ! $this->hasGables($i + 1, $wide)) {
            $wall = $this->value($this->surfaces[$front], 'h');
            if ($wall > 0) {
                $this->insert($front, $this->gables($wide, $d, $wall, $steepHeight, $steepTan, $terrace, $tan));
                $reasons[] = 'mansard';
            }
        }
        if ($reasons) {
            $this->surfaces[$i]['h'] = self::input($run, 3);
            array_push($this->reasons, ...$reasons);
        }
    }

    /**
     * Pente calculée par le modèle d'après une hauteur de faîtage : écrite au centième de degré (une pente tapée, ou
     * mesurée au téléphone, a un chiffre au plus après la virgule).
     *
     * @param  array<string, mixed>  $row
     */
    private function computed(array $row): bool
    {
        $degrees = $this->value($row, 'slope');

        return ($row['slope_unit'] ?? 'deg') === 'deg' && ! $this->near($degrees, Calc::round($degrees, 1), 0.0001);
    }

    /**
     * Hauteur de faîtage tapée dans l'ancien modèle de mansarde, retrouvée d'après la pente qu'il en a tirée. La largeur,
     * lue sur des lignes arrondies, est juste à 1 cm près : on garde celle qui donne la hauteur la plus ronde.
     */
    private function ridge(float $tan, float $wide): ?float
    {
        $margin = $wide / 2 * (1 + $tan * $tan) * 0.005 / 180 * M_PI + 0.0002;
        foreach ([0.1, 0.05, 0.01] as $step) {
            foreach ([0, -0.01, 0.01] as $more) {
                $ridge = $tan * ($wide + $more) / 2;
                $round = round($ridge / $step) * $step;
                if (abs($ridge - $round) <= $margin) {
                    return round($round, 2);
                }
            }
        }

        return null;
    }

    /**
     * Pignons d'une mansarde : droits jusqu'au brisis, puis entre les deux brisis, puis la pointe.
     *
     * @return list<array<string, string>>
     */
    private function gables(float $wide, float $d, float $wall, float $steepHeight, float $steepTan, float $terrace, float $tan): array
    {
        $row = fn (string $shape, string $label, float $a, ?float $b, float $h, ?float $h2) => [
            'type' => 'gable', 'shape' => $shape, 'label' => $label, 'a' => self::input($a), 'b' => $b === null ? '' : self::input($b),
            'h' => self::input($h), 'h2' => $h2 === null ? '' : self::input($h2), 'slope' => '', 'slope_unit' => 'deg', 'count' => '2',
        ];
        $rising = $d * $steepTan;
        if ($rising < $steepHeight) {
            return [
                $row('rect', 'Pignons, partie droite', $wide, null, $wall + $rising, null),
                $row('trapeze', 'Pignons, entre les brisis', $wide, 2 * $terrace, $steepHeight - $rising, null),
                $row('triangle', 'Pignons, pointe', 2 * $terrace, null, $terrace * $tan, null),
            ];
        }

        return [$row('gable', 'Pignons', $wide, null, $wall + $steepHeight + ($d - $steepHeight / $steepTan) * $tan, $wall + $steepHeight + $terrace * $tan)];
    }

    /** Pignons déjà ajoutés à la main à cette mansarde : dans ses murs, ou de sa largeur plus loin (sauf ceux d'un autre modèle). */
    private function hasGables(int $i, float $wide): bool
    {
        $walls = $this->walls($i);
        foreach ($this->surfaces as $j => $row) {
            $label = $this->label($row);
            if ((($row['type'] ?? '') === 'gable' || preg_match('/pignon/iu', $label))
                && (in_array($j, $walls, true) || ($this->near($this->value($row, 'a'), $wide, 0.05) && ! preg_match('/^Pignon(s|s du corps principal| de l\'aile)?$/u', $label)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Murs du même modèle : les lignes qui suivent, jusqu'au prochain pan de toiture.
     *
     * @return list<int>
     */
    private function walls(int $i): array
    {
        $found = [];
        for ($j = $i + 1; $j < count($this->surfaces) && ($this->surfaces[$j]['type'] ?? '') !== 'roof'; $j++) {
            $found[] = $j;
        }

        return $found;
    }

    /**
     * Lignes ajoutées après la ligne $i ; les portes et fenêtres restent sur leur mur (numéros décalés).
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function insert(int $i, array $rows): void
    {
        array_splice($this->surfaces, $i + 1, 0, $rows);
        foreach ($this->openings as $k => $opening) {
            if ((int) ($opening['surface'] ?? 0) > $i + 1) {
                $this->openings[$k]['surface'] = (string) ((int) $opening['surface'] + count($rows));
            }
        }
    }

    /**
     * Maison 3D du métré : celle du modèle de toiture ou tapée, sinon ($auto) celle de la mesure automatique.
     *
     * @return array<string, mixed>|null
     */
    private function houseOf(string $kind, bool $auto = false): ?array
    {
        if (($this->house['kind'] ?? null) !== $kind || (($this->house['source'] ?? null) === 'auto') !== $auto) {
            return null;
        }

        return array_map(fn ($v) => is_numeric($v) ? (float) $v : $v, $this->house) + array_fill_keys(['length', 'width', 'overhang', 'slope', 'wingWidth', 'brisisHeight'], 0.0);
    }

    /** Longueur de ce nom et de ce nombre, la plus proche de la valeur attendue (la dernière à égalité : on remonte la liste). */
    private function length(string $label, int $count, float $value, float $gap = 0.006): ?int
    {
        $found = null;
        foreach ($this->lengths as $k => $row) {
            $off = abs($this->value($row, 'length') - $value);
            if ($off <= $gap && $this->count($row) === $count && preg_match($label, $this->label($row))) {
                [$found, $gap] = [$k, $off];
            }
        }

        return $found;
    }

    /** @param  array<string, mixed>  $row */
    private function is(array $row, string $type, int $count): bool
    {
        return ($row['type'] ?? '') === $type && in_array($row['shape'] ?? 'rect', ['rect', ''], true) && $this->count($row) === $count;
    }

    /** @param  array<string, mixed>  $row */
    private function count(array $row): int
    {
        return max(1, (int) Calc::number($row['count'] ?? 1));
    }

    /** @param  array<string, mixed>  $row */
    private function label(array $row): string
    {
        return trim((string) ($row['label'] ?? ''));
    }

    /** @param  array<string, mixed>  $row */
    private function value(array $row, string $key): float
    {
        return Calc::number($row[$key] ?? '');
    }

    /**
     * Pente d'un pan, telle que l'écrit le modèle (degrés ou %) ; null pour une autre saisie.
     *
     * @param  array<string, mixed>  $row
     */
    private function tan(array $row): ?float
    {
        $slope = $this->value($row, 'slope');

        return match ($slope > 0 ? ($row['slope_unit'] ?? 'deg') : '') {
            'deg' => $slope < 85 ? tan($slope / 180 * M_PI) : null,
            'pct' => $slope / 100,
            default => null,
        };
    }

    private function near(float $x, float $y, float $gap = 0.006): bool
    {
        return abs($x - $y) <= $gap;
    }

    /** Cote ronde la plus proche (0,5 puis 0,1 puis 0,05 puis 0,01), à $margin près : celle qui avait été tapée. */
    private static function roundest(float $value, float $margin): float
    {
        foreach ([0.5, 0.1, 0.05] as $step) {
            $round = round($value / $step) * $step;
            if (abs($round - $value) <= $margin + 1e-6) {
                return round($round, 2);
            }
        }

        return round($value, 2);
    }

    /** Valeur d'un champ, écrite comme dans le téléphone : « 3,65 ». */
    private static function input(float $value, int $decimals = 2): string
    {
        return str_replace("\u{202F}", '', Calc::format(Calc::round($value, $decimals), $decimals));
    }
}
