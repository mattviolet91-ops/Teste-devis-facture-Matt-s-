<?php

namespace Tests\Feature;

use App\Services\MeasurementCalculator;
use App\Support\MaterialLibrary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Formes de toit avec débord et murs (appentis, toit en L, mansarde), et plaques sur mesure des pans en biais :
 * valeurs recalculées à la main, les mêmes au téléphone et sur le serveur.
 */
class MeasurementShapesTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{results: list<array<string, mixed>>, templates: list<array<string, mixed>>} */
    private function node(array $cases, array $templates): array
    {
        $node = (new ExecutableFinder)->find('node');
        if (! $node) {
            $this->markTestSkipped('Node.js absent : le calcul du téléphone ne peut pas être vérifié ici.');
        }
        $process = new Process([$node, base_path('tests/js/measure-cli.js')]);
        $process->setInput(json_encode(['cases' => $cases, 'config' => app(MaterialLibrary::class)->calcConfig(), 'templates' => $templates]));
        $process->mustRun();

        return json_decode($process->getOutput(), true);
    }

    private function template(array $params): array
    {
        return $this->node([], [$params + ['slopeUnit' => 'deg', 'overhang' => '0,3']])['templates'][0];
    }

    private function calculate(array $t): array
    {
        return app(MeasurementCalculator::class)->calculate(['surfaces' => $t['surfaces'], 'lengths' => $t['lengths'], 'counts' => $t['counts']]);
    }

    /** Surfaces du modèle : [libellé => surface totale]. */
    private function areas(array $t, array $r): array
    {
        return array_combine(array_column($t['surfaces'], 'label'), array_column($r['surfaces'], 'area'));
    }

    public function test_a_lean_to_overhangs_only_at_the_bottom(): void
    {
        // 6 × 3 m, débord 0,3 m, 15°, murs de 2,4 m : le haut est contre un mur, le débord n'est qu'en bas.
        $t = $this->template(['kind' => 'shed', 'length' => '6', 'width' => '3', 'slope' => '15', 'wallHeight' => '2,4']);
        $r = $this->calculate($t);
        $this->assertEqualsWithDelta(6.6 * 3.3 / cos(deg2rad(15)), $r['by_surface']['roof'], 0.02);
        $this->assertEqualsWithDelta(2 * 3.3 / cos(deg2rad(15)), $r['by_length']['verge'], 0.02);
        $this->assertSame(6.6, $r['by_length']['eaves']);
        $this->assertSame(6.6, $r['by_length']['flashing']);
        $this->assertEqualsWithDelta(6 * 2.4 + 2 * 3 * (2.4 + 2.4 + 3 * tan(deg2rad(15))) / 2, $r['by_surface']['wall'], 0.05);
    }

    public function test_an_l_shaped_house_has_no_wall_where_the_wing_meets_it(): void
    {
        // Corps 12 × 8 m, aile 5 × 6 m, débord 0,3 m, 35°, murs de 3 m.
        $house = ['kind' => 'lshape', 'length' => '12', 'width' => '8', 'wingLength' => '5', 'wingWidth' => '6', 'slope' => '35', 'wallHeight' => '3'];
        $t = $this->template($house);
        $r = $this->calculate($t);
        $areas = $this->areas($t, $r);
        $this->assertSame(36.0, $areas['Façade du corps principal']);
        $this->assertSame(18.0, $areas['Façade du corps principal, côté aile']);   // (12 − 6) × 3
        $this->assertSame(84.0, $r['by_surface']['wall']);                         // + 2 côtés de l'aile, 5 × 3
        $gable = fn (float $w) => $w * 3 + $w * $w / 4 * tan(deg2rad(35));
        $this->assertEqualsWithDelta(2 * $gable(8) + $gable(6), $r['by_surface']['gable'], 0.05);

        $wide = $this->template(['wingWidth' => '9'] + $house);
        $this->assertSame(['L\'aile est plus large que le corps principal : inversez les deux (le corps principal est la partie la plus large).'], $wide['problems']);
        $long = $this->template(['length' => '8', 'width' => '8', 'wingWidth' => '8,5'] + $house);
        $this->assertNotEmpty($long['problems']);
    }

    public function test_a_mansard_starts_at_the_cornice_and_has_its_gables(): void
    {
        // 12 × 9 m, corniche de 0,3 m, murs de 3 m, brisis à 70° sur 2,4 m, terrasson à 20°.
        $house = ['kind' => 'mansard', 'length' => '12', 'width' => '9', 'slope' => '20', 'brisisSlope' => '70', 'brisisHeight' => '2,4', 'wallHeight' => '3'];
        $t = $this->template($house);
        $r = $this->calculate($t);
        $run = 2.4 / tan(deg2rad(70));       // avancée du brisis : 0,874 m
        $top = 4.8 - $run;                   // demi-largeur du terrasson : 3,926 m
        $this->assertEqualsWithDelta(2 * 12.6 * ($run / cos(deg2rad(70)) + $top / cos(deg2rad(20))), $r['by_surface']['roof'], 0.2);
        $this->assertEqualsWithDelta(4 * ($run / cos(deg2rad(70)) + $top / cos(deg2rad(20))), $r['by_length']['verge'], 0.03);
        $this->assertSame(72.0, $r['by_surface']['wall']);
        // Pignon : droit jusqu'où le brisis passe à l'aplomb du mur, puis en biais, puis la pointe.
        $straight = 0.3 * tan(deg2rad(70));
        $gable = 9 * (3 + $straight) + (9 + 2 * $top) / 2 * (2.4 - $straight) + $top * $top * tan(deg2rad(20));
        $this->assertEqualsWithDelta(2 * $gable, $r['by_surface']['gable'], 0.15);
        $this->assertSame(['Pignons, partie droite', 'Pignons, entre les brisis', 'Pignons, pointe'], array_values(array_filter(array_column($t['surfaces'], 'label'), fn ($l) => str_starts_with($l, 'Pignons'))));

        // Pente donnée par la hauteur du faîtage au-dessus des murs : brisis compris (2,4 + 1,43 = 3,83 m → 20°).
        $byHeight = $this->template(['slope' => '3,83', 'slopeUnit' => 'rise'] + $house);
        $this->assertEqualsWithDelta($r['by_surface']['roof'], $this->calculate($byHeight)['by_surface']['roof'], 0.1);
        $low = $this->template(['slope' => '2,2', 'slopeUnit' => 'rise'] + $house);
        $this->assertSame(['La hauteur du faîtage doit dépasser celle du brisis.'], $low['problems']);
    }

    public function test_metal_sheets_get_shorter_along_the_hips(): void
    {
        // 4 pans, 12 × 9 m, 35°, sans débord : 131,84 m² de toit. Une plaque de 1 m par bande, à la longueur du pan à cet
        // endroit : 152,92 m² de tôle (avant : 231 m², toutes à la longueur du plus grand rampant).
        $t = $this->template(['kind' => 'hip4', 'length' => '12', 'width' => '9', 'slope' => '35', 'overhang' => '', 'wallHeight' => '']);
        $case = fn (array $surfaces) => ['margin' => '10', 'surfaces' => $surfaces, 'materials' => [['key' => 'bac_acier']]];
        $cases = [
            $case($t['surfaces']),
            // Rectangle (2 pans) : autant de plaques que de mètres de large, arrondi au-dessus, toutes au rampant.
            $case([['type' => 'roof', 'shape' => 'rect', 'a' => '12,6', 'h' => '4,3', 'slope' => '35', 'slope_unit' => 'deg', 'count' => '2']]),
            // Triangle et trapèze dont la partie plate tombe juste sur un joint, et pan très étroit.
            $case([['type' => 'roof', 'shape' => 'triangle', 'a' => '4', 'h' => '3', 'count' => '1'], ['type' => 'roof', 'shape' => 'trapeze', 'a' => '10', 'b' => '4', 'h' => '3', 'count' => '1']]),
            $case([['type' => 'roof', 'shape' => 'triangle', 'a' => '0,6', 'h' => '2', 'count' => '3']]),
            // Tour ronde de 4 m, débord 0,3 m, 50° : un cône, écrit comme un triangle de 14,45 m de base.
            $case($this->template(['kind' => 'tower', 'length' => '4', 'slope' => '50'])['surfaces']),
        ];
        $phone = $this->node($cases, [])['results'];
        $sheets = [];
        foreach ($cases as $i => $c) {
            $server = app(MeasurementCalculator::class)->calculate($c)['materials'][0];
            $sheets[$i] = array_map(fn ($s) => [$s['count'], (float) $s['length']], $server['sheets']);
            $this->assertSame($sheets[$i], array_map(fn ($s) => [$s['count'], (float) $s['length']], $phone[$i]['materials'][0]['sheets']), "Cas $i : le téléphone et le serveur ne comptent pas les mêmes plaques.");
            $this->assertSame((float) $server['quantity'], (float) $phone[$i]['materials'][0]['quantity']);
            $quantity[$i] = (float) $server['quantity'];
        }
        $this->assertSame(152.92, $quantity[0]);
        $this->assertSame([[10, 5.5], [8, 4.89], [8, 3.67], [8, 2.45], [8, 1.23]], $sheets[0]);
        $this->assertSame([[26, 5.25]], $sheets[1]);
        // Triangle de 4 m : 3 + 3 + 1,5 + 1,5. Trapèze de 10 m (4 m de plat) : 4 × 3, puis 2 × 3, 2 × 2, 2 × 1.
        $this->assertSame([[8, 3.0], [2, 2.0], [2, 1.5], [2, 1.0]], $sheets[2]);
        $this->assertSame([[3, 2.0]], $sheets[3]);
        // Cône : 15 plaques, toutes jusqu'au sommet (2,3 m ÷ cos 50°).
        $this->assertSame([[15, 3.58]], $sheets[4]);
    }
}
