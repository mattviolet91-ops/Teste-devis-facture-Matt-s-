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
            'materials' => array_map(fn ($m) => [$m['key'], $m['base'], $m['quantity'], $m['packs'], $m['coats'], $m['rows'], $m['sheets'], $m['cost'], $m['option'], $m['follows']], $r['materials']),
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
        ], 'metre.removal' => ['ardoise' => 32], 'metre.difficulty' => ['steep' => 12.5, 'access' => 0]]);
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
            ['surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '6', 'h' => '3', 'slope' => '25']], 'lengths' => [['type' => 'eaves', 'length' => '6']], 'counts' => ['downpipes' => '1'], 'materials' => [['key' => 'gouttiere'], ['key' => 'bac_acier']], 'services' => [['catalog_item_id' => '2', 'basis' => 'length:all']]],
            ['surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '10', 'h' => '5']], 'removal' => ['kind' => 'autre', 'kg' => '55'], 'counts' => ['downpipes' => '4', 'ends' => '0'], 'materials' => [['key' => 'naissances'], ['key' => 'fonds'], ['key' => 'angles']]],
            ['margin' => '7,5', 'surfaces' => [], 'lengths' => [['type' => 'eaves', 'length' => '33,33', 'count' => '3']], 'materials' => [['key' => 'gouttiere'], ['key' => 'crochets'], ['key' => 'peinture_zinguerie']]],
            [],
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
                'materials' => array_map(fn ($m) => $m + ['fixing' => ['', 'third', 'half', 'all', 'x'][mt_rand(0, 4)]], array_slice($allMaterials, mt_rand(0, 6))),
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

        // 2 lucarnes de 1,5 m × 2 m : toit, jouées et façade ajoutés.
        $r = $calc($generated[2]);
        $this->assertSame(8.49, $r['by_surface']['roof']);
        $this->assertSame(9.53, $r['by_surface']['wall']);
        $this->assertSame(9.32, $r['by_length']['valley']);

        $this->assertNotEmpty($generated[3]['problems'], 'Brisis plus large que la demi-maison : refusé.');
        $this->assertNotEmpty($generated[4]['problems'], 'Aile sans dimensions : refusé.');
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
