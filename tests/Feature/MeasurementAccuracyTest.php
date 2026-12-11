<?php

namespace Tests\Feature;

use App\Models\Measurement;
use App\Services\MeasurementCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Quantités comptées d'après la tuile choisie, et matériaux cochés sans mesure signalés. */
class MeasurementAccuracyTest extends TestCase
{
    use RefreshDatabase;

    /** Maison 12 × 8 m, débord 0,30 m, 35° : deux pans de 12,60 × 4,30 m mesurés au sol. */
    private function roof(array $materials, array $extra = []): array
    {
        return app(MeasurementCalculator::class)->calculate($extra + [
            'margin' => '10',
            'surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '12,6', 'h' => '4,3', 'slope' => '35', 'slope_unit' => 'deg', 'count' => '2']],
            'lengths' => [['type' => 'ridge', 'length' => '12,6'], ['type' => 'eaves', 'length' => '12,6', 'count' => '2'], ['type' => 'verge', 'length' => '5,25', 'count' => '4']],
            'materials' => $materials,
        ]);
    }

    private function find(array $result, string $key): array
    {
        return collect($result['materials'])->firstWhere('key', $key);
    }

    public function test_battens_and_verge_tiles_follow_the_pureau_of_the_chosen_tiles(): void
    {
        // Rampant 5,25 m ÷ pureau 40 cm = 14 rangs ; 15 lignes de liteaux de 12,60 m par pan.
        $r = $this->roof([['key' => 'tuile_meca_gm'], ['key' => 'liteaux'], ['key' => 'tuiles_rive']]);
        $this->assertSame(1571.0, $this->find($r, 'tuile_meca_gm')['quantity']);
        $battens = $this->find($r, 'liteaux');
        $this->assertSame(415.8, $battens['quantity']);          // 2 × 15 × 12,60 = 378 ml + 10 %
        $this->assertSame(104, $battens['packs']);
        $this->assertSame('battens', $battens['follows']);
        $this->assertStringContainsString('un liteau par rang (Tuiles mécaniques grand moule, pureau 40 cm) : 30 lignes, 378 ml', $battens['detail']);
        $verge = $this->find($r, 'tuiles_rive');
        $this->assertSame(58.0, $verge['quantity']);             // 21 ml ÷ 0,40 + 10 %
        $this->assertSame('verge', $verge['follows']);

        // Tuiles plates (pureau 10 cm) : bien plus de liteaux.
        $flat = $this->find($this->roof([['key' => 'tuile_plate'], ['key' => 'liteaux']]), 'liteaux');
        $this->assertSame(1496.88, $flat['quantity']);           // 2 × 54 lignes × 12,60 m + 10 %

        // Sans tuile comptée rang par rang : valeurs par m² et par ml, comme avant.
        $r = $this->roof([['key' => 'bac_acier'], ['key' => 'liteaux'], ['key' => 'tuiles_rive']]);
        $this->assertSame(436.53, $this->find($r, 'liteaux')['quantity']);   // 132,28 m² × 3 ml + 10 %
        $this->assertNull($this->find($r, 'liteaux')['follows']);
        $this->assertSame(70.0, $this->find($r, 'tuiles_rive')['quantity']); // 21 ml × 3 + 10 %

        // Tuile en option : une tuile ferme passe devant pour les liteaux.
        $r = $this->roof([['key' => 'tuile_plate', 'option' => '1'], ['key' => 'tuile_meca_gm'], ['key' => 'liteaux']]);
        $this->assertSame(415.8, $this->find($r, 'liteaux')['quantity']);
    }

    public function test_slate_hooks_match_the_number_of_slates(): void
    {
        $r = $this->roof([['key' => 'ardoise'], ['key' => 'crochets_ardoise']]);
        $this->assertSame(5615.0, $this->find($r, 'ardoise')['quantity']);   // 2 × 44 rangs × 58 ardoises + 10 %
        $hooks = $this->find($r, 'crochets_ardoise');
        $this->assertSame(5615.0, $hooks['quantity']);
        $this->assertSame(6, $hooks['packs']);
        // Sans ardoise choisie : 38 crochets par m².
        $this->assertSame(5530.0, $this->find($this->roof([['key' => 'crochets_ardoise']]), 'crochets_ardoise')['quantity']);
    }

    public function test_checked_materials_without_measures_are_pointed_out(): void
    {
        $r = $this->roof([['key' => 'gouttiere'], ['key' => 'descente'], ['key' => 'naissances'], ['key' => 'peinture_facade']]);
        $this->assertSame([
            '« Tuyau de descente » : quantité 0, aucune longueur « Descente » saisie.',
            '« Naissances (une par descente) » : quantité 0, aucune pièce comptée (descentes).',
            '« Peinture de façade » : quantité 0, aucune surface « Mur / façade » ou « Pignon » saisie.',
        ], $r['notes']);
        // Rien de mesuré du tout : pas de message (le métré commence).
        $this->assertSame([], app(MeasurementCalculator::class)->calculate(['materials' => [['key' => 'descente']]])['notes']);
    }

    public function test_the_measurement_page_shows_the_notes(): void
    {
        $this->actingAs($this->admin());
        $this->post(route('measurements.store'), [
            'title' => 'Essai', 'margin' => '10',
            'surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '10', 'h' => '5', 'count' => '1']],
            'materials' => ['descente' => ['key' => 'descente', 'on' => '1']],
        ])->assertSessionHasNoErrors();
        $measurement = Measurement::query()->latest('id')->firstOrFail();
        $this->get(route('measurements.show', $measurement))->assertOk()
            ->assertSee('« Tuyau de descente » : quantité 0, aucune longueur « Descente » saisie.', false);
    }

    public function test_the_form_offers_packs_folded_categories_a_summary_and_the_slope_meter(): void
    {
        $this->actingAs($this->admin());
        $this->get(route('measurements.create'))->assertOk()
            ->assertSee('data-material-pack="tuile_meca_gm ecran liteaux contre_liteaux faitieres abouts_faitage closoir tuiles_rive bande_egout peigne_egout chatieres fixations_tuiles pointes_liteaux"', false)
            ->assertSee('data-material-pack="gouttiere crochets descente naissances crapaudines coudes colliers fonds"', false)
            ->assertSee('"coverings":["tuile_meca_gm","tuile_meca_pm","tuile_plate","tuile_canal","ardoise","bac_acier","shingle"]', false)
            ->assertSee('un liteau par rang de la tuile cochée (sinon 3 ml par m²)')
            ->assertSee('une par rang de la tuile cochée (sinon 3 par ml)')
            ->assertSee(['Mesurer la pente', 'Mesurer avec le téléphone', 'Utiliser cette pente'])
            ->assertSee('data-measure-summary', false)->assertSee('href="#resultat"', false)
            ->assertSee('class="line-grid measure-crew"', false)->assertDontSee('team-grid', false)
            ->assertDontSee('only-picked', false);

        // Métré enregistré : catégories avec des matériaux cochés ouvertes, réduites à ces matériaux.
        $this->post(route('measurements.store'), [
            'title' => 'Ensembles', 'margin' => '10',
            'surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '10', 'h' => '5', 'count' => '1']],
            'materials' => ['tuile_meca_gm' => ['key' => 'tuile_meca_gm', 'on' => '1'], 'liteaux' => ['key' => 'liteaux', 'on' => '1']],
        ])->assertSessionHasNoErrors();
        $measurement = Measurement::query()->latest('id')->firstOrFail();
        $this->get(route('measurements.edit', $measurement))->assertOk()
            ->assertSee('material-group material-fold only-picked', false)
            ->assertSee('2 choisis')->assertSee('Voir les 20 autres')
            ->assertSee('material-choice is-on', false);

        $this->get(route('settings.materials'))->assertOk()->assertSee('sans tuile comptée rang par rang')->assertSee('sans ardoise cochée');
    }
}
