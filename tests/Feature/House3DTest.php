<?php

namespace Tests\Feature;

use App\Services\MeasurementCalculator;
use App\Support\MaterialLibrary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * La maison en 3D (public/js/house3d-core.js) a le toit que compte le métré : mêmes surfaces de toiture
 * que les modèles de toiture, faces bien orientées et entièrement découpées en triangles.
 */
class House3DTest extends TestCase
{
    use RefreshDatabase;

    private function run3d(array $houses, array $openings = []): array
    {
        $node = (new ExecutableFinder)->find('node');
        if (! $node) {
            $this->markTestSkipped('Node.js absent : la maison 3D ne peut pas être vérifiée ici.');
        }
        $process = new Process([$node, base_path('tests/js/house3d-cli.js')]);
        $process->setInput(json_encode(['houses' => $houses, 'openings' => $openings]));
        $process->mustRun();

        return json_decode($process->getOutput(), true);
    }

    /** Surface de toiture du métré pour un modèle de toiture (calcul du téléphone puis du serveur). */
    private function metreRoof(array $template): float
    {
        $node = (new ExecutableFinder)->find('node');
        $process = new Process([$node, base_path('tests/js/measure-cli.js')]);
        $process->setInput(json_encode(['cases' => [], 'config' => app(MaterialLibrary::class)->calcConfig(), 'templates' => [$template]]));
        $process->mustRun();
        $t = json_decode($process->getOutput(), true)['templates'][0];
        $this->assertSame([], $t['problems']);

        return (float) app(MeasurementCalculator::class)->calculate(['surfaces' => $t['surfaces'], 'lengths' => $t['lengths'], 'counts' => $t['counts']])['by_surface']['roof'];
    }

    public function test_the_3d_roof_has_the_surface_counted_by_the_measurement(): void
    {
        $models = [
            ['kind' => 'gable2', 'length' => 10, 'width' => 8, 'slope' => 45, 'slopeUnit' => 'deg', 'overhang' => 0, 'wallHeight' => 2.5],
            ['kind' => 'gable2', 'length' => 11.4, 'width' => 8.6, 'slope' => 70, 'slopeUnit' => 'pct', 'overhang' => 0.4, 'wallHeight' => 5.6],
            ['kind' => 'hip4', 'length' => 8, 'width' => 12, 'slope' => 30, 'slopeUnit' => 'deg', 'overhang' => 0.5, 'wallHeight' => 3],
            ['kind' => 'hip4', 'length' => 9, 'width' => 9, 'slope' => 3.2, 'slopeUnit' => 'rise', 'overhang' => 0.3, 'wallHeight' => 3],
            ['kind' => 'shed', 'length' => 6, 'width' => 3, 'slope' => 1, 'slopeUnit' => 'rise', 'overhang' => 0, 'wallHeight' => 2],
            ['kind' => 'lshape', 'length' => 14, 'width' => 9, 'wingLength' => 6, 'wingWidth' => 7, 'slope' => 40, 'slopeUnit' => 'deg', 'overhang' => 0.4, 'wallHeight' => 3],
            ['kind' => 'mansard', 'length' => 12, 'width' => 9, 'slope' => 20, 'slopeUnit' => 'deg', 'overhang' => 0, 'wallHeight' => 3, 'brisisSlope' => 70, 'brisisHeight' => 2.4],
        ];
        $houses = $this->run3d($models)['houses'];

        foreach ($models as $i => $model) {
            $house = $houses[$i];
            $this->assertSame([], $house['problems'], $model['kind']);
            $this->assertSame(0, $house['bad'], $model['kind'].' : faces invalides');
            $this->assertSame(0, $house['cut'], $model['kind'].' : découpe en triangles incomplète');
            $this->assertTrue($house['upward'], $model['kind'].' : un pan regarde vers le sol');
            // Le métré arrondit chaque cote au centimètre : 0,2 % d'écart au plus.
            $metre = $this->metreRoof($model + ['brisisSlope' => '', 'brisisHeight' => '']);
            $this->assertEqualsWithDelta($metre, $house['roofArea'], max(0.06, $metre * 0.002), $model['kind'].' : surface de toiture');
            foreach (['toiture', 'facade', 'soubassement', 'menuiseries', 'vitre', 'zinguerie'] as $part) {
                $this->assertGreaterThan(0, $house['parts'][$part] ?? 0, $model['kind'].' : pas de '.$part);
            }
        }
        // Cotes lisibles, à la française.
        $this->assertContains('10,00 m', $houses[0]['cotes']);
        $this->assertContains('Murs 2,50 m', $houses[0]['cotes']);
        $this->assertContains('Pente 45°', $houses[0]['cotes']);
        $this->assertContains('Faîtage 6,50 m', $houses[0]['cotes']);   // 2,5 + 4 × tan 45°
        $this->assertContains('Aile 7,00 m', $houses[5]['cotes']);
        $this->assertContains('Brisis 2,40 m', $houses[6]['cotes']);
        // L'appentis s'appuie sur un mur existant, dessiné à part.
        $this->assertGreaterThan(0, $houses[4]['parts']['existant'] ?? 0);
    }

    public function test_missing_dimensions_are_asked_and_a_missing_wall_height_is_assumed(): void
    {
        $out = $this->run3d([
            ['kind' => 'gable2', 'length' => 10, 'width' => 0, 'slope' => 30],
            ['kind' => 'gable2', 'length' => 10, 'width' => 8, 'slope' => ''],
            ['kind' => 'lshape', 'length' => 12, 'width' => 8, 'slope' => 35],
            ['kind' => 'hip4', 'length' => 12, 'width' => 8, 'slope' => 30, 'wallHeight' => ''],
            ['kind' => 'flat', 'length' => '10,5', 'width' => '7', 'wallHeight' => '3'],
            ['kind' => 'gable2', 'length' => 12, 'width' => 9, 'slope' => 35, 'overhang' => 0.4, 'wallHeight' => 3, 'dormers' => ['count' => 2, 'width' => 1.3, 'frontHeight' => 1.3, 'slope' => 40], 'chimneys' => 1],
        ])['houses'];

        $this->assertSame(['Indiquez la longueur et la largeur de la maison.'], $out[0]['problems']);
        $this->assertSame(['Indiquez la pente du toit.'], $out[1]['problems']);
        $this->assertSame(['Indiquez la longueur et la largeur de l\'aile.'], $out[2]['problems']);
        $this->assertSame([], $out[3]['problems']);
        $this->assertSame(['Hauteur des murs supposée : 3 m (non indiquée dans le métré).'], $out[3]['notes']);
        $this->assertSame(3, $out[3]['wallHeight']);
        // Toit plat (mesure automatique) : la dalle, sans pente.
        $this->assertSame(73.5, $out[4]['roofArea']);
        $this->assertNotContains('Pente 0°', $out[4]['cotes']);
        // Lucarnes et cheminée : en plus du toit, sans faces invalides.
        $this->assertSame(0, $out[5]['bad']);
        $this->assertSame(0, $out[5]['cut']);
        $this->assertSame(6, $out[5]['parts']['toiture']);   // 2 pans + 2 lucarnes de 2 pans
    }

    public function test_the_openings_of_the_measurement_go_on_the_walls(): void
    {
        $out = $this->run3d([], [[
            ['type' => 'door', 'a' => 0.9, 'b' => 2.15, 'count' => 1, 'surface' => 'Façades (long pans)'],
            ['type' => 'window', 'a' => 1.2, 'b' => 1.35, 'count' => 3, 'surface' => 'Façades (long pans)'],
            ['type' => 'window', 'a' => 0.6, 'b' => 0.6, 'count' => 1, 'surface' => 'Pignons'],
            ['type' => 'garage', 'a' => 2.4, 'b' => 2, 'count' => 1, 'surface' => 'Façades (long pans)'],
            ['type' => 'chimney', 'count' => 1],
            ['type' => 'roof_window', 'a' => 0.78, 'b' => 0.98, 'count' => 2],
        ]])['openings'][0];

        $this->assertSame(1, $out['chimneys']);
        $this->assertSame('door', $out['openings']['front'][0]['type']);
        $this->assertSame('garage', $out['openings']['front'][1]['type']);
        $this->assertSame([['type' => 'window', 'w' => 0.6, 'h' => 0.6, 'count' => 1]], $out['openings']['left']);
        $this->assertSame(3, array_sum(array_column(array_merge($out['openings']['front'], $out['openings']['back']), 'count')) - 2);
    }
}
