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
        $this->assertSame(572.0, $this->material($r, 'tuile_meca_gm')['quantity']);         // 13 rangs (5 m ÷ 40 cm) × 40 tuiles (10 m ÷ 25 cm) × 1,1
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
        $this->assertSame(22000, $lines[1]->quantity, 'Prestation en ml : les 22 ml calculés, pas 6 longueurs.');
        $this->assertNull($lines[0]->description, 'Le calcul ne s\'imprime pas sur le devis du client.');
        $this->assertStringContainsString('Démoussant : 22 L', $quote->internal_notes);
    }

    public function test_quote_needs_a_client_and_title_is_required(): void
    {
        $this->actingAs($this->admin());
        $this->post(route('measurements.store'), $this->form(['title' => '']))->assertSessionHasErrors('title');
        $this->post(route('measurements.store'), $this->form())->assertSessionHasNoErrors();

        $this->post(route('measurements.quote', Measurement::query()->firstOrFail()))->assertSessionHasErrors('client_id');
        $this->assertSame(0, Quote::query()->count());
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
        $this->get(route('measurements.create'))->assertSee('Tuiles Romane')
            ->assertSee('materials[tuile_meca_gm][on]', false)->assertDontSee('materials[ardoise][on]', false);

        $this->post(route('settings.materials.reset'));
        $this->assertSame('Tuiles mécaniques grand moule', app(MaterialLibrary::class)->all()['tuile_meca_gm']['name']);
    }

    public function test_slope_from_the_height_of_the_pan(): void
    {
        // Pan de 5 m au sol qui monte de 5 m : 45°, rampant 7,07 m.
        $r = $this->calc(['surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '10', 'h' => '5', 'slope' => '5', 'slope_unit' => 'rise']]]);
        $this->assertSame(70.71, $r['by_surface']['roof']);
        $this->assertSame(7.07, $r['surfaces'][0]['rampant']);
        $this->assertSame(45.0, $r['surfaces'][0]['slope_deg']);
        $this->assertSame(100.0, $r['surfaces'][0]['slope_pct']);

        // Pignon sans hauteur au faîtage : simple rectangle, pas 0.
        $r = $this->calc(['surfaces' => [['type' => 'gable', 'shape' => 'gable', 'a' => '8', 'h' => '3']]]);
        $this->assertSame(24.0, $r['by_surface']['gable']);
    }

    private function catalogItem(string $name, string $unit, int $price): CatalogItem
    {
        return CatalogItem::query()->create(['name' => $name, 'unit' => $unit, 'unit_price' => $price, 'vat_rate' => 1000, 'is_active' => true, 'description' => "Description de $name"]);
    }

    public function test_services_from_the_catalog_go_into_the_quote(): void
    {
        $this->actingAs($this->admin());
        $client = Client::factory()->create();
        $treatment = $this->catalogItem('Traitement de toiture', 'm²', 800);
        $trip = $this->catalogItem('Déplacement', 'forfait', 5000);
        $trip->forceFill(['vat_rate' => null])->save(); // prestations reprises de Wix : sans taux, taux par défaut

        $this->post(route('measurements.store'), $this->form([
            'client_id' => $client->id,
            'services' => [
                ['catalog_item_id' => (string) $treatment->id, 'basis' => 'surface:roof'],
                ['catalog_item_id' => (string) $trip->id, 'basis' => 'fixed', 'qty' => '1'],
                ['catalog_item_id' => '', 'basis' => 'surface:roof'],
            ],
        ]))->assertSessionHasNoErrors();
        $measurement = Measurement::query()->firstOrFail();
        $this->assertCount(3, $measurement->data['services']);

        // Page du métré : montant des prestations (100 m² × 8 € + 50 €).
        $this->get(route('measurements.show', $measurement))->assertOk()
            ->assertSee('Traitement de toiture')->assertSee('Toiture (m²) : 100 m² × 8,00', false)->assertSee('850,00', false);

        // Prestations et fournitures : deux sections.
        $this->post(route('measurements.quote', $measurement))->assertRedirect();
        $quote = Quote::query()->latest('id')->firstOrFail();
        $lines = $quote->lines->values();
        $this->assertSame(['section', 'item', 'item', 'section', 'item', 'item'], $lines->pluck('type')->all());
        $this->assertSame(['Travaux', 'Traitement de toiture', 'Déplacement', 'Fournitures', 'Démoussant', 'Gouttière'], $lines->pluck('title')->all());
        $this->assertSame(100000, $lines[1]->quantity);
        $this->assertSame(800, $lines[1]->unit_price);
        $this->assertSame('Description de Traitement de toiture', $lines[1]->description);
        $this->assertSame(1000, $lines[2]->quantity);
        $this->assertSame(85000 + 0, $quote->total_ht);

        // Seulement les prestations : pas de section.
        $this->post(route('measurements.quote', $measurement), ['with_services' => '1', 'with_materials' => '0'])->assertRedirect();
        $quote = Quote::query()->latest('id')->firstOrFail();
        $this->assertSame(['item', 'item'], $quote->lines->pluck('type')->all());

        // Seulement les fournitures.
        $this->post(route('measurements.quote', $measurement), ['with_services' => '0', 'with_materials' => '1'])->assertRedirect();
        $quote = Quote::query()->latest('id')->firstOrFail();
        $this->assertSame(['Fournitures', 'Démoussant', 'Gouttière'], $quote->lines->pluck('title')->all());

        // Rien de coché.
        $this->post(route('measurements.quote', $measurement), ['with_services' => '0', 'with_materials' => '0'])->assertSessionHasErrors('materials');
    }

    public function test_linked_material_in_another_unit_counts_packs(): void
    {
        $this->actingAs($this->admin());
        $client = Client::factory()->create();
        $can = $this->catalogItem('Démoussant (bidon)', 'u', 9000);
        app(Settings::class)->set(['metre.materials' => ['demoussant' => ['catalog_item_id' => $can->id]]]);

        $this->post(route('measurements.store'), $this->form(['client_id' => $client->id]));
        $this->post(route('measurements.quote', Measurement::query()->firstOrFail()))->assertRedirect();
        $line = Quote::query()->latest('id')->firstOrFail()->lines->firstWhere('title', 'Démoussant (bidon)');
        $this->assertSame(2000, $line->quantity, '22 L → 2 bidons de 20 L');
        $this->assertSame(9000, $line->unit_price);
    }

    public function test_duplicate_order_list_and_pdf(): void
    {
        $this->actingAs($this->admin());
        $client = Client::factory()->create();
        $this->post(route('measurements.store'), $this->form(['client_id' => $client->id]));
        $measurement = Measurement::query()->firstOrFail();

        $this->post(route('measurements.duplicate', $measurement))->assertRedirect();
        $copy = Measurement::query()->latest('id')->firstOrFail();
        $this->assertNotSame($measurement->id, $copy->id);
        $this->assertSame('Maison Dupont (copie)', $copy->title);
        $this->assertSame($measurement->data + ['copied_from' => $measurement->id], $copy->data);

        $this->get(route('measurements.order', $measurement))->assertOk()
            ->assertSee('Liste de matériaux')->assertSee('2 × bidon de 20 L')->assertSee('6 × longueur de 4 m')
            ->assertSee('Copier la liste')->assertSee('- Démoussant : 2 × bidon de 20 L (22 L)', false);
        $pdf = $this->get(route('measurements.order.pdf', $measurement))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_client_page_lists_measurements_and_editor_offers_them(): void
    {
        $this->actingAs($this->admin());
        $client = Client::factory()->create();
        $this->post(route('measurements.store'), $this->form(['client_id' => $client->id]));

        $this->get(route('clients.show', $client))->assertOk()->assertSee('Métrés')->assertSee('Maison Dupont')
            ->assertSee(route('measurements.create', ['client' => $client->id]), false);

        // Bouton « m² » de l'éditeur : les totaux du métré sont proposés.
        $this->get(route('quotes.create'))->assertOk()->assertSee('Reprendre un métré enregistré')
            ->assertSee('"title":"Maison Dupont"', false)->assertSee('"label":"Toiture","value":"100"', false);
        $this->get(route('invoices.create'))->assertOk()->assertSee('"title":"Maison Dupont"', false);
    }

    public function test_measurement_pages_are_kept_for_offline_use(): void
    {
        $this->actingAs($this->admin());
        $this->post(route('measurements.store'), $this->form());
        $measurement = Measurement::query()->firstOrFail();

        $urls = $this->getJson(route('offline.pages'))->assertOk()->json('urls');
        $this->assertContains(route('measurements.create'), $urls);
        $this->assertContains(route('measurements.edit', $measurement), $urls);
        $this->get(route('measurements.create'))->assertSee('data-offline="Métré"', false)->assertSee('measure-core.js');
    }

    public function test_commercial_cannot_copy_or_order_someone_elses_measurement(): void
    {
        $this->actingAs($this->admin())->post(route('measurements.store'), $this->form());
        $theirs = Measurement::query()->firstOrFail();

        $this->actingAs(User::factory()->create(['role' => 'commercial']));
        $this->post(route('measurements.duplicate', $theirs))->assertForbidden();
        $this->get(route('measurements.order', $theirs))->assertForbidden();
        $this->get(route('measurements.order.pdf', $theirs))->assertForbidden();
        $this->post(route('measurements.quote', $theirs))->assertForbidden();
        $this->assertSame(1, Measurement::query()->count());
    }
}
