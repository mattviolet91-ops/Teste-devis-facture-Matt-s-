<?php

namespace Tests\Feature;

use App\Mail\ClientMessage;
use App\Models\CatalogItem;
use App\Models\Client;
use App\Models\Measurement;
use App\Models\Photo;
use App\Models\Quote;
use App\Models\SentEmail;
use App\Models\Snapshot;
use App\Models\User;
use App\Services\MeasurementCalculator;
use App\Services\PdfService;
use App\Services\Settings;
use App\Support\MaterialLibrary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Métré, suite : zinguerie, échafaudage, dépose, temps, options, devis (durée, déchets, annexe),
 * liste envoyée au fournisseur, prévu / réel, photos cotées, réglages et page du formulaire.
 */
class MeasurementExtrasTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = Client::factory()->create(['last_name' => 'Dupont']);
    }

    private function item(string $name, string $unit, int $price): CatalogItem
    {
        return CatalogItem::query()->create(['name' => $name, 'unit' => $unit, 'unit_price' => $price, 'vat_rate' => 1000, 'is_active' => true]);
    }

    /** 100 m² de toiture (2 pans de 10 × 5), 20 ml de gouttière, démoussant et gouttière cochés. */
    private function form(array $overrides = []): array
    {
        return array_replace([
            'title' => 'Maison Dupont',
            'client_id' => $this->client->id,
            'margin' => '10',
            'surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '10', 'h' => '5', 'count' => '2']],
            'lengths' => [['type' => 'eaves', 'length' => '10', 'count' => '2']],
            'materials' => [
                'demoussant' => ['key' => 'demoussant', 'on' => '1'],
                'gouttiere' => ['key' => 'gouttiere', 'on' => '1'],
            ],
        ], $overrides);
    }

    private function store(array $overrides = []): Measurement
    {
        $this->post(route('measurements.store'), $this->form($overrides))->assertSessionHasNoErrors();

        return Measurement::query()->latest('id')->firstOrFail();
    }

    public function test_form_page_offers_the_new_tools_with_microphone_and_position_only_there(): void
    {
        $this->actingAs($this->admin());
        $page = $this->get(route('measurements.create'))->assertOk()
            ->assertSee('Pièces comptées')->assertSee('Échafaudage')->assertSee('Dépose et déchets')
            ->assertSee('Vue aérienne')->assertSee('data-aerial', false)->assertSee('data-dictate', false)
            ->assertSee('vendor/leaflet/leaflet.js', false)->assertSee('js/aerial.js', false)
            ->assertSee('Clavier avec + − × ÷', false)->assertSee('En option')
            ->assertSee('Lucarne ou chien-assis')->assertSee('Toit en L')->assertSee('Mansarde');

        $this->assertStringContainsString('microphone=(self)', $page->headers->get('Permissions-Policy'));
        $this->assertStringContainsString('geolocation=(self)', $page->headers->get('Permissions-Policy'));
        $this->assertStringContainsString('https://data.geopf.fr', $page->headers->get('Content-Security-Policy'));
        // Ailleurs : ni micro ni position.
        $this->assertStringContainsString('microphone=()', $this->get(route('dashboard'))->headers->get('Permissions-Policy'));

        $this->assertFileExists(public_path('vendor/leaflet/leaflet.js'));
        $this->assertFileExists(public_path('vendor/leaflet/LICENSE.txt'));
    }

    public function test_purchase_prices_stay_with_the_manager(): void
    {
        app(Settings::class)->set(['metre.materials' => ['demoussant' => ['cost' => 1234]]]);

        $this->actingAs($this->admin());
        $this->get(route('measurements.create'))->assertSee('"cost":1234', false);
        $measurement = $this->store();
        $this->get(route('measurements.show', $measurement))->assertSee('Achat et marge des fournitures')->assertSee('achat 24,68', false);

        $commercial = User::factory()->create(['role' => 'commercial']);
        $this->actingAs($commercial);
        $this->get(route('measurements.create'))->assertDontSee('"cost":1234', false);
        $this->post(route('measurements.store'), $this->form(['title' => 'Le mien']))->assertSessionHasNoErrors();
        $mine = Measurement::query()->where('title', 'Le mien')->firstOrFail();
        $this->get(route('measurements.show', $mine))->assertOk()->assertDontSee('Achat et marge')->assertDontSee('achat 24,68', false);
    }

    public function test_new_fields_are_saved_and_shown(): void
    {
        $this->actingAs($this->admin());
        $treatment = $this->item('Traitement de toiture', 'm²', 800);
        $measurement = $this->store([
            'surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '4,2*2+1,6', 'h' => '5', 'count' => '2']],   // calcul dans la case : 10 m
            'lengths' => [
                ['type' => 'eaves', 'length' => '10', 'count' => '2'],
                ['type' => 'downpipe', 'length' => '6', 'count' => '2'],
            ],
            'counts' => ['downpipes' => '', 'ends' => '3', 'corners' => 'x'],
            'scaffolds' => [['label' => 'Façade rue', 'length' => '10', 'height' => '6', 'count' => '2']],
            'removal' => ['kind' => 'tuile_meca', 'kg' => ''],
            'services' => [['catalog_item_id' => (string) $treatment->id, 'basis' => 'surface:roof', 'qty' => '', 'hours' => '0,15', 'option' => '']],
            'team' => '3',
            'day_hours' => '8',
            'materials' => [
                'naissances' => ['key' => 'naissances', 'on' => '1'],
                'coudes' => ['key' => 'coudes', 'on' => '1'],
                'fonds' => ['key' => 'fonds', 'on' => '1'],
                'gouttiere' => ['key' => 'gouttiere', 'on' => '1', 'option' => '1'],
            ],
        ]);

        $data = $measurement->data;
        $this->assertSame(['downpipes' => '', 'ends' => '3', 'corners' => 'x', 'ridge_ends' => '', 'hip_meets' => '', 'hip_ends' => ''], $data['counts']);
        $this->assertSame([['label' => 'Façade rue', 'length' => '10', 'height' => '6', 'count' => '2']], $data['scaffolds']);
        $this->assertSame(['kind' => 'tuile_meca', 'kg' => ''], $data['removal']);
        $this->assertSame('3', $data['team']);
        $this->assertSame('1', collect($data['materials'])->firstWhere('key', 'gouttiere')['option']);

        $result = app(MeasurementCalculator::class)->calculate($data);
        $this->assertSame(100.0, $result['by_surface']['roof']);
        $this->assertSame(['downpipes' => 2, 'ends' => 3, 'corners' => 0, 'ridge_ends' => 0, 'hip_meets' => 0, 'hip_ends' => 0, 'roof_windows' => 0, 'chimneys' => 0, 'vents' => 0], $result['counts'], 'Descentes comptées, fonds saisis, texte incompris = 0.');
        $this->assertSame(['area' => 120.0, 'length' => 20.0], $result['scaffold']);
        $this->assertSame(4500.0, $result['removal']['weight']);
        $this->assertSame(15.0, $result['time']['hours']);
        $this->assertSame(1.0, $result['time']['days'], '15 h pour 3 personnes à 8 h : 0,625 jour → 1 jour.');
        $this->assertSame([2.0, 4.0, 3.0], [
            collect($result['materials'])->firstWhere('key', 'naissances')['quantity'],
            collect($result['materials'])->firstWhere('key', 'coudes')['quantity'],
            collect($result['materials'])->firstWhere('key', 'fonds')['quantity'],
        ]);

        $this->get(route('measurements.show', $measurement))->assertOk()
            ->assertSee('Dépose et déchets')->assertSee('≈ 4,5 t', false)->assertSee('5 big bags ou 1 benne de 8 m³', false)
            ->assertSee('Échafaudage')->assertSee('120 m²', false)->assertSee('Temps de travail')
            ->assertSee('environ 1 jour')->assertSee('option');
        $this->get(route('measurements.edit', $measurement))->assertOk()
            ->assertSee('value="Façade rue"', false)->assertSee('name="counts[ends]" value="3"', false)
            ->assertSee('<option value="tuile_meca" data-kg="45" selected>', false);
    }

    public function test_quote_gets_options_duration_waste_and_the_surfaces_annex(): void
    {
        $this->actingAs($this->admin());
        $treatment = $this->item('Traitement de toiture', 'm²', 800);
        $water = $this->item('Hydrofuge incolore', 'm²', 500);
        $measurement = $this->store([
            'services' => [
                ['catalog_item_id' => (string) $treatment->id, 'basis' => 'surface:roof', 'hours' => '0,1'],
                ['catalog_item_id' => (string) $water->id, 'basis' => 'surface:roof', 'hours' => '0,05', 'option' => '1'],
            ],
            'team' => '2',
            'removal' => ['kind' => 'tuile_meca'],
            'materials' => [
                'demoussant' => ['key' => 'demoussant', 'on' => '1'],
                'gouttiere' => ['key' => 'gouttiere', 'on' => '1', 'option' => '1'],
            ],
        ]);

        $this->get(route('measurements.show', $measurement))->assertSee('Surfaces en annexe du PDF')->assertSee('lignes « Option »', false);
        $this->post(route('measurements.quote', $measurement))->assertRedirect();
        $quote = Quote::query()->latest('id')->firstOrFail();

        $lines = $quote->lines->values();
        $this->assertSame(['Travaux', 'Traitement de toiture', 'Hydrofuge incolore', 'Fournitures', 'Démoussant', 'Gouttière'], $lines->pluck('title')->all());
        $this->assertSame([false, false, true, false, false, true], $lines->map(fn ($l) => (bool) $l->is_optional)->all());
        $this->assertSame(80000, $quote->total_ht, 'Les options ne comptent pas dans le total.');
        $this->assertSame('environ 1 jour (2 personnes)', $quote->work_duration);
        $this->assertSame('environ 4,5 t de tuiles mécaniques (≈ 4,5 m³, 5 big bags ou 1 benne de 8 m³)', $quote->waste_estimate);
        $this->assertSame($measurement->id, $quote->measurement_id);
        $this->assertTrue($quote->measurement_annex);
        $this->assertStringContainsString('Temps estimé : 10 h', $quote->internal_notes);

        $html = view('pdf.document', (new \ReflectionMethod(PdfService::class, 'viewData'))->invoke(app(PdfService::class), $quote->fresh()))->render();
        $this->assertStringContainsString('Métré des surfaces', $html);
        $this->assertStringContainsString('Métré des surfaces en annexe.', $html);
        $this->assertStringContainsString('100 m²', $html);
        $this->assertStringStartsWith('%PDF-', app(PdfService::class)->render($quote->fresh()));

        // Sans annexe si décoché.
        $this->post(route('measurements.quote', $measurement), ['with_annex' => '0'])->assertRedirect();
        $this->assertFalse(Quote::query()->latest('id')->firstOrFail()->measurement_annex);
        $this->get(route('measurements.show', $measurement))->assertSee('Devis faits avec ce métré');
    }

    public function test_annex_can_be_changed_from_the_quote_until_it_is_accepted(): void
    {
        $this->actingAs($this->admin());
        $measurement = $this->store();
        $this->post(route('measurements.quote', $measurement), ['with_annex' => '0'])->assertRedirect();
        $quote = Quote::query()->latest('id')->firstOrFail();
        $viewData = fn () => (new \ReflectionMethod(PdfService::class, 'viewData'))->invoke(app(PdfService::class), $quote->fresh());

        $this->get(route('quotes.show', $quote))->assertOk()->assertSee('Métré du chantier')->assertSee('Maison Dupont (');
        $this->put(route('quotes.measurement', $quote), ['measurement_id' => $measurement->id, 'measurement_annex' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue($quote->fresh()->measurement_annex);
        $this->assertNotNull($viewData()['measurementAnnex']);

        // Métré d'un autre client : refusé.
        $other = Measurement::query()->create(['client_id' => Client::factory()->create()->id, 'title' => 'Autre', 'data' => $measurement->data]);
        $this->put(route('quotes.measurement', $quote), ['measurement_id' => $other->id, 'measurement_annex' => '1']);
        $this->assertNull($quote->fresh()->measurement_id);
        $this->assertFalse($quote->fresh()->measurement_annex);

        // Devis envoyé (pas encore accepté) : le PDF est refait.
        $this->put(route('quotes.measurement', $quote), ['measurement_id' => $measurement->id, 'measurement_annex' => '1']);
        $this->post(route('quotes.send', $quote))->assertSessionHasNoErrors();
        $before = Snapshot::query()->count();
        $this->put(route('quotes.measurement', $quote), ['measurement_id' => $measurement->id])->assertSessionHasNoErrors();
        $this->assertFalse($quote->fresh()->measurement_annex);
        $this->assertSame($before + 1, Snapshot::query()->count());

        // Client du devis changé : le métré de l'ancien client n'est jamais imprimé.
        $quote->forceFill(['measurement_annex' => true, 'client_id' => Client::factory()->create()->id])->save();
        $this->assertNull($viewData()['measurementAnnex']);

        // Devis accepté : le PDF ne change plus.
        $quote->forceFill(['status' => 'accepted', 'signed_at' => now()])->save();
        $this->put(route('quotes.measurement', $quote), ['measurement_id' => ''])->assertForbidden();
    }

    public function test_order_list_goes_to_the_supplier_only_on_click(): void
    {
        Mail::fake();
        $this->actingAs($this->admin());
        app(Settings::class)->set(['metre.suppliers' => [['name' => 'Négoce Test', 'email' => 'commandes@negoce.test']]]);
        $measurement = $this->store(['materials' => [
            'demoussant' => ['key' => 'demoussant', 'on' => '1'],
            'gouttiere' => ['key' => 'gouttiere', 'on' => '1', 'option' => '1'],
            'bac_acier' => ['key' => 'bac_acier', 'on' => '1'],
        ]]);

        $this->get(route('measurements.order', $measurement))->assertOk()
            ->assertSee('Envoyer au fournisseur')->assertSee('commandes@negoce.test')->assertSee('Négoce Test')
            ->assertSee('20 plaques de 5 m (100 m²)', false)->assertDontSee('Gouttière');
        Mail::assertNothingSent();

        $this->post(route('measurements.order.send', $measurement), ['to' => 'pas-un-email', 'message' => 'Bonjour'])->assertSessionHasErrors('to');
        $this->post(route('measurements.order.send', $measurement), ['to' => 'commandes@negoce.test', 'message' => 'Bonjour, voici la commande.'])
            ->assertSessionHasNoErrors()->assertSessionHas('status');

        Mail::assertSent(ClientMessage::class, function (ClientMessage $mail) {
            return $mail->hasTo('commandes@negoce.test') && str_starts_with((string) $mail->pdf, '%PDF')
                && $mail->pdfName === 'Materiaux - Maison Dupont.pdf' && str_contains($mail->text, 'voici la commande');
        });
        $this->assertSame($this->client->id, SentEmail::query()->sole()->client_id);

        // Sans client : rien n'est envoyé.
        $loose = $this->store(['client_id' => '', 'title' => 'Sans client']);
        $this->post(route('measurements.order.send', $loose), ['to' => 'commandes@negoce.test', 'message' => 'Bonjour'])->assertSessionHasErrors('to');
        Mail::assertSentCount(1);

        // Le commercial ne peut pas envoyer le métré d'un autre.
        $this->actingAs(User::factory()->create(['role' => 'commercial']));
        $this->post(route('measurements.order.send', $measurement), ['to' => 'commandes@negoce.test', 'message' => 'Bonjour'])->assertForbidden();
        Mail::assertSentCount(1);
    }

    public function test_actual_quantities_are_compared_and_adjust_the_next_measurements(): void
    {
        $this->actingAs($this->admin());
        $measurement = $this->store();

        $this->put(route('measurements.actuals', $measurement), ['actuals' => [
            'demoussant' => '25', 'gouttiere' => '21', 'inconnu' => '5', 'lasure' => '',
        ]])->assertRedirect(route('measurements.show', $measurement).'#reel');
        $this->assertSame(['demoussant' => '25', 'gouttiere' => '21'], $measurement->fresh()->data['actuals']);

        $this->get(route('measurements.show', $measurement))->assertOk()
            ->assertSee('Après le chantier')->assertSee('+14 %', false)->assertSee('−5 %', false)
            ->assertSee('Rendement constaté : 4,4 m² par litre (réglé : 5)', false)
            ->assertSee('Quantité constatée : 0,955 ml par ml (réglée : 1)', false)
            ->assertSee(route('settings.materials.adjust'), false);

        // Modifier le métré garde le réel ; la copie repart sans.
        $this->put(route('measurements.update', $measurement), $this->form())->assertSessionHasNoErrors();
        $this->assertSame('25', $measurement->fresh()->data['actuals']['demoussant']);
        $this->post(route('measurements.duplicate', $measurement));
        $this->assertArrayNotHasKey('actuals', Measurement::query()->latest('id')->firstOrFail()->data);

        // Ajustement : le prochain métré donne 25 L.
        $this->post(route('settings.materials.adjust'), ['key' => 'demoussant', 'value' => '4,4'])->assertSessionHasNoErrors();
        $this->assertSame(4.4, app(MaterialLibrary::class)->all()['demoussant']['coverage']);
        $result = app(MeasurementCalculator::class)->calculate($measurement->fresh()->data);
        $this->assertSame(25.0, collect($result['materials'])->firstWhere('key', 'demoussant')['quantity']);
        $this->post(route('settings.materials.adjust'), ['key' => 'gouttiere', 'value' => '0,955']);
        $this->assertSame(0.955, app(MaterialLibrary::class)->all()['gouttiere']['per']);

        // Tuiles comptées par rangs : pas d'ajustement automatique.
        $this->post(route('settings.materials.adjust'), ['key' => 'tuile_meca_gm', 'value' => '11'])->assertSessionHasErrors('value');

        // Réservé au gérant.
        $commercial = User::factory()->create(['role' => 'commercial']);
        $this->actingAs($commercial)->post(route('settings.materials.adjust'), ['key' => 'demoussant', 'value' => '1'])->assertForbidden();
        $this->assertSame(4.4, app(MaterialLibrary::class)->all()['demoussant']['coverage']);
    }

    public function test_photos_with_dimensions_are_taken_from_the_measurement(): void
    {
        $this->actingAs($this->admin());
        $measurement = $this->store();

        $this->get(route('measurements.show', $measurement))->assertOk()->assertSee('Photos cotées')->assertSee('Prendre ou ajouter des photos');
        $this->postJson(route('measurements.photos.upload', $measurement), [
            'photos' => [UploadedFile::fake()->image('pan-nord.jpg', 1600, 1200)], 'category' => 'avant', 'caption' => 'Pan nord',
        ])->assertCreated();

        $photo = Photo::query()->sole();
        $this->assertSame($this->client->id, $photo->client_id);
        $this->assertCount(1, $measurement->fresh()->photos);
        $this->get(route('measurements.show', $measurement))->assertOk()
            ->assertSee(route('photos.file', [$photo, 'mini']), false)->assertSee('Annoter')
            ->assertSee('data-tool="dim"', false)->assertSee('Mesure de la dernière cote');

        // Sans client : les photos n'ont pas de fiche où être rangées.
        $loose = $this->store(['client_id' => '', 'title' => 'Sans client']);
        $this->postJson(route('measurements.photos.upload', $loose), [
            'photos' => [UploadedFile::fake()->image('x.jpg', 800, 600)], 'category' => 'avant',
        ])->assertStatus(422);

        // Le commercial ne peut pas ajouter de photo au métré d'un autre.
        $this->actingAs(User::factory()->create(['role' => 'commercial']));
        $this->postJson(route('measurements.photos.upload', $measurement), [
            'photos' => [UploadedFile::fake()->image('x.jpg', 800, 600)], 'category' => 'avant',
        ])->assertForbidden();
        $this->assertSame(1, Photo::query()->count());
    }

    public function test_materials_settings_take_pureau_widths_costs_weights_and_suppliers(): void
    {
        $this->actingAs($this->admin());
        $this->get(route('settings.materials'))->assertOk()->assertSee('Pureau (cm)')->assertSee('Dépose : poids au m²')
            ->assertSee('Fournisseurs')->assertSee('Fixations et consommables');

        $this->put(route('settings.materials'), [
            'materials' => [
                'tuile_meca_gm' => ['pureau' => '35', 'width' => '22,5', 'cost' => '1,20', 'enabled' => '1'],
                'bac_acier' => ['width' => '1,05', 'cost' => '18', 'enabled' => '1'],
            ],
            'removal' => ['tuile_meca' => '50'],
            'suppliers' => [['name' => 'Négoce Test', 'email' => 'Commandes@Negoce.test'], ['name' => '', 'email' => '']],
        ])->assertSessionHasNoErrors();

        $library = app(MaterialLibrary::class)->all();
        $this->assertSame(0.35, $library['tuile_meca_gm']['pureau']);
        $this->assertSame(0.225, $library['tuile_meca_gm']['width']);
        $this->assertSame(120, $library['tuile_meca_gm']['cost']);
        $this->assertSame(1.05, $library['bac_acier']['width']);
        $this->assertSame(1800, $library['bac_acier']['cost']);
        $this->assertSame(50.0, app(MaterialLibrary::class)->removal()['tuile_meca']['kg']);
        $this->assertSame([['name' => 'Négoce Test', 'email' => 'commandes@negoce.test']], app(Settings::class)->get('metre.suppliers'));

        $this->put(route('settings.materials'), ['suppliers' => [['name' => 'X', 'email' => 'pas-un-email']]])->assertSessionHasErrors('suppliers.0.email');

        // Valeurs par défaut : les fournisseurs restent.
        $this->post(route('settings.materials.reset'));
        $this->assertSame(0.4, app(MaterialLibrary::class)->all()['tuile_meca_gm']['pureau']);
        $this->assertSame(45.0, app(MaterialLibrary::class)->removal()['tuile_meca']['kg']);
        $this->assertCount(1, app(Settings::class)->get('metre.suppliers'));
    }
}
