<?php

namespace Tests\Feature;

use App\Support\MaterialLibrary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Mesure automatique (public/js/roof-auto.js) : toits simulés comme le relevé laser de l'IGN
 * (hauteurs tous les 50 cm, avec du bruit), contours comme la BD TOPO.
 */
class MeasurementAutoTest extends TestCase
{
    use RefreshDatabase;

    private static ?array $out = null;

    /** Rectangle L × W centré en (cx, cy), côté L tourné de $angle degrés. */
    private static function rect(float $l, float $w, float $angle = 0, float $cx = 0, float $cy = 0): array
    {
        $c = cos(deg2rad($angle));
        $s = sin(deg2rad($angle));

        return array_map(fn ($p) => [$cx + $p[0] * $c - $p[1] * $s, $cy + $p[0] * $s + $p[1] * $c], [[-$l / 2, -$w / 2], [$l / 2, -$w / 2], [$l / 2, $w / 2], [-$l / 2, $w / 2]]);
    }

    /** Points tournés de $angle degrés autour de l'origine (les maisons ne suivent pas le quadrillage du relevé). */
    private static function turn(array $points, float $angle): array
    {
        $c = cos(deg2rad($angle));
        $s = sin(deg2rad($angle));

        return array_map(fn ($p) => [$p[0] * $c - $p[1] * $s, $p[0] * $s + $p[1] * $c], $points);
    }

    private function simulate(): array
    {
        if (self::$out !== null) {
            return self::$out;
        }
        $node = (new ExecutableFinder)->find('node');
        if (! $node) {
            $this->markTestSkipped('Node.js absent : la mesure automatique ne peut pas être vérifiée ici.');
        }
        $scenarios = [
            ['name' => 'gable2', 'polygon' => self::rect(12, 8, 25), 'roofs' => [['kind' => 'gable2', 'L' => 12, 'W' => 8, 'slope' => 35, 'overhang' => 0.4, 'wall' => 3, 'angle' => 25]]],
            ['name' => 'hip4', 'polygon' => self::rect(14, 9, -10), 'roofs' => [['kind' => 'hip4', 'L' => 14, 'W' => 9, 'slope' => 30, 'overhang' => 0.5, 'wall' => 2.8, 'angle' => -10]]],
            ['name' => 'flat', 'polygon' => self::rect(10, 10), 'roofs' => [['kind' => 'flat', 'L' => 10, 'W' => 10, 'wall' => 6]]],
            // Appentis contre la maison (au sud) : le mur haut est celui de la maison.
            ['name' => 'shed', 'polygon' => self::rect(6, 3), 'neighbours' => [self::rect(10, 8, 0, 0, -5.5)], 'roofs' => [
                ['kind' => 'shed', 'L' => 6, 'W' => 3, 'slope' => 15, 'overhang' => 0.3, 'wall' => 2.4],
                ['kind' => 'gable2', 'L' => 10, 'W' => 8, 'slope' => 40, 'overhang' => 0.3, 'wall' => 3.2, 'cy' => -5.5],
            ]],
            // Maison de ville entre deux voisines : pignons mitoyens.
            ['name' => 'terrace', 'polygon' => self::rect(6, 9), 'neighbours' => [self::rect(6, 9, 0, -6, 0), self::rect(6, 9, 0, 6, 0)], 'roofs' => [['kind' => 'gable2', 'L' => 18, 'W' => 9, 'slope' => 40, 'overhang' => 0.35, 'wall' => 5.5]]],
            // Maison en L : aile de 6 m de large sur le long pan sud (2 faîtages, 2 noues).
            ['name' => 'lshape', 'polygon' => self::turn([[-6, 3.5], [-6, -3.5], [-1, -3.5], [-1, -9.5], [5, -9.5], [5, -3.5], [6, -3.5], [6, 3.5]], 20), 'roofs' => [
                ['kind' => 'gable2', 'L' => 12, 'W' => 7, 'slope' => 35, 'overhang' => 0.3, 'wall' => 3, 'angle' => 20],
                ['kind' => 'gable2', 'L' => 9.5, 'W' => 6, 'slope' => 35, 'overhang' => 0.3, 'wall' => 3, 'angle' => 110, 'cx' => self::turn([[2, -4.75]], 20)[0][0], 'cy' => self::turn([[2, -4.75]], 20)[0][1]],
            ]],
            // Pignon à l'ouest, croupe à l'est : un faîtage, deux arêtiers.
            ['name' => 'halfhip', 'polygon' => self::rect(12, 8, 20), 'roofs' => [['kind' => 'halfhip', 'L' => 12, 'W' => 8, 'slope' => 35, 'overhang' => 0.3, 'wall' => 3, 'angle' => 20]]],
            // Appentis plus bas contre le pignon est : une marche, pas d'arêtier ni de noue.
            ['name' => 'step', 'polygon' => self::rect(18, 8, 20, ...self::turn([[3, 0]], 20)[0]), 'roofs' => [
                ['kind' => 'gable2', 'L' => 12, 'W' => 8, 'slope' => 35, 'overhang' => 0.3, 'wall' => 3.5, 'angle' => 20],
                ['kind' => 'shed', 'L' => 8, 'W' => 6, 'slope' => 10, 'overhang' => 0.3, 'wall' => 2.4, 'angle' => -70, 'cx' => self::turn([[9, 0]], 20)[0][0], 'cy' => self::turn([[9, 0]], 20)[0][1]],
            ]],
            // Toit en deux niveaux (même pente, 1 m de marche) : un seul pan, la marche est un mur avec son solin.
            ['name' => 'levels', 'polygon' => self::rect(14, 8, 20), 'roofs' => [
                ['kind' => 'shed', 'L' => 9, 'W' => 8, 'slope' => 9, 'overhang' => 0.3, 'wall' => 3.8, 'angle' => 20, 'cx' => self::turn([[-2.5, 0]], 20)[0][0], 'cy' => self::turn([[-2.5, 0]], 20)[0][1]],
                ['kind' => 'shed', 'L' => 5, 'W' => 8, 'slope' => 9, 'overhang' => 0.3, 'wall' => 2.8, 'angle' => 20, 'cx' => self::turn([[4.5, 0]], 20)[0][0], 'cy' => self::turn([[4.5, 0]], 20)[0][1]],
            ]],
            ['name' => 'nolidar', 'polygon' => self::rect(11, 8, 15), 'lidar' => false, 'props' => ['hauteur' => 5.5]],
            ['name' => 'nolidar-slope', 'polygon' => self::rect(11, 8, 15), 'lidar' => false, 'props' => ['hauteur' => 5.5], 'choice' => ['kind' => 'gable2', 'slope' => '35', 'overhang' => '0,3']],
            // Terrain en pente (12 cm par mètre vers le nord) : murs plus hauts au sud.
            ['name' => 'sloped', 'polygon' => self::rect(12, 8), 'groundSlope' => [0, 0.12], 'roofs' => [['kind' => 'gable2', 'L' => 12, 'W' => 8, 'slope' => 35, 'overhang' => 0.4, 'wall' => 3]]],
        ];
        $process = new Process([$node, base_path('tests/js/roof-auto-cli.js')]);
        $process->setInput(json_encode([
            'scenarios' => $scenarios,
            'config' => app(MaterialLibrary::class)->calcConfig(),
            'pick' => ['buildings' => [self::rect(10, 8), self::rect(6, 5, 0, 12, 0)], 'points' => [[0, 0], [12, 1], [9.5, 0], [40, 40]]],
        ]));
        $process->setTimeout(120);
        $process->mustRun();
        $out = json_decode($process->getOutput(), true);
        $out['results'] = collect($out['results'])->keyBy('name')->all();

        return self::$out = $out;
    }

    private function roof(string $name): array
    {
        return $this->simulate()['results'][$name];
    }

    /** @return array<string, array<string, mixed>> lignes du métré par repère */
    private function surfaces(array $r): array
    {
        return collect($r['rows']['surfaces'])->keyBy('label')->all();
    }

    private static function n(string $value): float
    {
        return (float) str_replace(',', '.', $value);
    }

    public function test_two_pan_roof_and_its_facades_are_measured(): void
    {
        $r = $this->roof('gable2');

        $this->assertSame(['gable2', true, []], [$r['kind'], $r['lidar'], $r['warnings']]);
        $this->assertEqualsWithDelta(35, $r['slope'], 1);
        $this->assertEqualsWithDelta(0.4, $r['overhang'], 0.1);
        $this->assertEqualsWithDelta(3, $r['wallHeight'], 0.1);
        $this->assertEqualsWithDelta(5.8, $r['ridgeHeight'], 0.15);
        $this->assertEqualsWithDelta(96, $r['footprint'], 0.5);

        // Toit : (12 + 2 × 0,4) × (8 + 2 × 0,4) ÷ cos 35° ; faîtage, égouts et rives.
        $this->assertEqualsWithDelta(137.5, $r['calc']['by_surface']['roof'], 137.5 * 0.03);
        $this->assertEqualsWithDelta(12.8, $r['calc']['by_length']['ridge'], 0.3);
        $this->assertEqualsWithDelta(25.6, $r['calc']['by_length']['eaves'], 0.6);
        $this->assertEqualsWithDelta(21.5, $r['calc']['by_length']['verge'], 0.6);
        // Façades : 2 murs de 12 m sous l'égout, 2 pignons de 8 m qui montent au faîtage.
        $this->assertEqualsWithDelta(72, $r['calc']['by_surface']['wall'], 72 * 0.05);
        $this->assertEqualsWithDelta(70.4, $r['calc']['by_surface']['gable'], 70.4 * 0.05);
        $walls = $this->surfaces($r);
        $this->assertSame(['Pans de toiture', 'Façade sud-est', 'Pignon nord-est', 'Façade nord-ouest', 'Pignon sud-ouest'], array_keys($walls));
        $this->assertSame(['gable', 'gable', '8'], [$walls['Pignon nord-est']['type'], $walls['Pignon nord-est']['shape'], $walls['Pignon nord-est']['a']]);
        $this->assertEqualsWithDelta(5.8, self::n($walls['Pignon nord-est']['h2']), 0.15);
        $this->assertSame([], $r['calc']['problems']);
    }

    public function test_hip_flat_and_lean_to_roofs(): void
    {
        $hip = $this->roof('hip4');
        $this->assertSame('hip4', $hip['kind']);
        $this->assertEqualsWithDelta(30, $hip['slope'], 1);
        $this->assertEqualsWithDelta(173.2, $hip['calc']['by_surface']['roof'], 173.2 * 0.03);
        $this->assertEqualsWithDelta(0, $hip['calc']['by_surface']['gable'], 0.01);
        $this->assertGreaterThan(25, $hip['calc']['by_length']['hip']);

        $flat = $this->roof('flat');
        $this->assertSame(['flat', 0], [$flat['kind'], $flat['slope']]);
        $this->assertEqualsWithDelta(100, $flat['calc']['by_surface']['roof'], 2);
        $this->assertEqualsWithDelta(240, $flat['calc']['by_surface']['wall'], 5);
        $this->assertStringContainsString('Toit plat', $flat['warnings'][0]);

        // Appentis : le mur haut est celui de la maison (mitoyen) ; côtés en pente, façade basse.
        $shed = $this->roof('shed');
        $this->assertSame('shed', $shed['kind']);
        $this->assertEqualsWithDelta(15, $shed['slope'], 1);
        $this->assertEqualsWithDelta(6, $shed['sharedLength'], 0.3);
        $walls = $this->surfaces($shed);
        $this->assertSame(['Pan de toiture', 'Pignon est', 'Façade nord', 'Pignon ouest'], array_keys($walls));
        $this->assertEqualsWithDelta(2.4, self::n($walls['Façade nord']['h']), 0.1);
        $this->assertEqualsWithDelta(3.2, self::n($walls['Pignon est']['h2']), 0.1);
    }

    public function test_party_walls_of_a_terraced_house_are_not_counted(): void
    {
        $r = $this->roof('terrace');

        $this->assertSame('gable2', $r['kind']);
        $this->assertEqualsWithDelta(40, $r['slope'], 1);
        $this->assertEqualsWithDelta(18, $r['sharedLength'], 0.5);
        $this->assertEqualsWithDelta(5.5, $r['wallHeight'], 0.1);
        // Seulement la façade sur rue et celle sur jardin ; pas de débord contre les voisins.
        $walls = $this->surfaces($r);
        $this->assertSame(['Pans de toiture', 'Façade sud', 'Façade nord'], array_keys($walls));
        $this->assertSame('6', $walls['Pans de toiture']['a']);
        $this->assertEqualsWithDelta(66, $r['calc']['by_surface']['wall'], 2);
    }

    /** @return array<string, float> longueurs trouvées (repère du métré => mètres) */
    private function lines(array $r): array
    {
        return collect($r['rows']['lengths'])->filter(fn ($l) => str_ends_with($l['label'], '(relevé)'))
            ->mapWithKeys(fn ($l) => [$l['label'] => self::n($l['length'])])->all();
    }

    public function test_l_shaped_house_gets_one_line_per_pan_with_its_ridges_and_valleys(): void
    {
        $r = $this->roof('lshape');

        $this->assertSame('complex', $r['kind']);
        $this->assertCount(4, $r['pans']);
        foreach ($r['pans'] as $slope) {
            $this->assertEqualsWithDelta(35, $slope, 1.5);
        }
        $roofs = array_values(array_filter($r['rows']['surfaces'], fn ($s) => $s['type'] === 'roof'));
        $this->assertCount(4, $roofs);
        // (12,6 × 7,6 + 6,6 × 6) ÷ cos 35°, débords compris.
        $this->assertEqualsWithDelta(165.2, $r['calc']['by_surface']['roof'], 165.2 * 0.03);
        $this->assertStringContainsString('un pan par ligne', $r['warnings'][0]);
        $this->assertStringContainsString('faîtages (en rouge sur la photo)', $r['warnings'][0]);
        $this->assertGreaterThan(0, $r['calc']['by_length']['eaves']);
        $this->assertGreaterThan(0, $r['calc']['by_surface']['gable']);

        // Faîtage du corps (12 m + 2 débords), faîtage de l'aile jusqu'au pan sud, une noue de chaque côté
        // de l'aile (4,24 m vue du dessus + débord, en pente) ; 3 abouts de faîtage (pas à la rencontre).
        $lines = $this->lines($r);
        $this->assertSame(['Faîtage 1 (relevé)', 'Faîtage 2 (relevé)', 'Noue 1 (relevé)', 'Noue 2 (relevé)'], array_keys($lines));
        $this->assertEqualsWithDelta(12.6, $lines['Faîtage 1 (relevé)'], 0.3);
        $this->assertEqualsWithDelta(9.3, $lines['Faîtage 2 (relevé)'], 0.3);
        $this->assertEqualsWithDelta(5.21, $lines['Noue 1 (relevé)'], 0.25);
        $this->assertEqualsWithDelta(5.21, $lines['Noue 2 (relevé)'], 0.25);
        $this->assertSame(['ridge_ends' => '3'], $r['rows']['counts']);
        $this->assertEqualsWithDelta(21.9, $r['calc']['by_length']['ridge'], 0.5);
        $this->assertEqualsWithDelta(10.42, $r['calc']['by_length']['valley'], 0.5);
        // Lignes placées sur la photo : deux points (latitude, longitude) près de la maison.
        foreach ($r['lines'] as $line) {
            $this->assertCount(2, $line['latlngs']);
            $this->assertEqualsWithDelta(48.7, $line['latlngs'][0][0], 0.001);
            $this->assertEqualsWithDelta(2.25, $line['latlngs'][1][1], 0.001);
        }
    }

    public function test_half_hipped_roof_gets_its_ridge_and_hips(): void
    {
        $r = $this->roof('halfhip');

        $this->assertSame('complex', $r['kind']);
        // Faîtage du pignon (débord compris) jusqu'à la croupe ; arêtiers de 4 × √2 m vue du dessus, plus le
        // débord, en pente ; un about de faîtage (au pignon), un about d'arêtier en bas de chacun.
        $lines = $this->lines($r);
        $this->assertSame(['Faîtage (relevé)', 'Arêtier 1 (relevé)', 'Arêtier 2 (relevé)'], array_keys($lines));
        $this->assertEqualsWithDelta(8.3, $lines['Faîtage (relevé)'], 0.25);
        $this->assertEqualsWithDelta(6.78, $lines['Arêtier 1 (relevé)'], 0.25);
        $this->assertEqualsWithDelta(6.78, $lines['Arêtier 2 (relevé)'], 0.25);
        $this->assertSame(['ridge_ends' => '1', 'hip_ends' => '2'], $r['rows']['counts']);
        $walls = $this->surfaces($r);
        $this->assertSame('gable', $walls['Pignon ouest']['type']);
        $this->assertArrayNotHasKey('Pignon est', $walls);
    }

    public function test_a_lower_lean_to_makes_no_false_hip_or_valley(): void
    {
        $r = $this->roof('step');

        $this->assertSame('complex', $r['kind']);
        $this->assertCount(3, $r['pans']);
        // Seulement le faîtage de la maison : de son pignon ouest (débord compris) à son pignon est, au-dessus
        // de l'appentis (un about de chaque côté).
        $lines = $this->lines($r);
        $this->assertSame(['Faîtage (relevé)'], array_keys($lines));
        $this->assertEqualsWithDelta(12.5, $lines['Faîtage (relevé)'], 0.35);
        $this->assertSame(['ridge_ends' => '2'], $r['rows']['counts']);

        // Le pignon est de la maison dépasse au-dessus de l'appentis : 8 m de large, de l'égout (3,50 m) au
        // faîtage (6,30 m), moins le haut de l'appentis (3,46 m) ≈ 11,5 m² ; solin tout le long.
        $walls = $this->surfaces($r);
        $gable = $walls['Pignon est au-dessus du toit bas'];
        $this->assertSame(['gable', 'gable'], [$gable['type'], $gable['shape']]);
        $this->assertEqualsWithDelta(8, self::n($gable['a']), 0.6);
        $this->assertEqualsWithDelta(2.84, self::n($gable['h2']), 0.2);
        $this->assertEqualsWithDelta(11.5, self::n($gable['a']) * (self::n($gable['h']) + self::n($gable['h2'])) / 2, 1.2);
        $solin = collect($r['rows']['lengths'])->firstWhere('label', 'Solin contre le mur est');
        $this->assertSame('flashing', $solin['type']);
        $this->assertEqualsWithDelta(8, self::n($solin['length']), 0.6);
    }

    public function test_a_roof_on_two_levels_is_one_pan_and_its_step_a_wall(): void
    {
        $r = $this->roof('levels');

        // Pas de faux pan raide le long de la marche : un seul pan à 9°, toit à 1 pan.
        $this->assertSame(['shed', [9.0]], [$r['kind'], array_map(fn ($s) => round($s), $r['pans'])]);
        $this->assertEqualsWithDelta(127.1, $r['calc']['by_surface']['roof'], 127.1 * 0.03);   // 14,6 × 8,6 ÷ cos 9°
        $walls = $this->surfaces($r);
        $step = $walls['Mur est au-dessus du toit bas'];
        $this->assertSame(['wall', 'rect'], [$step['type'], $step['shape']]);
        $this->assertEqualsWithDelta(8, self::n($step['a']), 0.6);
        $this->assertEqualsWithDelta(1, self::n($step['h']), 0.12);
        $this->assertEqualsWithDelta(8, self::n(collect($r['rows']['lengths'])->firstWhere('label', 'Solin contre le mur est')['length']), 0.6);

        // Ailleurs, aucun mur au-dessus d'un toit bas (noues, arêtiers et pignons ne sont pas des marches).
        foreach (['gable2', 'hip4', 'lshape', 'halfhip', 'terrace', 'sloped', 'flat'] as $name) {
            $this->assertSame([], array_values(array_filter(array_keys($this->surfaces($this->roof($name))), fn ($l) => str_contains($l, 'au-dessus'))), $name);
        }
    }

    public function test_without_laser_survey_the_slope_is_asked(): void
    {
        $r = $this->roof('nolidar');
        $this->assertSame([false, 'gable2', null, 5.5], [$r['lidar'], $r['kind'], $r['slope'], $r['wallHeight']]);
        $this->assertStringContainsString('Relevé laser indisponible ici', $r['warnings'][0]);
        $this->assertSame(['Indiquez la pente (en degrés, en % ou par la hauteur du faîtage).'], $r['rows']['problems']);

        // Pente donnée (ou mesurée avec le téléphone) : toit et façades sont créés.
        $done = $this->roof('nolidar-slope');
        $this->assertSame([], $done['rows']['problems']);
        $walls = $this->surfaces($done);
        $this->assertSame(['5,5', '8,3'], [$walls['Pignon est']['h'], $walls['Pignon est']['h2']]);
        $this->assertGreaterThan(110, $done['calc']['by_surface']['roof']);
    }

    public function test_each_wall_gets_its_height_on_sloping_ground(): void
    {
        $r = $this->roof('sloped');
        $walls = $this->surfaces($r);

        $this->assertEqualsWithDelta(35, $r['slope'], 1);
        $this->assertEqualsWithDelta(3.59, self::n($walls['Façade sud']['h']), 0.1);
        $this->assertEqualsWithDelta(2.43, self::n($walls['Façade nord']['h']), 0.1);
    }

    public function test_the_touched_building_is_picked_and_ign_addresses_are_right(): void
    {
        $out = $this->simulate();

        // Dedans, dans le second bâtiment, juste à côté de lui, puis loin de tout.
        $this->assertSame(['b0', 'b1', 'b1', null], $out['picks']);
        $this->assertStringContainsString('TYPENAMES=BDTOPO_V3:batiment&OUTPUTFORMAT=application/json&SRSNAME=EPSG:4326', $out['urls']['buildings']);
        $this->assertStringContainsString(',urn:ogc:def:crs:EPSG::4326', $out['urls']['buildings']);
        $this->assertStringContainsString('LAYERS=IGNF_LIDAR-HD_MNS_ELEVATION.ELEVATIONGRIDCOVERAGE.LAMB93', $out['urls']['grid']);
        $this->assertStringContainsString('&CRS=EPSG:4326&BBOX=48.1000000,2.1000000,48.2000000,2.2000000&WIDTH=40&HEIGHT=30&FORMAT=image/x-bil;bits=32', $out['urls']['grid']);
    }

    public function test_metre_screen_offers_the_automatic_measure(): void
    {
        $this->actingAs($this->admin());

        $response = $this->get(route('measurements.create'))->assertOk()
            ->assertSee('data-aerial-start="auto"', false)
            ->assertSee('Mesure automatique')
            ->assertSee('value="auto" data-aerial-mode', false)
            ->assertSee('data-buildings="https://data.geopf.fr/wfs/ows" data-elevation="https://data.geopf.fr/wms-r/wms"', false)
            ->assertSee('js/roof-auto.js', false);
        // Le navigateur a le droit d'interroger la Géoplateforme de l'IGN.
        $this->assertStringContainsString("connect-src 'self' https://data.geopf.fr", (string) $response->headers->get('Content-Security-Policy'));
    }
}
