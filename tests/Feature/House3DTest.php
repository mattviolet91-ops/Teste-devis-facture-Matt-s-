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

    private function run3d(array $houses, array $openings = [], array $extra = []): array
    {
        $node = (new ExecutableFinder)->find('node');
        if (! $node) {
            $this->markTestSkipped('Node.js absent : la maison 3D ne peut pas être vérifiée ici.');
        }
        $process = new Process([$node, base_path('tests/js/house3d-cli.js')]);
        $process->setInput(json_encode(['houses' => $houses, 'openings' => $openings] + $extra));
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
            ['kind' => 'hip3', 'length' => 12, 'width' => 8, 'slope' => 35, 'slopeUnit' => 'deg', 'overhang' => 0.4, 'wallHeight' => 3],
            ['kind' => 'hip3', 'length' => 7, 'width' => 11, 'slope' => 2.5, 'slopeUnit' => 'rise', 'overhang' => 0.3, 'wallHeight' => 2.8],
            // Mansarde avec un débord (le brisis part de la corniche), et pente donnée par la hauteur du faîtage ; auvent avec un débord.
            ['kind' => 'mansard', 'length' => 12, 'width' => 9, 'slope' => 25, 'slopeUnit' => 'deg', 'overhang' => 0.3, 'wallHeight' => 5.6, 'brisisSlope' => 70, 'brisisHeight' => 2.5],
            ['kind' => 'mansard', 'length' => 11, 'width' => 8.5, 'slope' => 4.1, 'slopeUnit' => 'rise', 'overhang' => 0.3, 'wallHeight' => 3, 'brisisSlope' => 72, 'brisisHeight' => 2.4],
            ['kind' => 'shed', 'length' => 7, 'width' => 4, 'slope' => 15, 'slopeUnit' => 'deg', 'overhang' => 0.5, 'wallHeight' => 2.4],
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

    public function test_the_detailed_drawing_covers_the_same_roof_with_every_covering(): void
    {
        $base = ['length' => 12, 'width' => 9, 'slope' => 40, 'slopeUnit' => 'deg', 'overhang' => 0.4, 'wallHeight' => 3];
        $houses = [
            ['kind' => 'gable2', 'covering' => 'mecanique'] + $base,
            ['kind' => 'gable2', 'covering' => 'canal', 'overhang' => 0] + $base,
            ['kind' => 'hip3', 'covering' => 'plate'] + $base,
            ['kind' => 'hip4', 'covering' => 'ardoise'] + $base,
            ['kind' => 'shed', 'covering' => 'bac_acier', 'slope' => 8, 'width' => 5] + $base,
            ['kind' => 'mansard', 'covering' => 'zinc', 'slope' => 20, 'brisisSlope' => 70, 'brisisHeight' => 2.5] + $base,
            ['kind' => 'hip4', 'covering' => 'shingle', 'length' => 9] + $base,
            ['kind' => 'lshape', 'covering' => 'canal', 'length' => 14, 'wingLength' => 6, 'wingWidth' => 6] + $base,
            // Tout à la fois : lucarnes, cheminées, sorties et fenêtres de toit ; puis un toit plat et une couverture inconnue.
            ['kind' => 'gable2', 'covering' => 'mecanique', 'chimneys' => 2, 'vents' => 3, 'roofWindows' => [['w' => 0.78, 'h' => 1.18, 'count' => 3]],
                'dormers' => [['type' => 'gable', 'count' => 2, 'width' => 1.3, 'frontHeight' => 1.2, 'slope' => 40], ['type' => 'reverse', 'side' => 'back', 'count' => 2, 'width' => 1.4, 'frontHeight' => 1.2, 'slope' => 10]]] + $base,
            ['kind' => 'flat', 'covering' => 'zinc'] + $base,
            ['kind' => 'gable2', 'covering' => 'chaume'] + $base,
        ];
        $out = $this->run3d($houses)['houses'];

        foreach ($out as $i => $house) {
            $name = "Maison $i ({$house['kind']})";
            $this->assertSame([], $house['problems'], $name);
            $this->assertSame([0, 0], [$house['detail']['bad'], $house['detail']['away']], $name.' : points invalides ou loin de la maison');
            // Assez léger pour un téléphone.
            $this->assertLessThan(15000, $house['detail']['triangles'], $name);
            foreach (['toiture', 'facade', 'soubassement', 'menuiseries', 'vitre', 'zinguerie', 'sol'] as $part) {
                $this->assertContains($part, $house['detail']['parts'], $name.' : pas de '.$part);
            }
        }
        // Le dessus du toit dessiné est celui du métré.
        foreach ([0, 1, 2, 3, 4, 5, 6] as $i) {
            $this->assertEqualsWithDelta($out[$i]['roofArea'], $out[$i]['detail']['top'], 0.02, "Maison $i : surface dessinée");
        }
        // Toit en L : les tuiles s'arrêtent à 9 cm du fond des deux noues, où le zinc se voit.
        $gap = $out[7]['roofArea'] - $out[7]['detail']['top'];
        $this->assertGreaterThan(0.5, $gap);
        $this->assertLessThan(3, $gap);
        $this->assertSame('mecanique', $out[10]['detail']['covering']);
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

    public function test_dormers_of_every_kind_are_drawn_on_their_roof_side(): void
    {
        $g = fn (string $type, string $side = 'front', int $count = 1) => ['type' => $type, 'side' => $side, 'count' => $count,
            'width' => 1.4, 'frontHeight' => 1.3, 'slope' => in_array($type, ['shed', 'reverse'], true) ? 12 : 45];
        $plain = ['kind' => 'gable2', 'length' => 13, 'width' => 9, 'slope' => 45, 'overhang' => 0.4, 'wallHeight' => 3];
        $out = $this->run3d([
            $plain + ['dormers' => [$g('gable'), $g('hip'), $g('shed'), $g('reverse', 'back')]],
            ['kind' => 'mansard', 'length' => 12, 'width' => 9, 'slope' => 30, 'brisisSlope' => 70, 'brisisHeight' => 2.6, 'wallHeight' => 3,
                'dormers' => [$g('gable', 'front', 3), ['type' => 'hip', 'side' => 'back', 'count' => 2, 'width' => 1.2, 'frontHeight' => 2.2, 'slope' => 45]]],
            ['kind' => 'hip4', 'length' => 12, 'width' => 9, 'slope' => 40, 'wallHeight' => 3, 'dormers' => [$g('reverse', 'front', 2), $g('gable', 'back', 2)]],
            ['kind' => 'lshape', 'length' => 12, 'width' => 8, 'wingLength' => 5, 'wingWidth' => 5, 'slope' => 40, 'wallHeight' => 3, 'dormers' => [$g('shed', 'back', 2)]],
            ['kind' => 'shed', 'length' => 8, 'width' => 5, 'slope' => 25, 'wallHeight' => 2.6, 'dormers' => [$g('shed', 'back', 2)]],
            ['kind' => 'flat', 'length' => 10, 'width' => 8, 'wallHeight' => 3, 'dormers' => [$g('gable')]],
            ['kind' => 'gable2', 'length' => 4, 'width' => 8, 'slope' => 45, 'wallHeight' => 3, 'dormers' => [$g('gable', 'front', 6)]],
            $plain + ['dormers' => [['type' => 'shed', 'count' => 1, 'width' => 1.4, 'frontHeight' => 1.2, 'slope' => 50]]],
            $plain,
            ['kind' => 'hip3', 'length' => 12, 'width' => 9, 'slope' => 40, 'wallHeight' => 3, 'dormers' => [$g('gable', 'front', 3), $g('reverse', 'back', 3)]],
        ])['houses'];

        foreach ($out as $i => $house) {
            $this->assertSame([], $house['problems'], "Maison $i");
            $this->assertSame(0, $house['bad'], "Maison $i : faces invalides");
            $this->assertSame(0, $house['cut'], "Maison $i : découpe en triangles");
            $this->assertTrue($house['upward'], "Maison $i : toits vers le ciel");
        }
        // 2 pans : les 4 sortes (2 pans, croupe, rampante, chien-assis à l'arrière) ; 2 + 2 + 3 + 1 + 1 pans de toit.
        $this->assertSame(4, $out[0]['dormers']);
        $this->assertSame(9, $out[0]['parts']['toiture']);
        // Les lucarnes ne changent pas la surface du toit principal (celle du métré).
        $this->assertSame($out[8]['roofArea'], $out[0]['roofArea']);
        // Mansarde (dans le brisis, et jusqu'au terrasson à l'arrière), 4 pans, toit en L (à côté de l'aile), appentis (à l'avant).
        $this->assertSame(5, $out[1]['dormers']);
        $this->assertSame(4, $out[2]['dormers']);
        // 3 pans : 3 lucarnes devant et 3 derrière, hors de la croupe (un seul arêtier par pan).
        $this->assertSame(6, $out[9]['dormers']);
        $this->assertSame(2, $out[3]['dormers']);
        $this->assertSame(2, $out[4]['dormers']);
        $this->assertSame(0, $out[5]['dormers']);
        $this->assertContains('Pas de lucarne sur un toit plat.', $out[5]['notes']);
        // Trop de lucarnes pour la place : celles qui tiennent, et un mot.
        $this->assertSame(3, $out[6]['dormers']);
        $this->assertContains('Pan avant : 3 lucarnes dessinées sur 6 (pas assez de place).', $out[6]['notes']);
        // Rampante plus pentue que le toit : dessinée moins pentue, et un mot.
        $this->assertSame(1, $out[7]['dormers']);
        $this->assertContains('Lucarne rampante : sa pente doit être plus faible que celle du toit ; dessinée à 27°.', $out[7]['notes']);
    }

    public function test_dormers_fit_between_the_hips_of_a_hipped_roof(): void
    {
        $g = fn (int $count, string $type = 'gable', string $side = 'front') => ['type' => $type, 'side' => $side, 'count' => $count,
            'width' => $type === 'reverse' ? 1.5 : 1.2, 'frontHeight' => 1.2, 'slope' => $type === 'reverse' ? 10 : 45];
        $house = fn (string $kind, float $l, float $w, float $slope, array $dormers) => ['kind' => $kind, 'length' => $l, 'width' => $w,
            'slope' => $slope, 'overhang' => 0.3, 'wallHeight' => 3, 'dormers' => $dormers];
        $out = $this->run3d([
            $house('hip4', 10, 8, 40, [$g(5)]),
            $house('hip4', 8, 7, 35, [$g(3)]),
            $house('hip4', 7, 6, 35, [$g(4)]),
            $house('hip4', 14, 10, 40, [$g(5)]),
            $house('hip3', 9, 8, 40, [$g(5)]),
            $house('hip4', 12, 9, 40, [$g(3), $g(3, 'reverse', 'back')]),
        ])['houses'];

        foreach ($out as $i => $h) {
            $this->assertSame([0, 0, true], [$h['bad'], $h['cut'], $h['upward']], "Maison $i");
            // Aucune lucarne ne passe sur un arêtier (25 cm au moins).
            $this->assertGreaterThanOrEqual(0.24, $h['hipGap'], "Maison $i : lucarne trop près d'un arêtier");
        }
        // 10 × 8 m à 40° : les 5 lucarnes (avant : 3), un peu plus étroites ; 8 × 7 m : les 3 (avant : aucune).
        $this->assertSame(5, $out[0]['dormers']);
        $this->assertContains('Pan avant : lucarnes dessinées un peu plus étroites, pour tenir entre les arêtiers.', $out[0]['notes']);
        $this->assertSame(3, $out[1]['dormers']);
        // Vraiment trop petit : celles qui tiennent, et un mot.
        $this->assertSame(2, $out[2]['dormers']);
        $this->assertContains('Pan avant : 2 lucarnes dessinées sur 4 (pas assez de place entre les arêtiers).', $out[2]['notes']);
        // Assez de place : à leur largeur, sans mot.
        $this->assertSame(5, $out[3]['dormers']);
        $this->assertSame([], $out[3]['notes']);
        $this->assertSame(5, $out[4]['dormers']);
        $this->assertSame(6, $out[5]['dormers']);
    }

    public function test_dormers_of_an_old_measurement_are_found_in_its_lines(): void
    {
        $out = $this->run3d([], [], [
            'dormerRows' => [[
                ['type' => 'roof', 'shape' => 'rect', 'label' => 'Pans de toiture', 'a' => '12,8', 'h' => '4,9', 'slope' => '45', 'count' => '2'],
                ['type' => 'roof', 'shape' => 'rect', 'label' => 'Toit de lucarne', 'a' => '2', 'h' => '0,75', 'slope' => '45', 'slope_unit' => 'deg', 'count' => '4'],
                ['type' => 'wall', 'shape' => 'triangle', 'label' => 'Jouées de lucarne', 'a' => '2', 'h' => '1,2', 'count' => '4'],
                ['type' => 'wall', 'shape' => 'gable', 'label' => 'Façade de lucarne', 'a' => '1,5', 'h' => '1,2', 'h2' => '1,95', 'count' => '2'],
                ['type' => 'roof', 'shape' => 'rect', 'label' => 'Toit de chien-assis', 'a' => '1,6', 'h' => '2', 'slope' => '18', 'slope_unit' => 'pct', 'count' => '1'],
                ['type' => 'wall', 'shape' => 'triangle', 'label' => 'Jouées de chien-assis', 'a' => '2', 'h' => '1,3', 'count' => '2'],
                ['type' => 'wall', 'shape' => 'rect', 'label' => 'Façade de chien-assis', 'a' => '1,6', 'h' => '1,3', 'count' => '1'],
            ]],
            'dormerGroups' => [
                ['count' => 2, 'width' => 1.3, 'frontHeight' => 1.2, 'slope' => 45],
                [['type' => 'shed', 'side' => 'back', 'count' => 9, 'width' => 1.5, 'depth' => 2, 'frontHeight' => 1, 'slope' => 0.5, 'slopeUnit' => 'rise'], ['type' => 'x', 'count' => 0]],
            ],
        ]);

        $this->assertSame([
            ['type' => 'gable', 'side' => 'front', 'count' => 2, 'width' => 1.5, 'frontHeight' => 1.2, 'slope' => 45, 'slopeUnit' => 'deg'],
            ['type' => 'reverse', 'side' => 'front', 'count' => 1, 'width' => 1.6, 'frontHeight' => 1.3, 'slope' => 10.2, 'slopeUnit' => 'deg'],
        ], $out['dormersFrom'][0]);
        // Ancien format (un seul groupe) et pente en hauteur : lus en degrés, nombre borné.
        $this->assertSame('gable', $out['dormerGroups'][0][0]['type']);
        $this->assertSame(2, $out['dormerGroups'][0][0]['count']);
        $this->assertSame(['shed', 'back', 6, 14], [$out['dormerGroups'][1][0]['type'], $out['dormerGroups'][1][0]['side'], $out['dormerGroups'][1][0]['count'], $out['dormerGroups'][1][0]['slope']]);
        $this->assertSame(['gable', 1], [$out['dormerGroups'][1][1]['type'], $out['dormerGroups'][1][1]['count']]);
    }

    public function test_roof_windows_vents_and_chimneys_are_drawn_on_the_roof(): void
    {
        $windows = [['w' => 0.78, 'h' => 0.98, 'count' => 3], ['w' => 1.14, 'h' => 1.18, 'count' => 1]];
        $out = $this->run3d([
            ['kind' => 'gable2', 'length' => 12, 'width' => 9, 'slope' => 45, 'overhang' => 0.4, 'wallHeight' => 3, 'chimneys' => 1, 'vents' => 2,
                'roofWindows' => $windows, 'dormers' => [['type' => 'gable', 'count' => 2, 'width' => 1.3, 'frontHeight' => 1.3, 'slope' => 45]]],
            ['kind' => 'mansard', 'length' => 12, 'width' => 9, 'slope' => 30, 'brisisSlope' => 70, 'brisisHeight' => 2.6, 'wallHeight' => 3, 'chimneys' => 1,
                'roofWindows' => [['w' => 0.78, 'h' => 0.98, 'count' => 2]]],
            ['kind' => 'hip4', 'length' => 12, 'width' => 9, 'slope' => 40, 'wallHeight' => 3, 'roofWindows' => [['w' => 0.78, 'h' => 0.98, 'count' => 4]], 'vents' => 1],
            ['kind' => 'gable2', 'length' => 4, 'width' => 4, 'slope' => 45, 'wallHeight' => 3, 'roofWindows' => [['w' => 1.4, 'h' => 1.6, 'count' => 6]]],
            ['kind' => 'gable2', 'length' => 12, 'width' => 9, 'slope' => 45, 'overhang' => 0.4, 'wallHeight' => 3],
        ], [[
            ['type' => 'roof_window', 'a' => 78, 'b' => 98, 'count' => 2, 'surface' => '1'],
            ['type' => 'vent', 'count' => 1],
            ['type' => '', 'label' => 'Sous les lucarnes (toit retiré)', 'a' => '1,5', 'b' => '3,06', 'count' => 2, 'surface' => '1'],
        ]])['houses'] ?? null;
        $this->assertNotNull($out);

        foreach ($out as $i => $house) {
            $this->assertSame([], $house['problems'], "Maison $i");
            $this->assertSame(0, $house['bad'], "Maison $i : faces invalides");
            $this->assertSame(0, $house['cut'], "Maison $i : découpe en triangles");
        }
        $this->assertSame([4, 1, 2, 2], [$out[0]['roofWindows'], $out[0]['chimneys'], $out[0]['vents'], $out[0]['dormers']]);
        // Mansarde : la cheminée (dans le terrasson) et les fenêtres de toit.
        $this->assertSame([2, 1], [$out[1]['roofWindows'], $out[1]['chimneys']]);
        $this->assertSame([4, 1], [$out[2]['roofWindows'], $out[2]['vents']]);
        // Petit toit : celles qui tiennent, et un mot.
        $this->assertLessThan(6, $out[3]['roofWindows']);
        $this->assertStringStartsWith('Fenêtres de toit : ', implode(' ', $out[3]['notes']));
        // Fenêtres de toit, sorties et cheminées : hors surface du toit.
        $this->assertSame($out[4]['roofArea'], $out[0]['roofArea']);
    }

    public function test_roof_windows_and_vents_come_from_the_measurement_lines(): void
    {
        $out = $this->run3d([], [[
            ['type' => 'roof_window', 'a' => 78, 'b' => 98, 'count' => 2, 'surface' => '1'],
            ['type' => 'vent', 'count' => 3],
            ['type' => '', 'label' => 'Sous les lucarnes (toit retiré)', 'a' => '1,5', 'b' => '3,06', 'count' => 2, 'surface' => '1'],
            ['type' => '', 'label' => 'Fenêtre', 'a' => 120, 'b' => 135, 'count' => 1, 'surface' => '2'],
        ]])['openings'][0];

        $this->assertSame([['w' => 0.78, 'h' => 0.98, 'count' => 2]], $out['roofWindows']);
        $this->assertSame(3, $out['vents']);
        // Le dessous des lucarnes n'est pas une fenêtre de mur.
        $this->assertSame(1, array_sum(array_column(array_merge(...array_values($out['openings'])), 'count')));
    }

    public function test_the_covering_of_the_measurement_comes_from_its_materials(): void
    {
        $library = app(MaterialLibrary::class);
        $library->saveCustom(['perso_1' => ['name' => 'Zinc naturel joint debout', 'category' => 'couverture', 'rule' => 'per', 'base' => 'surface:roof', 'unit' => 'm²']]);
        $map = $library->coverings3d();
        $this->assertSame('ardoise', $map['ardoise']);
        $this->assertSame('zinc', $map['perso_1']);
        $this->assertArrayNotHasKey('tuiles_rive', $map, 'Les tuiles de rive ne sont pas une couverture.');

        $this->assertSame('ardoise', $library->coveringOf(['materials' => [['key' => 'ecran'], ['key' => 'ardoise']]]));
        // Une couverture en option passe après celle du devis.
        $this->assertSame('bac_acier', $library->coveringOf(['materials' => [['key' => 'tuile_canal', 'option' => '1'], ['key' => 'bac_acier']]]));
        $this->assertSame('canal', $library->coveringOf(['materials' => [['key' => 'tuile_canal', 'option' => '1']]]));
        $this->assertSame('zinc', $library->coveringOf(['materials' => [['key' => 'perso_1']]]));
        $this->assertNull($library->coveringOf(['materials' => [['key' => 'ecran']]]));
        $this->assertNull($library->coveringOf([]));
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
