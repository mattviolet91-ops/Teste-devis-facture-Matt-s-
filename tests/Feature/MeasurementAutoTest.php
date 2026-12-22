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

    /** Lucarnes du toit d'essai (2 pans de 12 × 9 m à 45°). */
    private static array $dormers = [
        ['type' => 'gable', 'x' => -3.5, 'side' => -1, 'wd' => 1.4, 'hf' => 1.2, 'slope' => 45],
        ['type' => 'shed', 'x' => 0, 'side' => -1, 'wd' => 1.8, 'hf' => 1.1, 'slope' => 15],
        ['type' => 'hip', 'x' => 3.5, 'side' => -1, 'wd' => 1.4, 'hf' => 1.2, 'slope' => 45],
        ['type' => 'reverse', 'x' => -2, 'side' => 1, 'wd' => 1.8, 'hf' => 1.3, 'slope' => 12],
        ['type' => 'gable', 'x' => 3, 'side' => 1, 'wd' => 1.2, 'hf' => 1.1, 'slope' => 50],
    ];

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
            // Lucarnes, à 70 cm du mur : au sud une jacobine, une rampante, une capucine ; au nord un chien-assis et
            // une petite jacobine (x : le long du faîtage ; hf : hauteur de façade).
            ['name' => 'dormers', 'polygon' => self::rect(12, 9, 20), 'roofs' => [['kind' => 'gable2', 'L' => 12, 'W' => 9, 'slope' => 45, 'overhang' => 0.3, 'wall' => 3, 'angle' => 20, 'dormers' => self::$dormers]]],
            ['name' => 'dormers-north', 'polygon' => self::rect(12, 9, 20), 'choice' => ['panCompass' => ['nord'], 'dormerCompass' => 'nord'], 'roofs' => [['kind' => 'gable2', 'L' => 12, 'W' => 9, 'slope' => 45, 'overhang' => 0.3, 'wall' => 3, 'angle' => 20, 'dormers' => self::$dormers]]],
            ['name' => 'dormers-hip4', 'polygon' => self::rect(14, 10, -10), 'roofs' => [['kind' => 'hip4', 'L' => 14, 'W' => 10, 'slope' => 40, 'overhang' => 0.4, 'wall' => 3, 'angle' => -10, 'dormers' => [
                ['type' => 'gable', 'x' => -2, 'side' => -1, 'wd' => 1.4, 'hf' => 1.3, 'slope' => 45],
                ['type' => 'reverse', 'x' => 2, 'side' => 1, 'wd' => 2, 'hf' => 1.4, 'slope' => 10],
            ]]]],
            // Trois cheminées (au milieu du pan, sur le faîtage, une grosse souche) et un chien-assis ; relevé bruité.
            ['name' => 'chimneys', 'noise' => 0.08, 'polygon' => self::rect(12, 9, 20), 'roofs' => [['kind' => 'gable2', 'L' => 12, 'W' => 9, 'slope' => 45, 'overhang' => 0.3, 'wall' => 3, 'angle' => 20,
                'chimneys' => [['x' => -4, 'y' => -2.5, 'w' => 0.6, 'd' => 0.9, 'top' => 6.45], ['x' => 1, 'y' => 0, 'w' => 0.8, 'd' => 0.6, 'top' => 8.1], ['x' => 4.5, 'y' => 2.2, 'w' => 1.2, 'd' => 1, 'top' => 6.6]],
                'dormers' => [['type' => 'reverse', 'x' => -1, 'side' => 1, 'wd' => 2.2, 'hf' => 1.3, 'slope' => 10]]]]],
            ['name' => 'noisy', 'noise' => 0.12, 'polygon' => self::rect(11, 8, -15), 'roofs' => [['kind' => 'gable2', 'L' => 11, 'W' => 8, 'slope' => 30, 'overhang' => 0.4, 'wall' => 3, 'angle' => -15]]],
            // Comme un vrai relevé : chaque case prend le plus haut de ses points (bords de façade adoucis), bas des pans
            // relevés de 25 cm (coyau), bruit.
            ['name' => 'dormers-real', 'sampling' => 'max', 'noise' => 0.06, 'polygon' => self::rect(12, 9, 20), 'roofs' => [['kind' => 'gable2', 'L' => 12, 'W' => 9, 'slope' => 45, 'overhang' => 0.3, 'wall' => 3, 'angle' => 20, 'coyau' => ['run' => 0.8, 'rise' => 0.25], 'dormers' => self::$dormers]]],
            ['name' => 'chimneys-real', 'sampling' => 'max', 'noise' => 0.08, 'polygon' => self::rect(12, 9, 20), 'roofs' => [['kind' => 'gable2', 'L' => 12, 'W' => 9, 'slope' => 45, 'overhang' => 0.3, 'wall' => 3, 'angle' => 20, 'coyau' => ['run' => 0.8, 'rise' => 0.25],
                'chimneys' => [['x' => -4, 'y' => -2.5, 'w' => 0.6, 'd' => 0.9, 'top' => 6.45], ['x' => 1, 'y' => 0, 'w' => 0.8, 'd' => 0.6, 'top' => 8.1], ['x' => 4.5, 'y' => 2.2, 'w' => 1.2, 'd' => 1, 'top' => 6.6]],
                'dormers' => [['type' => 'reverse', 'x' => -1, 'side' => 1, 'wd' => 2.2, 'hf' => 1.3, 'slope' => 10]]]]],
            ['name' => 'plain-real', 'sampling' => 'max', 'noise' => 0.08, 'polygon' => self::rect(11, 8, -15), 'roofs' => [['kind' => 'gable2', 'L' => 11, 'W' => 8, 'slope' => 40, 'overhang' => 0.4, 'wall' => 3, 'angle' => -15, 'coyau' => ['run' => 0.8, 'rise' => 0.25]]]],
            // Pans choisis : un des 2 pans, un long pan et une croupe, 2 pans de la maison en L.
            ['name' => 'gable2-one', 'polygon' => self::rect(12, 8, 25), 'choice' => ['panCompass' => ['nord-ouest']], 'roofs' => [['kind' => 'gable2', 'L' => 12, 'W' => 8, 'slope' => 35, 'overhang' => 0.4, 'wall' => 3, 'angle' => 25]]],
            ['name' => 'hip4-two', 'polygon' => self::rect(14, 9, -10), 'choice' => ['panCompass' => ['nord', 'ouest']], 'roofs' => [['kind' => 'hip4', 'L' => 14, 'W' => 9, 'slope' => 30, 'overhang' => 0.5, 'wall' => 2.8, 'angle' => -10]]],
            ['name' => 'lshape-two', 'polygon' => self::turn([[-6, 3.5], [-6, -3.5], [-1, -3.5], [-1, -9.5], [5, -9.5], [5, -3.5], [6, -3.5], [6, 3.5]], 20), 'choice' => ['panCompass' => ['nord', 'ouest']], 'roofs' => [
                ['kind' => 'gable2', 'L' => 12, 'W' => 7, 'slope' => 35, 'overhang' => 0.3, 'wall' => 3, 'angle' => 20],
                ['kind' => 'gable2', 'L' => 9.5, 'W' => 6, 'slope' => 35, 'overhang' => 0.3, 'wall' => 3, 'angle' => 110, 'cx' => self::turn([[2, -4.75]], 20)[0][0], 'cy' => self::turn([[2, -4.75]], 20)[0][1]],
            ]],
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

    /** @return array<string, array<string, mixed>> la lucarne trouvée de cette sorte (une seule) */
    private function dormerOfType(array $r, string $type): array
    {
        $found = array_values(array_filter($r['dormers'], fn ($d) => $d['type'] === $type));
        $this->assertCount(1, $found, $type);

        return $found[0];
    }

    public function test_dormers_and_reverse_dormers_are_found_in_the_laser_survey(): void
    {
        $r = $this->roof('dormers');

        // 5 lucarnes : au nord le chien-assis et une jacobine, au sud la rampante et deux à 2 pans (la capucine
        // peut être vue comme une jacobine) ; sortes et cotes à ± un point du relevé (50 cm).
        $this->assertCount(5, $r['dormers']);
        $this->assertStringContainsString('5 lucarnes repérées dans le relevé (en bleu-vert sur la photo)', implode(' ', $r['warnings']));
        $reverse = $this->dormerOfType($r, 'reverse');
        $this->assertSame('nord', $reverse['compass']);
        $this->assertEqualsWithDelta(1.8, $reverse['width'], 0.45);
        $this->assertEqualsWithDelta(1.3, $reverse['frontHeight'], 0.35);
        $this->assertEqualsWithDelta(1.07, $reverse['depth'], 0.4);
        $this->assertEqualsWithDelta(12, $reverse['slope'], 5);
        $shed = $this->dormerOfType($r, 'shed');
        $this->assertSame('sud', $shed['compass']);
        $this->assertEqualsWithDelta(1.8, $shed['width'], 0.45);
        $this->assertEqualsWithDelta(1.1, $shed['frontHeight'], 0.35);
        $this->assertEqualsWithDelta(1.5, $shed['depth'], 0.45);
        $this->assertEqualsWithDelta(15, $shed['slope'], 5);
        $twoPans = array_values(array_filter($r['dormers'], fn ($d) => in_array($d['type'], ['gable', 'hip'], true)));
        $this->assertCount(3, $twoPans);
        $this->assertSame(['nord', 'sud', 'sud'], collect($twoPans)->pluck('compass')->sort()->values()->all());
        foreach ($twoPans as $d) {
            $this->assertEqualsWithDelta(1.3, $d['width'], 0.45);
            $this->assertEqualsWithDelta(1.15, $d['frontHeight'], 0.35);
        }

        // Au métré : chaque lucarne par le modèle de lucarne, nommée comme sur la photo, et le toit sous elle retiré
        // des pans de toiture (1re ligne ajoutée).
        $labels = collect($r['rows']['surfaces'])->pluck('label');
        $this->assertSame(1, $labels->filter(fn ($l) => preg_match('/^L\d – Toit de chien-assis$/', $l))->count());
        $this->assertSame(1, $labels->filter(fn ($l) => preg_match('/^L\d – Toit de lucarne rampante$/', $l))->count());
        $this->assertCount(5, $r['rows']['openings']);
        foreach ($r['rows']['openings'] as $o) {
            $this->assertMatchesRegularExpression('/^Sous la lucarne L\d \(toit retiré\)$/', $o['label']);
            $this->assertSame(0, $o['surfaceRow']);
        }
        $this->assertSame([], $r['calc']['problems']);
        $this->assertSame(5, collect($r['rows']['lengths'])->filter(fn ($l) => str_ends_with($l['label'], ' – Solins des jouées'))->count());

        // Comme un vrai relevé (bords adoucis, bas des pans relevés) : les 5 aussi, dont le chien-assis au nord.
        $real = $this->roof('dormers-real');
        $this->assertCount(5, $real['dormers']);
        $this->assertSame('nord', $this->dormerOfType($real, 'reverse')['compass']);
        $this->assertSame(3, collect($real['dormers'])->where('compass', 'sud')->count());

        // Toit à 4 pans : une jacobine au sud, un chien-assis au nord.
        $hip = $this->roof('dormers-hip4');
        $this->assertSame('hip4', $hip['kind']);
        $this->assertCount(2, $hip['dormers']);
        $this->assertSame('nord', $this->dormerOfType($hip, 'reverse')['compass']);
        $this->assertEqualsWithDelta(1.4, $this->dormerOfType($hip, 'reverse')['frontHeight'], 0.35);
    }

    public function test_chimneys_noise_and_plain_roofs_make_no_false_dormer(): void
    {
        // Les cheminées ne sont pas des lucarnes (un mur derrière, un dessus plat) ; le chien-assis, si.
        $r = $this->roof('chimneys');
        $this->assertCount(1, $r['dormers']);
        $this->assertSame(['reverse', 'nord'], [$r['dormers'][0]['type'], $r['dormers'][0]['compass']]);

        $real = $this->roof('chimneys-real');
        $this->assertCount(1, $real['dormers']);
        $this->assertSame(['reverse', 'nord'], [$real['dormers'][0]['type'], $real['dormers'][0]['compass']]);

        foreach (['noisy', 'plain-real', 'gable2', 'hip4', 'flat', 'shed', 'terrace', 'lshape', 'halfhip', 'step', 'levels', 'sloped'] as $name) {
            $this->assertSame([], $this->roof($name)['dormers'], $name);
        }
    }

    public function test_chosen_pans_get_their_own_lines(): void
    {
        // 2 pans : un seul pan refait, avec tout son faîtage, son égout et ses deux rives.
        $one = $this->roof('gable2-one');
        $this->assertSame(['a', 'b'], array_column($one['panList'], 'key'));
        $this->assertSame(['nord-ouest', 'sud-est'], collect($one['panList'])->pluck('name')->sort()->values()->all());
        $roofs = array_values(array_filter($one['rows']['surfaces'], fn ($s) => $s['type'] === 'roof'));
        $this->assertSame(['Pan nord-ouest'], array_column($roofs, 'label'));
        $this->assertEqualsWithDelta(137.5 / 2, $one['calc']['by_surface']['roof'], 137.5 / 2 * 0.03);
        $this->assertEqualsWithDelta(12.8, $one['calc']['by_length']['ridge'], 0.3);
        $this->assertEqualsWithDelta(12.8, $one['calc']['by_length']['eaves'], 0.3);
        $this->assertEqualsWithDelta(21.5 / 2, $one['calc']['by_length']['verge'], 0.4);

        // 4 pans : le long pan nord et la croupe ouest ; 3 arêtiers (les leurs), un angle de gouttière entre eux.
        $two = $this->roof('hip4-two');
        $roofs = array_values(array_filter($two['rows']['surfaces'], fn ($s) => $s['type'] === 'roof'));
        $this->assertSame(['Pan nord', 'Pan ouest (croupe)'], array_column($roofs, 'label'));
        $this->assertEqualsWithDelta(173.2 / 2, $two['calc']['by_surface']['roof'], 173.2 / 2 * 0.04);
        $this->assertSame('3', collect($two['rows']['lengths'])->firstWhere('type', 'hip')['count']);
        $this->assertSame(['ends' => '2', 'corners' => '1'], $two['rows']['counts']);

        // Maison en L : pans nord et ouest ; les deux faîtages les touchent, une seule noue (celle du pan ouest).
        $ls = $this->roof('lshape-two');
        $roofs = array_values(array_filter($ls['rows']['surfaces'], fn ($s) => $s['type'] === 'roof'));
        $this->assertSame(['Pan nord', 'Pan ouest'], array_column($roofs, 'label'));
        $this->assertSame(['Faîtage 1 (relevé)', 'Faîtage 2 (relevé)', 'Noue (relevé)'], array_keys($this->lines($ls)));
        $this->assertLessThan(0.6 * $this->roof('lshape')['calc']['by_surface']['roof'], $ls['calc']['by_surface']['roof']);
        foreach ($ls['panList'] as $p) {
            $this->assertGreaterThan(0, $p['shapes']);
            $this->assertTrue($p['center']);
        }

        // Pan nord seul et ses lucarnes : le toit sous elles est retiré de ce pan (1re ligne).
        $north = $this->roof('dormers-north');
        $roofs = array_values(array_filter($north['rows']['surfaces'], fn ($s) => $s['type'] === 'roof' && ! preg_match('/^L\d/', $s['label'])));
        $this->assertSame(['Pan nord'], array_column($roofs, 'label'));
        $this->assertCount(2, $north['rows']['openings']);
        $this->assertSame([0, 0], array_column($north['rows']['openings'], 'surfaceRow'));
        $this->assertSame(1, collect($north['rows']['surfaces'])->filter(fn ($s) => str_ends_with($s['label'], 'Toit de chien-assis'))->count());
        $this->assertSame(0, collect($north['rows']['surfaces'])->filter(fn ($s) => str_ends_with($s['label'], 'Toit de lucarne rampante'))->count());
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
