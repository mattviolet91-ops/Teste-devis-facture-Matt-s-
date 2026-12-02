<?php

namespace Tests\Feature;

use App\Models\CatalogItem;
use App\Models\Client;
use App\Models\Measurement;
use App\Models\Quote;
use App\Models\User;
use App\Services\MeasurementCalculator;
use App\Services\Settings;
use App\Support\MaterialLibrary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Métré : surfaces, pentes, pignons, ouvertures, longueurs et quantités de matériaux. */
class MeasurementTest extends TestCase
{
    use RefreshDatabase;

    private function calc(array $data): array
    {
        return app(MeasurementCalculator::class)->calculate($data);
    }

    private function material(array $result, string $key): array
    {
        return collect($result['materials'])->firstWhere('key', $key);
    }

    public function test_roof_pan_measured_on_the_ground_is_corrected_by_the_slope(): void
    {
        // 10 × 5 m au sol, pente 45° : 50 / cos 45° = 70,71 m² ; deux pans identiques.
        $r = $this->calc(['surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '10', 'h' => '5', 'slope' => '45', 'slope_unit' => 'deg', 'count' => '2']]]);
        $this->assertSame(141.42, $r['by_surface']['roof']);

        // Pente en % : 100 % = 45°.
        $r = $this->calc(['surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '10', 'h' => '5', 'slope' => '100', 'slope_unit' => 'pct']]]);
        $this->assertSame(70.71, $r['by_surface']['roof']);

        // Mesuré sur le rampant : pas de pente, pas de correction ; virgule acceptée.
        $r = $this->calc(['surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '12,5', 'h' => '6']]]);
        $this->assertSame(75.0, $r['by_surface']['roof']);
    }

    public function test_shapes_gable_and_openings(): void
    {
        $r = $this->calc([
            'surfaces' => [
                // Pignon : 8 m de large, 3 m à l'égout, 6 m au faîtage → 24 + 12 = 36 m²
                ['type' => 'gable', 'shape' => 'gable', 'a' => '8', 'h' => '3', 'h2' => '6'],
                ['type' => 'roof', 'shape' => 'trapeze', 'a' => '10', 'b' => '4', 'h' => '5'],   // 35 m²
                ['type' => 'roof', 'shape' => 'triangle', 'a' => '6', 'h' => '5', 'count' => '2'], // 30 m²
                ['type' => 'wall', 'shape' => 'rect', 'a' => '10', 'h' => '2,5'],                  // 25 m²
            ],
            'openings' => [
                ['label' => 'Fenêtres', 'w' => '1', 'h' => '1,2', 'count' => '2', 'surface' => '1'], // − 2,4
                ['label' => 'Velux', 'w' => '0,78', 'h' => '0,98', 'surface' => '2'],                 // − 0,76
                ['label' => 'Porte', 'w' => '0,9', 'h' => '2,1', 'surface' => '9'],                  // surface inexistante
            ],
        ]);

        $this->assertSame(33.6, $r['by_surface']['gable']);
        $this->assertSame(64.24, $r['by_surface']['roof']);
        $this->assertSame(25.0, $r['by_surface']['wall']);
        $this->assertCount(1, $r['problems']);
    }

    public function test_material_quantities_with_margin_coats_and_packs(): void
    {
        $r = $this->calc([
            'margin' => '10',
            'surfaces' => [
                ['type' => 'roof', 'shape' => 'rect', 'a' => '10', 'h' => '5'],
                ['type' => 'wall', 'shape' => 'rect', 'a' => '10', 'h' => '3'],
            ],
            'lengths' => [
                ['type' => 'eaves', 'length' => '10', 'count' => '2'],
                ['type' => 'ridge', 'length' => '10'],
            ],
            'materials' => [
                ['key' => 'tuile_meca_gm'],
                ['key' => 'peinture_facade', 'coats' => '3'],
                ['key' => 'peinture_toiture'],
                ['key' => 'gouttiere'],
                ['key' => 'crochets'],
                ['key' => 'faitieres'],
                ['key' => 'ecran'],
                ['key' => 'inconnu'],
            ],
        ]);

        $this->assertCount(7, $r['materials']);
        $this->assertSame(550.0, $this->material($r, 'tuile_meca_gm')['quantity']);         // 50 m² × 10 × 1,1
        $facade = $this->material($r, 'peinture_facade');                                     // 30 m² × 3 couches ÷ 6 × 1,1
        $this->assertSame(16.5, $facade['quantity']);
        $this->assertSame(2, $facade['packs']);
        $this->assertSame(3, $facade['coats']);
        $roof = $this->material($r, 'peinture_toiture');                                      // 50 × 2 ÷ 6 × 1,1 = 18,33…
        $this->assertSame(18.34, $roof['quantity']);
        $this->assertSame(2, $roof['packs']);
        $this->assertSame(6, $this->material($r, 'gouttiere')['packs']);                     // 22 ml ÷ 4 m
        $this->assertSame(44.0, $this->material($r, 'crochets')['quantity']);                // 20 ml × 2 × 1,1
        $this->assertSame(28.0, $this->material($r, 'faitieres')['quantity']);               // 10 × 2,5 × 1,1 = 27,5 → 28
        $this->assertSame(1, $this->material($r, 'ecran')['packs']);                         // 50 × 1,1 × 1,1 = 60,5 m² ÷ 75
    }

    public function test_settings_change_the_quantities(): void
    {
        app(Settings::class)->set(['metre.materials' => ['peinture_facade' => ['coverage' => 10, 'pack' => 10, 'pack_label' => 'pot de 10 L']]]);

        $r = $this->calc(['surfaces' => [['type' => 'wall', 'shape' => 'rect', 'a' => '10', 'h' => '5']], 'materials' => [['key' => 'peinture_facade']]]);
        $m = $this->material($r, 'peinture_facade');
        $this->assertSame(10.0, $m['quantity']);          // 50 × 2 ÷ 10
        $this->assertSame(1, $m['packs']);
        $this->assertSame('pot de 10 L', $m['pack_label']);
    }

    private function form(array $overrides = []): array
    {
        return array_replace([
            'title' => 'Maison Dupont',
            'margin' => '10',
            'surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '10', 'h' => '5', 'count' => '2']],
            'lengths' => [['type' => 'eaves', 'length' => '10', 'count' => '2']],
            'materials' => [
                'demoussant' => ['key' => 'demoussant', 'on' => '1'],
                'gouttiere' => ['key' => 'gouttiere', 'on' => '1'],
                'lasure' => ['key' => 'lasure'],
            ],
        ], $overrides);
    }

    public function test_measurement_is_saved_shown_and_turned_into_a_quote(): void
    {
        $this->actingAs($this->admin());
        $client = Client::factory()->create(['last_name' => 'Dupont']);
        $item = CatalogItem::query()->create(['name' => 'Gouttière zinc posée', 'unit' => 'ml', 'unit_price' => 4500, 'vat_rate' => 1000, 'is_active' => true]);
        app(Settings::class)->set(['metre.materials' => ['gouttiere' => ['catalog_item_id' => $item->id]]]);

        $this->get(route('measurements.create'))->assertOk()->assertSee('Nouveau métré')->assertSee('Démoussant');
        $this->post(route('measurements.store'), $this->form(['client_id' => $client->id]))->assertSessionHasNoErrors()->assertRedirect();

        $measurement = Measurement::query()->firstOrFail();
        $this->assertSame(['demoussant', 'gouttiere'], array_column($measurement->data['materials'], 'key'));
        $this->get(route('measurements.show', $measurement))->assertOk()
            ->assertSee('Maison Dupont')->assertSee('100 m²', false)->assertSee('Démoussant')->assertSee('bidon de 20 L');
        $this->get(route('measurements.edit', $measurement))->assertOk()->assertSee('value="Maison Dupont"', false);
        $this->get(route('measurements.index'))->assertOk()->assertSee('Maison Dupont');

        $this->post(route('measurements.quote', $measurement))->assertRedirect();
        $quote = Quote::query()->latest('id')->firstOrFail();
        $this->assertSame('draft', $quote->status);
        $this->assertSame($client->id, $quote->client_id);
        $lines = $quote->lines->where('type', 'item')->values();
        $this->assertCount(2, $lines);
        $this->assertSame('Démoussant', $lines[0]->title);
        $this->assertSame(2000, $lines[0]->quantity, '22 L → 2 bidons de 20 L');
        $this->assertSame('Gouttière zinc posée', $lines[1]->title);
        $this->assertSame(4500, $lines[1]->unit_price);
        $this->assertSame(6000, $lines[1]->quantity, '22 ml → 6 longueurs de 4 m');
    }

    public function test_quote_needs_a_client_and_title_is_required(): void
    {
        $this->actingAs($this->admin());
        $this->post(route('measurements.store'), $this->form(['title' => '']))->assertSessionHasErrors('title');
        $this->post(route('measurements.store'), $this->form())->assertSessionHasNoErrors();

        $this->post(route('measurements.quote', Measurement::query()->firstOrFail()))->assertSessionHasErrors('client_id');
        $this->assertSame(0, Quote::query()->count());
    }

    public function test_live_preview_computes_without_saving(): void
    {
        $this->actingAs($this->admin());
        $this->postJson(route('measurements.preview'), $this->form())->assertOk()
            ->assertJsonPath('html', fn ($html) => str_contains($html, '100 m²') && str_contains($html, 'Démoussant'));
        $this->assertSame(0, Measurement::query()->count());
    }

    public function test_commercial_sees_only_own_measurements(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('measurements.store'), $this->form(['title' => 'Métré du gérant']));
        $theirs = Measurement::query()->firstOrFail();

        $commercial = User::factory()->create(['role' => 'commercial']);
        $this->actingAs($commercial);
        $this->post(route('measurements.store'), $this->form(['title' => 'Mon métré']))->assertSessionHasNoErrors();

        $this->get(route('measurements.index'))->assertOk()->assertSee('Mon métré')->assertDontSee('Métré du gérant');
        $this->get(route('measurements.show', $theirs))->assertForbidden();
        $this->delete(route('measurements.destroy', $theirs))->assertForbidden();
        $this->get(route('settings.materials'))->assertForbidden();
    }

    public function test_materials_settings_page(): void
    {
        $this->actingAs($this->admin());
        $this->get(route('settings.materials'))->assertOk()->assertSee('Tuiles mécaniques grand moule');

        $this->put(route('settings.materials'), ['materials' => [
            'tuile_meca_gm' => ['name' => 'Tuiles Romane', 'per' => '12,5', 'enabled' => '1'],
            'peinture_facade' => ['coverage' => '7', 'coats' => '3', 'pack' => '10', 'pack_label' => 'pot de 10 L', 'enabled' => '1'],
        ]])->assertSessionHasNoErrors();

        $library = app(MaterialLibrary::class)->all();
        $this->assertSame('Tuiles Romane', $library['tuile_meca_gm']['name']);
        $this->assertSame(12.5, $library['tuile_meca_gm']['per']);
        $this->assertEquals(7, $library['peinture_facade']['coverage']);
        $this->assertSame(3, $library['peinture_facade']['coats']);
        $this->assertFalse($library['ardoise']['enabled'], 'Décoché : plus proposé dans le métré.');
        $this->get(route('measurements.create'))->assertSee('Tuiles Romane')->assertDontSee('Ardoises naturelles');

        $this->post(route('settings.materials.reset'));
        $this->assertSame('Tuiles mécaniques grand moule', app(MaterialLibrary::class)->all()['tuile_meca_gm']['name']);
    }
}
