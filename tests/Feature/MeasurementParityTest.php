<?php

namespace Tests\Feature;

use App\Services\MeasurementCalculator;
use App\Services\Settings;
use App\Support\MaterialLibrary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Le calcul du téléphone (public/js/measure-core.js) donne exactement le même résultat
 * que le serveur, et les modèles de toiture créent les bonnes surfaces et longueurs.
 */
class MeasurementParityTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{results: list<array<string, mixed>>, templates: list<array<string, mixed>>} */
    private function node(array $cases, array $templates = [], array $spoken = [], array $polygons = []): array
    {
        $node = (new ExecutableFinder)->find('node');
        if (! $node) {
            $this->markTestSkipped('Node.js absent : le calcul du téléphone ne peut pas être comparé ici.');
        }
        $config = app(MaterialLibrary::class)->calcConfig();
        $process = new Process([$node, base_path('tests/js/measure-cli.js')]);
        $process->setInput(json_encode(['cases' => $cases, 'config' => $config, 'templates' => $templates, 'spoken' => $spoken, 'polygons' => $polygons]));
        $process->mustRun();

        return json_decode($process->getOutput(), true);
    }

    /** Valeurs comparées (les textes d'explication peuvent différer, pas les nombres). */
    private function numbers(array $r): array
    {
        return [
            'surfaces' => array_map(fn ($s) => [$s['type'], $s['gross'], $s['openings'], $s['area'], $s['factor'], $s['rampant'], $s['slope_deg'], $s['slope_pct']], $r['surfaces']),
            'lengths' => array_map(fn ($l) => [$l['type'], $l['total']], $r['lengths']),
            'by_surface' => $r['by_surface'],
            'by_length' => $r['by_length'],
            'counts' => $r['counts'],
            'scaffold' => $r['scaffold'],
            'removal' => $r['removal'] ? [$r['removal']['kind'], $r['removal']['weight'], $r['removal']['volume'], $r['removal']['big_bags'], $r['removal']['skips']] : null,
            'materials' => array_map(fn ($m) => [$m['key'], $m['name'], $m['unit'], $m['base'], $m['quantity'], $m['packs'], $m['loose'], $m['coats'], $m['rows'], $m['sheets'], $m['cost'], $m['unit_cost'], $m['detail_cost'], $m['option'], $m['follows'], $m['manual'], $m['calculated'], $m['price'], $m['free'], $m['detail']], $r['materials']),
            'services' => array_map(fn ($s) => [$s['catalog_item_id'], $s['basis'], $s['quantity'], $s['hours'], $s['option']], $r['services']),
            'time' => $r['time'],
            'cost' => $r['cost'],
            'problems' => count($r['problems']),
            'notes' => $r['notes'],
            'warnings' => $r['warnings'],
            'downpipe' => $r['downpipe'],
        ];
    }

    /** Toutes les valeurs numériques en flottants (JSON écrit 10.0 comme 10). */
    private function normalize(mixed $value): mixed
    {
        return is_array($value) ? array_map(fn ($v) => $this->normalize($v), $value) : (is_int($value) ? (float) $value : $value);
    }

    public function test_phone_and_server_compute_the_same_results(): void
    {
        app(Settings::class)->set(['metre.materials' => [
            'tuile_meca_gm' => ['cost' => 95, 'min_slope' => 40], 'gouttiere' => ['cost' => 2450], 'peinture_facade' => ['cost' => 8990], 'bac_acier' => ['cost' => 1490],
            'ardoise' => ['min_slope' => 60], 'tuiles_douille' => ['enabled' => false],
            'tuile_plate' => ['pack' => 600, 'pack_label' => 'palette de 600', 'cost' => 30000, 'detail_cost' => 60],
        ], 'metre.removal' => ['ardoise' => 32], 'metre.difficulty' => ['steep' => 12.5, 'access' => 0],
            // Vos matériaux : tuile et ardoise à vous (rang par rang), au ml, quantité fixe, rendement, supprimé.
            MaterialLibrary::CUSTOM_SETTING => [
                'perso_1' => ['name' => 'Tuile romane perso', 'rule' => 'rows', 'pureau' => 0.38, 'width' => 0.21, 'pack' => 280, 'cost' => 26000, 'detail_cost' => 110, 'min_slope' => 30, 'category' => 'couverture'],
                'perso_2' => ['name' => 'Mortier', 'rule' => 'per', 'base' => 'length:ridge', 'per' => 0.5, 'unit' => 'sac', 'pack' => 10, 'pack_label' => 'palette de 10 sacs', 'cost' => 6000],
                'perso_3' => ['name' => 'Petites fournitures', 'rule' => 'fixed', 'per' => 2, 'unit' => 'lot', 'price' => 4500],
                'perso_4' => ['name' => 'Résine perso', 'rule' => 'coverage', 'base' => 'surface:roof', 'coverage' => 3, 'coats' => 2],
                'perso_5' => ['name' => 'Ardoise perso', 'rule' => 'rows', 'pureau' => 0.13, 'width' => 0.25, 'slate' => true],
                'perso_6' => ['name' => 'Supprimé', 'rule' => 'per', 'base' => 'count:downpipes', 'per' => 3, 'deleted' => true, 'enabled' => false],
                'perso_7' => ['name' => 'Tuile sans dimensions', 'rule' => 'rows', 'per' => 12],
                // Enregistrés sans leur quantité (avant le contrôle des réglages) : 0 et une remarque.
                'perso_8' => ['name' => 'Clous sans quantité', 'rule' => 'per', 'base' => 'surface:roof', 'unit' => 'u'],
                'perso_9' => ['name' => 'Bâche sans quantité', 'rule' => 'fixed', 'unit' => 'u'],
                'perso_10' => ['name' => 'Tuile incomplète', 'rule' => 'rows'],
            ],
        ]);
        $customMaterials = array_map(fn ($key) => ['key' => $key, 'coats' => ''], ['perso_1', 'perso_2', 'perso_3', 'perso_4', 'perso_5', 'perso_6', 'perso_7', 'perso_8', 'perso_9', 'perso_10']);
        $allMaterials = array_map(fn ($key) => ['key' => $key, 'coats' => ''], array_keys(MaterialLibrary::DEFAULTS));
        $cases = [
            [
                'margin' => '10',
                'surfaces' => [
                    ['type' => 'roof', 'shape' => 'rect', 'a' => '12,35', 'h' => '4,87', 'slope' => '37', 'slope_unit' => 'deg', 'count' => '2'],
                    ['type' => 'roof', 'shape' => 'trapeze', 'a' => '13', 'b' => '4,4', 'h' => '4,3', 'slope' => '45', 'slope_unit' => 'pct', 'count' => '2'],
                    ['type' => 'roof', 'shape' => 'triangle', 'a' => '8,6', 'h' => '4,3', 'slope' => '2,15', 'slope_unit' => 'rise', 'count' => '2'],
                    ['type' => 'gable', 'shape' => 'gable', 'a' => '7,9', 'h' => '2,6', 'h2' => '6,05', 'count' => '2'],
                    ['type' => 'wall', 'shape' => 'rect', 'a' => '1 250,5', 'h' => '0,333', 'count' => '3'],
                    ['type' => 'wood', 'shape' => 'rect', 'a' => '24,7', 'h' => '0,25'],
                    ['type' => 'other', 'shape' => 'trapeze', 'a' => 'abc', 'b' => '', 'h' => '3'],
                    ['type' => 'roof', 'shape' => 'rect', 'a' => '5', 'h' => '5', 'slope' => '89'],
                ],
                'openings' => [
                    ['kind' => 'roof_window', 'label' => 'Velux', 'w' => '0,78', 'h' => '1,18', 'count' => '3', 'surface' => '1'],
                    ['label' => 'Fenêtres', 'w' => '1,2', 'h' => '1,35', 'count' => '2', 'surface' => '4'],
                    ['label' => 'Perdue', 'w' => '1', 'h' => '1', 'surface' => '42'],
                    ['kind' => 'chimney', 'label' => 'Cheminée', 'w' => '0,6', 'h' => '0,45', 'count' => '2', 'surface' => '2'],
                    ['kind' => 'vent', 'label' => 'VMC', 'count' => '3'],
                    ['kind' => 'inconnu', 'label' => 'Autre', 'w' => '0,5', 'h' => '0,5', 'surface' => '1'],
                ],
                'lengths' => [
                    ['type' => 'ridge', 'length' => '12,35'], ['type' => 'eaves', 'length' => '13,1', 'count' => '2'],
                    ['type' => 'verge', 'length' => '6,07', 'count' => '4'], ['type' => 'hip', 'length' => '6,2', 'count' => '4'],
                    ['type' => 'valley', 'length' => '3,3'], ['type' => 'downpipe', 'length' => '5,5', 'count' => '3'], ['type' => 'nope', 'length' => '1'],
                    ['type' => 'flashing', 'length' => '4,1'],
                ],
                'materials' => array_map(fn ($m) => $m + ['fixing' => 'half'], $allMaterials),
                'difficulty' => ['steep' => '1', 'high' => '1', 'access' => '1'],
                'services' => [
                    ['catalog_item_id' => '3', 'basis' => 'surface:roof', 'qty' => ''],
                    ['catalog_item_id' => '4', 'basis' => 'surface:all', 'qty' => ''],
                    ['catalog_item_id' => '5', 'basis' => 'length:eaves', 'qty' => ''],
                    ['catalog_item_id' => '6', 'basis' => 'length:all', 'qty' => ''],
                    ['catalog_item_id' => '', 'basis' => 'fixed', 'qty' => '2,5'],
                    ['catalog_item_id' => '7', 'basis' => 'inconnu', 'qty' => '1'],
                ],
            ],
            ['margin' => '0', 'surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '10', 'h' => '5']], 'materials' => [['key' => 'peinture_toiture', 'coats' => '3'], ['key' => 'lasure', 'coats' => '0']]],
            [
                'margin' => '5',
                'surfaces' => [
                    ['type' => 'roof', 'shape' => 'rect', 'a' => '4,2×2+1,5', 'h' => '(12-0,5)/2', 'slope' => '35', 'count' => '2'],
                    ['type' => 'roof', 'shape' => 'trapeze', 'a' => '13', 'b' => '4', 'h' => '4,5', 'slope' => '30', 'count' => '2'],
                    ['type' => 'roof', 'shape' => 'triangle', 'a' => '9', 'h' => '4,5', 'slope' => '30', 'count' => '2'],
                    ['type' => 'wall', 'shape' => 'rect', 'a' => '3 x 4', 'h' => '2,5:2', 'count' => '1'],
                    ['type' => 'roof', 'shape' => 'rect', 'a' => '1/0', 'h' => '(2', 'count' => '1'],
                ],
                'openings' => [['w' => '0,78', 'h' => '0,98', 'count' => '2', 'surface' => '1']],
                'lengths' => [['type' => 'eaves', 'length' => '9,9', 'count' => '2'], ['type' => 'downpipe', 'length' => '5', 'count' => '3']],
                'counts' => ['downpipes' => '', 'ends' => '', 'corners' => '2'],
                'scaffolds' => [['length' => '12,5', 'height' => '6', 'count' => '2'], ['length' => '8', 'height' => '4,5']],
                'removal' => ['kind' => 'tuile_meca', 'kg' => ''],
                'materials' => array_map(fn ($m) => $m + ['option' => in_array($m['key'], ['ardoise', 'lasure'], true) ? '1' : ''], $allMaterials),
                'services' => [
                    ['catalog_item_id' => '3', 'basis' => 'surface:roof', 'hours' => '0,25'],
                    ['catalog_item_id' => '4', 'basis' => 'scaffold:area', 'hours' => '0,1'],
                    ['catalog_item_id' => '5', 'basis' => 'scaffold:length', 'hours' => '', 'option' => '1'],
                    ['catalog_item_id' => '6', 'basis' => 'fixed', 'qty' => '3×2', 'hours' => '1,5'],
                ],
                'team' => '3', 'day_hours' => '7,5',
                'difficulty' => ['high' => 'on'],
            ],
            // Couverture refaite : oublis (faîtage, arêtiers, noues, rives, solin, raccords…), gouttière sans tuyau de descente,
            // pente minimale, fibrociment ; tuiles fixées 1 sur 3.
            [
                'margin' => '10',
                'surfaces' => [
                    ['type' => 'roof', 'shape' => 'trapeze', 'label' => 'Long pans', 'a' => '13', 'b' => '4', 'h' => '4,5', 'slope' => '35', 'slope_unit' => 'pct', 'count' => '2'],
                    ['type' => 'roof', 'shape' => 'triangle', 'a' => '9', 'h' => '4,5', 'slope' => '50', 'slope_unit' => 'pct', 'count' => '2'],
                ],
                'openings' => [['kind' => 'roof_window', 'w' => '0,78', 'h' => '0,98', 'surface' => '1'], ['kind' => 'chimney', 'w' => '0,5', 'h' => '0,5', 'surface' => '1'], ['kind' => 'vent', 'count' => '2']],
                'lengths' => [
                    ['type' => 'ridge', 'length' => '4'], ['type' => 'hip', 'length' => '6,87', 'count' => '4'], ['type' => 'valley', 'length' => '2'],
                    ['type' => 'verge', 'length' => '3'], ['type' => 'eaves', 'length' => '13', 'count' => '2'], ['type' => 'downpipe', 'length' => '3', 'count' => '2'],
                ],
                'removal' => ['kind' => 'fibrociment', 'kg' => ''],
                'materials' => [['key' => 'tuile_meca_gm'], ['key' => 'gouttiere'], ['key' => 'fixations_tuiles', 'fixing' => 'third'], ['key' => 'tuiles_rive'], ['key' => 'ardoise', 'option' => '1']],
                'services' => [['catalog_item_id' => '9', 'basis' => 'length:verge', 'hours' => '0,2']],
            ],
            // Toit à croupes saisi à la main, croupe d'un seul côté, pyramide ; nombres saisis.
            ['surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '10', 'h' => '4', 'slope' => '30']], 'lengths' => [['type' => 'ridge', 'length' => '6'], ['type' => 'hip', 'length' => '5', 'count' => '2']], 'materials' => [['key' => 'tuile_plate'], ['key' => 'abouts_faitage'], ['key' => 'rencontres'], ['key' => 'abouts_aretier'], ['key' => 'fixations_tuiles', 'fixing' => 'all'], ['key' => 'tuiles_rive']]],
            ['surfaces' => [['type' => 'roof', 'shape' => 'triangle', 'a' => '8', 'h' => '4', 'slope' => '40', 'count' => '4']], 'lengths' => [['type' => 'hip', 'length' => '6', 'count' => '4'], ['type' => 'eaves', 'length' => '8', 'count' => '4']], 'materials' => [['key' => 'ardoise'], ['key' => 'rencontres'], ['key' => 'abouts_faitage'], ['key' => 'fixations_tuiles'], ['key' => 'gouttiere'], ['key' => 'descente'], ['key' => 'fonds']], 'counts' => ['ends' => '0', 'downpipes' => '2', 'hip_meets' => '1', 'ridge_ends' => '']],
            ['lengths' => [['type' => 'eaves', 'length' => '12']], 'materials' => [['key' => 'gouttiere'], ['key' => 'crochets']]],
            // Quantités saisies à la place du calcul, matériaux ajoutés au métré, palettes avec détail.
            [
                'margin' => '10',
                'surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '12,6', 'h' => '5,25', 'slope' => '35', 'count' => '2']],
                'lengths' => [['type' => 'ridge', 'length' => '12,6'], ['type' => 'eaves', 'length' => '12,6', 'count' => '2'], ['type' => 'verge', 'length' => '6,41', 'count' => '4']],
                'materials' => [
                    ['key' => 'tuile_plate'], ['key' => 'liteaux', 'qty' => '400,5'], ['key' => 'tuiles_rive', 'qty' => '60'],
                    ['key' => 'bac_acier', 'qty' => '160', 'option' => '1'], ['key' => 'gouttiere', 'qty' => '0'], ['key' => 'demoussant', 'qty' => 'abc'],
                    ['key' => 'descente', 'qty' => '6'], ['key' => 'ecran', 'qty' => ' '],
                ],
                'extras' => [
                    ['name' => 'Bâche', 'qty' => '2', 'unit' => 'u', 'cost' => '35', 'price' => '60'],
                    ['name' => '', 'qty' => '5'],
                    ['name' => 'Silicone', 'qty' => '', 'unit' => 'zz'],
                    ['name' => 'Sable', 'qty' => '0,75', 'unit' => 'm³', 'price' => '45,5', 'option' => '1'],
                    ['name' => 'Joint', 'qty' => '3×4', 'unit' => 'ml', 'cost' => '1,99'],
                ],
            ],
            // Votre tuile (rang par rang, à la palette) : liteaux, rives, fixations et pente minimale suivent.
            [
                'margin' => '5',
                'surfaces' => [['type' => 'roof', 'shape' => 'trapeze', 'label' => 'Long pan', 'a' => '13', 'b' => '4', 'h' => '4,5', 'slope' => '25', 'slope_unit' => 'pct', 'count' => '2']],
                'lengths' => [['type' => 'ridge', 'length' => '9'], ['type' => 'hip', 'length' => '6', 'count' => '4'], ['type' => 'verge', 'length' => '4'], ['type' => 'eaves', 'length' => '13', 'count' => '2']],
                'materials' => [['key' => 'perso_1'], ['key' => 'liteaux'], ['key' => 'tuiles_rive'], ['key' => 'fixations_tuiles', 'fixing' => 'half'], ['key' => 'perso_2'], ['key' => 'perso_3'], ['key' => 'perso_4', 'coats' => '3'], ['key' => 'perso_6']],
                'counts' => ['downpipes' => '2'],
            ],
            ['surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '8', 'h' => '5', 'slope' => '45']], 'materials' => [['key' => 'perso_5'], ['key' => 'crochets_ardoise'], ['key' => 'fixations_tuiles'], ['key' => 'perso_7']]],
            ['surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '8', 'h' => '5', 'slope' => '45']], 'materials' => [['key' => 'perso_7'], ['key' => 'liteaux']], 'removal' => ['kind' => 'tuile_plate']],
            ['surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '6', 'h' => '3', 'slope' => '25']], 'lengths' => [['type' => 'eaves', 'length' => '6']], 'counts' => ['downpipes' => '1'], 'materials' => [['key' => 'gouttiere'], ['key' => 'bac_acier']], 'services' => [['catalog_item_id' => '2', 'basis' => 'length:all']]],
            ['surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '10', 'h' => '5']], 'removal' => ['kind' => 'autre', 'kg' => '55'], 'counts' => ['downpipes' => '4', 'ends' => '0'], 'materials' => [['key' => 'naissances'], ['key' => 'fonds'], ['key' => 'angles']]],
            ['margin' => '7,5', 'surfaces' => [], 'lengths' => [['type' => 'eaves', 'length' => '33,33', 'count' => '3']], 'materials' => [['key' => 'gouttiere'], ['key' => 'crochets'], ['key' => 'peinture_zinguerie']]],
            [],
            // Cote oubliée : la surface compte 0 m², et c'est dit.
            ['surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '10', 'h' => ''], ['type' => 'roof', 'shape' => 'trapeze', 'b' => '4'], ['type' => 'gable', 'shape' => 'gable', 'h' => '3'], ['type' => 'roof', 'shape' => 'triangle', 'b' => '9']], 'materials' => [['key' => 'ecran']]],
            // Fenêtres de toit et cheminée tapées en centimètres : lues en cm ; en millimètres : le pan est couvert, c'est dit.
            ['surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '11,2', 'h' => '4,5', 'slope' => '35', 'count' => '2']], 'materials' => [['key' => 'tuile_meca_gm'], ['key' => 'ecran'], ['key' => 'liteaux']],
                'openings' => [['kind' => 'roof_window', 'label' => 'Velux', 'w' => '78', 'h' => '98', 'count' => '4', 'surface' => '1'], ['kind' => 'chimney', 'w' => '0,6', 'h' => '45', 'surface' => '1']]],
            ['surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '11,2', 'h' => '4,5', 'slope' => '35']], 'materials' => [['key' => 'ecran']], 'openings' => [['w' => '780', 'h' => '980', 'count' => '4', 'surface' => '1']]],
            // Vos matériaux enregistrés sans quantité : 0 et une remarque, sauf quantité saisie.
            ['surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '8', 'h' => '5']], 'materials' => [['key' => 'perso_8'], ['key' => 'perso_9'], ['key' => 'perso_10']]],
            ['surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '8', 'h' => '5']], 'materials' => [['key' => 'perso_8', 'qty' => '50'], ['key' => 'perso_9', 'qty' => '1']]],
        ];
        // Cas tirés au hasard (toujours les mêmes).
        mt_srand(2026);
        for ($i = 0; $i < 40; $i++) {
            $n = fn () => str_replace('.', ',', (string) (mt_rand(1, 3000) / 100));
            $cases[] = [
                'margin' => (string) mt_rand(0, 25),
                'surfaces' => [
                    ['type' => 'roof', 'shape' => ['rect', 'trapeze', 'triangle'][mt_rand(0, 2)], 'a' => $n(), 'b' => $n(), 'h' => $n(), 'slope' => (string) mt_rand(0, 70), 'slope_unit' => ['deg', 'pct', 'rise'][mt_rand(0, 2)], 'count' => (string) mt_rand(1, 4)],
                    ['type' => 'gable', 'shape' => 'gable', 'a' => $n(), 'h' => $n(), 'h2' => $n(), 'count' => (string) mt_rand(1, 2)],
                    ['type' => 'wall', 'shape' => 'rect', 'a' => $n(), 'h' => $n()],
                ],
                'openings' => [['kind' => ['', 'roof_window', 'chimney', 'vent'][mt_rand(0, 3)], 'w' => $n(), 'h' => $n(), 'count' => '1', 'surface' => (string) mt_rand(1, 3)]],
                'lengths' => [
                    ['type' => 'eaves', 'length' => $n(), 'count' => (string) mt_rand(1, 3)], ['type' => 'ridge', 'length' => $n()],
                    ['type' => ['hip', 'valley', 'verge', 'flashing', 'downpipe'][mt_rand(0, 4)], 'length' => $n(), 'count' => (string) mt_rand(1, 4)],
                ],
                'materials' => array_map(fn ($m) => $m + ['fixing' => ['', 'third', 'half', 'all', 'x'][mt_rand(0, 4)]] + (mt_rand(0, 5) === 0 ? ['qty' => $n()] : []), array_merge(array_slice($allMaterials, mt_rand(0, 6)), $customMaterials)),
                'extras' => [['name' => 'Ajout '.$i, 'qty' => mt_rand(0, 1) ? $n() : '', 'unit' => ['u', 'm²', 'sac', 'L', 'x'][mt_rand(0, 4)], 'cost' => mt_rand(0, 1) ? $n() : '', 'price' => mt_rand(0, 1) ? $n() : '', 'option' => (string) mt_rand(0, 1)]],
                'difficulty' => ['steep' => (string) mt_rand(0, 1), 'high' => (string) mt_rand(0, 1), 'access' => (string) mt_rand(0, 1)],
                'services' => [['catalog_item_id' => '1', 'basis' => 'surface:all', 'hours' => $n()], ['catalog_item_id' => '2', 'basis' => 'length:eaves', 'option' => (string) mt_rand(0, 1)]],
                'counts' => ['downpipes' => (string) mt_rand(0, 4), 'ends' => '', 'corners' => (string) mt_rand(0, 4), 'hip_meets' => mt_rand(0, 1) ? '' : (string) mt_rand(0, 3), 'ridge_ends' => mt_rand(0, 1) ? '' : (string) mt_rand(0, 3)],
                'scaffolds' => [['length' => $n(), 'height' => $n(), 'count' => (string) mt_rand(1, 3)]],
                'removal' => ['kind' => ['', 'tuile_meca', 'tuile_plate', 'ardoise', 'bac_acier', 'fibrociment', 'autre'][mt_rand(0, 6)], 'kg' => mt_rand(0, 1) ? $n() : ''],
                'team' => (string) mt_rand(0, 4),
            ];
        }

        $phone = $this->node($cases)['results'];
        $server = app(MeasurementCalculator::class);
        foreach ($cases as $i => $case) {
            $this->assertSame(
                $this->normalize($this->numbers($server->calculate($case))),
                $this->normalize($this->numbers($phone[$i])),
                "Cas $i : le téléphone et le serveur ne calculent pas pareil."
            );
        }
    }

    public function test_roof_templates_create_the_expected_surfaces_and_lengths(): void
    {
        $templates = [
            // 2 pans, 10 × 8 m, 45°, sans débord, murs de 2,5 m
            ['kind' => 'gable2', 'length' => '10', 'width' => '8', 'slope' => '45', 'slopeUnit' => 'deg', 'overhang' => '', 'wallHeight' => '2,5'],
            // 4 pans, 12 × 8 m, 30°, débord 0,5 m (largeur donnée en premier : remise dans le bon sens)
            ['kind' => 'hip4', 'length' => '8', 'width' => '12', 'slope' => '30', 'slopeUnit' => 'deg', 'overhang' => '0,5', 'wallHeight' => ''],
            // Appentis 6 × 3 m, 1 m de hauteur
            ['kind' => 'shed', 'length' => '6', 'width' => '3', 'slope' => '1', 'slopeUnit' => 'rise', 'overhang' => '0', 'wallHeight' => '2'],
            // Pente manquante
            ['kind' => 'gable2', 'length' => '10', 'width' => '8', 'slope' => '', 'slopeUnit' => 'deg'],
            // 3 pans, 12 × 8 m, 35°, débord 0,4 m, murs de 3 m : une croupe, un pignon
            ['kind' => 'hip3', 'length' => '12', 'width' => '8', 'slope' => '35', 'slopeUnit' => 'deg', 'overhang' => '0,4', 'wallHeight' => '3'],
        ];
        $generated = $this->node([], $templates)['templates'];
        $calc = fn (array $t) => app(MeasurementCalculator::class)->calculate(['surfaces' => $t['surfaces'], 'lengths' => $t['lengths'], 'counts' => $t['counts']]);

        $r = $calc($generated[0]);
        $this->assertSame(113.14, $r['by_surface']['roof']);   // 2 × 10 × 4 ÷ cos 45°
        $this->assertSame(5.0, $r['by_length']['downpipe']);   // une descente par égout, à la hauteur des murs
        $this->assertSame(2, $r['counts']['downpipes']);
        $this->assertSame(2, $r['counts']['ridge_ends'], 'Deux abouts de faîtage sur un toit à 2 pans.');
        $this->assertSame(0, $r['counts']['hip_meets']);
        $this->assertSame(72.0, $r['by_surface']['gable']);    // 2 × (8 × 2,5 + 8 × 4 ÷ 2)
        $this->assertSame(50.0, $r['by_surface']['wall']);     // 2 × 10 × 2,5
        $this->assertSame(10.0, $r['by_length']['ridge']);
        $this->assertSame(20.0, $r['by_length']['eaves']);
        $this->assertSame(22.64, $r['by_length']['verge']);    // 4 × 5,66

        $r = $calc($generated[1]);
        $this->assertSame(135.1, $r['by_surface']['roof']);    // 13 × 9 ÷ cos 30°
        $this->assertSame(4.0, $r['by_length']['ridge']);      // 13 − 9
        $this->assertSame(44.0, $r['by_length']['eaves']);     // 2 × 13 + 2 × 9
        $this->assertSame(27.48, $r['by_length']['hip']);      // 4 × 6,87
        $this->assertSame(0.0, $r['by_surface']['wall']);
        $this->assertSame(2, $r['counts']['downpipes']);       // une descente sur chaque long pan (13 m)
        $this->assertSame(2, $r['counts']['hip_meets'], 'Une rencontre à chaque bout du faîtage.');
        $this->assertSame(0, $r['counts']['ridge_ends'], 'Pas d\'about de faîtage sur un toit à 4 pans.');
        $this->assertSame(4, $r['counts']['hip_ends']);
        $this->assertSame(0.0, $r['by_length']['downpipe'], 'Sans hauteur de murs, pas de longueur de descente.');

        $r = $calc($generated[2]);
        $this->assertSame('18,43', $generated[2]['surfaces'][0]['slope']);  // hauteur 1 m sur 3 m → 18,43°
        $this->assertSame(18.97, $r['by_surface']['roof']);
        $this->assertSame(6.32, $r['by_length']['verge']);
        $this->assertSame(6.0, $r['by_length']['flashing']);   // haut de pente, contre le mur : solin
        $this->assertSame(0, $r['counts']['ridge_ends']);
        $this->assertSame(27.0, $r['by_surface']['wall']);     // façade basse 6 × 2 + 2 murs de côté (3 + 2) ÷ 2 × 3
        $this->assertSame(2.0, $r['by_length']['downpipe']);
        $this->assertNotEmpty($generated[3]['problems']);
        $this->assertSame([], $generated[3]['surfaces']);

        // 3 pans : faîtage du pignon jusqu'aux arêtiers (12,8 − 4,4), 2 arêtiers, 2 rives au pignon, gouttière sur
        // 3 côtés (2 angles, 2 fonds), un about de faîtage, une rencontre, 2 abouts d'arêtier.
        $r = $calc($generated[4]);
        $this->assertSame(['Long pans', 'Croupe', 'Façades (long pans)', 'Façade (croupe)', 'Pignon'], array_column($generated[4]['surfaces'], 'label'));
        $this->assertEqualsWithDelta(137.51, $r['by_surface']['roof'], 0.02);   // 12,8 × 8,8 ÷ cos 35°
        $this->assertSame(8.4, $r['by_length']['ridge']);
        $this->assertSame(34.4, $r['by_length']['eaves']);     // 2 × 12,8 + 8,8
        $this->assertSame(13.88, $r['by_length']['hip']);      // 2 × 4,4 × √(2 + tan² 35°)
        $this->assertSame(10.74, $r['by_length']['verge']);    // 2 × 4,4 ÷ cos 35°
        $this->assertSame(96.0, $r['by_surface']['wall']);     // 2 × 12 × 3 + 8 × 3
        $this->assertSame(35.2, $r['by_surface']['gable']);    // 8 × 3 + 8 × 2,8 ÷ 2
        $this->assertSame([2, 2, 1, 1, 2, 2], [$r['counts']['ends'], $r['counts']['corners'], $r['counts']['ridge_ends'], $r['counts']['hip_meets'], $r['counts']['hip_ends'], $r['counts']['downpipes']]);
    }

    public function test_round_tower_template_gives_the_exact_cone(): void
    {
        $tower = fn (string $part, string $slope = '50', string $unit = 'deg') => ['kind' => 'tower', 'length' => '4', 'overhang' => '0,3',
            'slope' => $slope, 'slopeUnit' => $unit, 'wallHeight' => '6', 'towerPart' => $part];
        $generated = $this->node([], [
            $tower('1'),
            $tower('0.5'),
            $tower('1', '2,74', 'rise'),
            ['kind' => 'tower', 'length' => '', 'slope' => '50', 'slopeUnit' => 'deg'],
        ])['templates'];
        $calc = fn (array $t) => app(MeasurementCalculator::class)->calculate(['surfaces' => $t['surfaces'], 'lengths' => $t['lengths'], 'counts' => $t['counts']]);

        // Tour entière, 4 m de diamètre, débord 0,3 m, 50° : le cône (π × 2,3² ÷ cos 50°), l'égout rond (2π × 2,3), le
        // mur rond (π × 4 × 6) ; un épi au sommet, ni fond ni angle de gouttière, une descente.
        $r = $calc($generated[0]);
        $this->assertSame(['Toit de la tour (cône)', 'Mur de la tour'], array_column($generated[0]['surfaces'], 'label'));
        $this->assertEqualsWithDelta(25.86, $r['by_surface']['roof'], 0.02);
        $this->assertEqualsWithDelta(14.45, $r['by_length']['eaves'], 0.01);
        $this->assertEqualsWithDelta(75.4, $r['by_surface']['wall'], 0.05);
        $this->assertSame(0.0, $r['by_length']['hip']);
        $this->assertSame([0, 0, 0, 1, 0, 1], [$r['counts']['ends'], $r['counts']['corners'], $r['counts']['ridge_ends'], $r['counts']['hip_meets'], $r['counts']['hip_ends'], $r['counts']['downpipes']]);

        // Demi-tour contre la façade : la moitié du cône, de l'égout et du mur ; deux raccords contre la maison (de
        // l'égout au sommet : 2,3 ÷ cos 50°) ; deux fonds de gouttière.
        $r = $calc($generated[1]);
        $this->assertEqualsWithDelta(12.93, $r['by_surface']['roof'], 0.02);
        $this->assertEqualsWithDelta(7.23, $r['by_length']['eaves'], 0.01);
        $this->assertEqualsWithDelta(7.16, $r['by_length']['flashing'], 0.02);
        $this->assertSame(2, $r['counts']['ends']);

        // Pente donnée par la hauteur du sommet au-dessus des murs (sur le rayon).
        $this->assertSame(['53,87', 'deg'], [$generated[2]['surfaces'][0]['slope'], $generated[2]['surfaces'][0]['slope_unit']]);
        $this->assertSame(['Indiquez le diamètre de la tour.'], $generated[3]['problems']);
    }

    public function test_new_roof_templates_l_shape_mansard_and_dormer(): void
    {
        $generated = $this->node([], [
            ['kind' => 'lshape', 'length' => '12', 'width' => '8', 'wingLength' => '5', 'wingWidth' => '6', 'slope' => '45', 'slopeUnit' => 'deg', 'overhang' => ''],
            ['kind' => 'mansard', 'length' => '10', 'width' => '8', 'slope' => '30', 'slopeUnit' => 'deg', 'brisisSlope' => '70', 'brisisHeight' => '2,5', 'overhang' => ''],
            ['kind' => 'dormer', 'length' => '1,5', 'width' => '2', 'slope' => '45', 'slopeUnit' => 'deg', 'frontHeight' => '1,2', 'count' => '2'],
            ['kind' => 'mansard', 'length' => '10', 'width' => '3', 'slope' => '30', 'brisisSlope' => '50', 'brisisHeight' => '3'],
            ['kind' => 'lshape', 'length' => '12', 'width' => '8', 'slope' => '45'],
        ])['templates'];
        $calc = fn (array $t) => app(MeasurementCalculator::class)->calculate(['surfaces' => $t['surfaces'], 'lengths' => $t['lengths'], 'counts' => $t['counts']]);

        // Toit en L : surface = emprise (12 × 8 + 5 × 6) ÷ cos 45°.
        $r = $calc($generated[0]);
        $this->assertSame(178.19, $r['by_surface']['roof']);
        $this->assertSame(20.0, $r['by_length']['ridge']);     // 12 + (5 + 3)
        $this->assertSame(28.0, $r['by_length']['eaves']);     // 2 × 12 − 6 + 2 × 5
        $this->assertSame(31.12, $r['by_length']['verge']);    // 4 × 5,66 + 2 × 4,24
        $this->assertSame(10.4, $r['by_length']['valley']);    // 2 noues de 5,2
        $this->assertSame(['downpipes' => 3, 'ends' => 6, 'corners' => 2, 'ridge_ends' => 3, 'hip_meets' => 0, 'hip_ends' => 0, 'roof_windows' => 0, 'chimneys' => 0, 'vents' => 0], $r['counts'], 'Sans hauteur de murs : le nombre de descentes seulement ; trois abouts de faîtage.');

        // Mansarde : brisis à 70° sur 2,5 m de haut, terrasson à 30°.
        $r = $calc($generated[1]);
        $this->assertSame(124.57, $r['by_surface']['roof']);
        $this->assertSame(20.0, $r['by_length']['other']);     // lignes de bris
        $this->assertSame(24.92, $r['by_length']['verge']);

        // 2 lucarnes à 2 pans de 1,5 m × 2 m, façade de 1,2 m, pente 45° (le toit principal, à 31°, s'en déduit) :
        // le toit de la lucarne va jusqu'au bout de son faîtage (3,25 m), noues (noulets) et solins des jouées.
        $r = $calc($generated[2]);
        $this->assertSame(11.14, $r['by_surface']['roof']);
        $this->assertSame(9.53, $r['by_surface']['wall']);
        $this->assertSame(6.5, $r['by_length']['ridge']);       // 2 × 3,25
        $this->assertSame(6.56, $r['by_length']['valley']);     // 4 noulets de 1,64
        $this->assertSame(9.32, $r['by_length']['flashing']);   // 4 solins de jouée de 2,33

        $this->assertNotEmpty($generated[3]['problems'], 'Brisis plus large que la demi-maison : refusé.');
        $this->assertNotEmpty($generated[4]['problems'], 'Aile sans dimensions : refusé.');
    }

    public function test_dormer_kinds_have_their_own_roof_walls_and_lines(): void
    {
        $base = ['kind' => 'dormer', 'length' => '1,5', 'width' => '2', 'slopeUnit' => 'deg', 'frontHeight' => '1,2', 'count' => '2'];
        $generated = $this->node([], [
            $base + ['dormerType' => 'hip', 'slope' => '45'],
            $base + ['dormerType' => 'shed', 'slope' => '20'],
            $base + ['dormerType' => 'reverse', 'slope' => '10'],
            $base + ['dormerType' => 'reverse', 'slope' => '35'],
            ['dormerType' => 'gable', 'slope' => '0,75', 'slopeUnit' => 'rise'] + $base,
        ])['templates'];
        $calc = fn (array $t) => app(MeasurementCalculator::class)->calculate(['surfaces' => $t['surfaces'], 'lengths' => $t['lengths'], 'counts' => $t['counts']]);

        // À croupe (capucine) : même toit qu'à 2 pans, façade droite ; faîtage plus court, 2 arêtiers, égout devant.
        $r = $calc($generated[0]);
        $this->assertSame(11.14, $r['by_surface']['roof']);
        $this->assertSame(8.4, $r['by_surface']['wall']);       // jouées 4 × 1,2 + façades 2 × 1,8
        $this->assertSame(5.0, $r['by_length']['ridge']);       // 2 × 2,5
        $this->assertSame(5.2, $r['by_length']['hip']);         // 4 × 1,30
        $this->assertSame(11.0, $r['by_length']['eaves']);      // 2 × 1,5 devant + 4 × 2 sur les côtés
        $this->assertSame(6.56, $r['by_length']['valley']);
        $this->assertSame('Croupe de lucarne', $generated[0]['surfaces'][1]['label']);

        // Rampante (1 pan à 20°, dans le sens du toit) : égout devant, rives, raccord haut et solins (toit à 44°).
        $r = $calc($generated[1]);
        $this->assertSame(6.39, $r['by_surface']['roof']);      // 2 × 1,5 × 2 ÷ cos 20°
        $this->assertSame(8.4, $r['by_surface']['wall']);
        $this->assertSame(3.0, $r['by_length']['eaves']);
        $this->assertSame(8.52, $r['by_length']['verge']);      // 4 × 2,13
        $this->assertSame(14.12, $r['by_length']['flashing']);  // raccords 2 × 1,5 + solins 4 × 2,78
        $this->assertSame(0.0, $r['by_length']['valley']);

        // Chien-assis (1 pan à 10°, en pente inversée) : bord haut devant, noue au fond, pas d'égout.
        $r = $calc($generated[2]);
        $this->assertSame(6.09, $r['by_surface']['roof']);
        $this->assertSame(3.0, $r['by_length']['ridge']);
        $this->assertSame(3.0, $r['by_length']['valley']);
        $this->assertSame(8.12, $r['by_length']['verge']);      // 4 × 2,03
        $this->assertSame(8.68, $r['by_length']['flashing']);   // 4 solins de 2,17 (toit à 23°)
        $this->assertSame(0.0, $r['by_length']['eaves']);
        $this->assertSame('Façade de chien-assis', $generated[2]['surfaces'][2]['label']);

        // Chien-assis plus pentu que ce que permettent sa façade et sa profondeur : refusé, expliqué.
        $this->assertStringStartsWith('Chien-assis : avec cette pente', $generated[3]['problems'][0]);

        // Le toit principal sous les lucarnes : une ouverture (largeur × longueur dans la pente du toit principal).
        $this->assertSame(['kind' => '', 'label' => 'Sous les lucarnes (toit retiré)', 'w' => '1,5', 'h' => '3,06', 'count' => '2', 'surface' => ''], $generated[0]['openings'][0]);
        $this->assertSame(['1,5', '2,78'], [$generated[1]['openings'][0]['w'], $generated[1]['openings'][0]['h']]);
        $this->assertSame('2,17', $generated[2]['openings'][0]['h']);

        // Pente donnée par la hauteur du faîtage de la lucarne (0,75 m sur sa demi-largeur) : 45°.
        $this->assertSame('45', $generated[4]['surfaces'][0]['slope']);
        $this->assertSame(11.14, $calc($generated[4])['by_surface']['roof']);
    }

    public function test_the_main_roof_under_the_dormers_is_removed(): void
    {
        $generated = $this->node([], [
            ['kind' => 'gable2', 'length' => '12', 'width' => '9', 'slope' => '45', 'slopeUnit' => 'deg', 'overhang' => ''],
            ['kind' => 'dormer', 'dormerType' => 'gable', 'length' => '1,5', 'width' => '2', 'slope' => '45', 'slopeUnit' => 'deg', 'frontHeight' => '1,2', 'count' => '2'],
        ])['templates'];
        $calc = fn (array $data) => app(MeasurementCalculator::class)->calculate($data + ['lengths' => [], 'counts' => []]);
        $main = $generated[0]['surfaces'];
        $dormer = $generated[1];
        $without = $calc(['surfaces' => array_merge($main, $dormer['surfaces'])]);
        $openings = array_map(fn ($o) => ['surface' => '1'] + $o, $dormer['openings']);
        $with = $calc(['surfaces' => array_merge($main, $dormer['surfaces']), 'openings' => $openings]);

        // 2 × 1,5 × 3,06 = 9,18 m² de moins sur le toit principal (pan n° 1), rien d'autre ne change.
        $this->assertSame(round($without['by_surface']['roof'] - 9.18, 2), $with['by_surface']['roof']);
        $this->assertSame(9.18, $with['surfaces'][0]['openings']);
        $this->assertSame($without['by_surface']['wall'], $with['by_surface']['wall']);
    }

    public function test_dictation_and_aerial_outline(): void
    {
        $out = $this->node([], [], ['douze virgule cinq', '3 fois 4,2', 'quatre mètres vingt', '1 250,5', 'vingt-deux'], [
            [[48.7, 2.2], [48.7, 2.20013641], [48.70009, 2.20013641], [48.70009, 2.2]],
        ]);
        $this->assertSame(['12,5', '3*4,2', '4,20', '1250,5', '22'], $out['spoken']);
        $this->assertSame(12.5, MeasurementCalculator::number($out['spoken'][0]));
        $this->assertSame(12.6, MeasurementCalculator::number($out['spoken'][1]));

        // Rectangle d'environ 10 m × 10 m relevé sur la vue aérienne.
        $polygon = $out['polygons'][0];
        $this->assertEqualsWithDelta(100.1, $polygon['area'], 1.0);
        $this->assertCount(4, $polygon['edges']);
        $this->assertEqualsWithDelta(40.0, $polygon['perimeter'], 0.5);
    }

    public function test_calculator_in_fields(): void
    {
        $n = fn ($v) => MeasurementCalculator::number($v);
        $this->assertSame(9.9, $n('4,2×2+1,5'));
        $this->assertSame(5.75, $n('(12-0,5)/2'));
        $this->assertSame(12.0, $n('3 x 4'));
        $this->assertSame(1.25, $n('2,5:2'));
        $this->assertSame(0.0, $n('1/0'));
        $this->assertSame(0.0, $n('(2'));
        $this->assertSame(0.0, $n('2-5'), 'Jamais négatif.');
        $this->assertSame(0.0, $n('abc'));
        $this->assertSame(1250.5, $n('1 250,5'));
    }
}
