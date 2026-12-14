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
            ['name' => 'lshape', 'polygon' => [[-6, 3.5], [-6, -3.5], [-1, -3.5], [-1, -9.5], [5, -9.5], [5, -3.5], [6, -3.5], [6, 3.5]], 'roofs' => [
                ['kind' => 'gable2', 'L' => 12, 'W' => 7, 'slope' => 35, 'overhang' => 0.3, 'wall' => 3],
                ['kind' => 'gable2', 'L' => 9.5, 'W' => 6, 'slope' => 35, 'overhang' => 0.3, 'wall' => 3, 'angle' => 90, 'cx' => 2, 'cy' => -4.75],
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

    public function test_l_shaped_house_gets_one_line_per_pan(): void
    {
        $r = $this->roof('lshape');

        $this->assertSame('complex', $r['kind']);
        $this->assertCount(4, $r['pans']);
        foreach ($r['pans'] as $slope) {
            $this->assertEqualsWithDelta(35, $slope, 1.5);
        }
        $roofs = array_values(array_filter($r['rows']['surfaces'], fn ($s) => $s['type'] === 'roof'));
        $this->assertCount(4, $roofs);
        $this->assertEqualsWithDelta(158, $r['calc']['by_surface']['roof'], 158 * 0.06);
        $this->assertStringContainsString('un pan par ligne', $r['warnings'][0]);
        $this->assertGreaterThan(0, $r['calc']['by_length']['eaves']);
        $this->assertGreaterThan(0, $r['calc']['by_surface']['gable']);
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
