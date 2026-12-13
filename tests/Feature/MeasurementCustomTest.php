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
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Vos matériaux : quantité changée dans le métré, matériaux ajoutés au métré (et gardés),
 * « Mes matériaux » dans les réglages, tuiles et ardoises à la palette.
 */
class MeasurementCustomTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->admin());
        $this->client = Client::factory()->create();
    }

    /** Toit à 2 pans de 12,60 × 5,25 m (au sol) à 35°. */
    private function form(array $overrides = []): array
    {
        return array_replace([
            'title' => 'Maison test', 'client_id' => $this->client->id, 'margin' => '10',
            'surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '12,6', 'h' => '5,25', 'slope' => '35', 'count' => '2']],
            'lengths' => [['type' => 'ridge', 'length' => '12,6'], ['type' => 'eaves', 'length' => '12,6', 'count' => '2'], ['type' => 'verge', 'length' => '6,41', 'count' => '4']],
        ], $overrides);
    }

    private function store(array $overrides = []): Measurement
    {
        $this->post(route('measurements.store'), $this->form($overrides))->assertSessionHasNoErrors();

        return Measurement::query()->latest('id')->firstOrFail();
    }

    private function find(array $result, string $key): array
    {
        return collect($result['materials'])->firstWhere('key', $key);
    }

    public function test_the_quantity_of_a_material_can_be_changed_in_the_measurement(): void
    {
        $measurement = $this->store(['materials' => [
            'tuile_meca_gm' => ['key' => 'tuile_meca_gm', 'on' => '1', 'qty' => '1 800'],
            'liteaux' => ['key' => 'liteaux', 'on' => '1', 'qty' => ''],
            'ecran' => ['key' => 'ecran', 'on' => '1', 'qty' => '200'],
        ]]);
        $this->assertSame('1 800', collect($measurement->data['materials'])->firstWhere('key', 'tuile_meca_gm')['qty']);
        $this->assertArrayNotHasKey('qty', collect($measurement->data['materials'])->firstWhere('key', 'liteaux'), 'Case vide : le calcul.');

        $r = app(MeasurementCalculator::class)->calculate($measurement->data);
        $tiles = $this->find($r, 'tuile_meca_gm');
        $this->assertSame([1800.0, true, 1908.0], [$tiles['quantity'], $tiles['manual'], $tiles['calculated']]);
        $this->assertStringStartsWith("quantité saisie (calcul : 1\u{202F}908 u) · 34 rangs", $tiles['detail']);
        $this->assertSame([498.96, false], [$this->find($r, 'liteaux')['quantity'], $this->find($r, 'liteaux')['manual']]);
        $this->assertSame([200.0, 3], [$this->find($r, 'ecran')['quantity'], $this->find($r, 'ecran')['packs']], 'Rouleaux recalculés sur la quantité saisie.');

        $this->get(route('measurements.show', $measurement))->assertOk()->assertSee('quantité saisie (calcul : 1', false)->assertSee('<span class="badge">saisie</span>', false);
        $this->get(route('measurements.edit', $measurement))->assertOk()->assertSee('name="materials[tuile_meca_gm][qty]" value="1 800"', false)->assertSee('data-material-qty', false);
        $this->get(route('measurements.order', $measurement))->assertOk()->assertSee('1 800 u');

        // Le devis reprend la quantité saisie.
        $this->post(route('measurements.quote', $measurement), ['with_services' => '0', 'with_materials' => '1'])->assertRedirect();
        $line = Quote::query()->latest('id')->firstOrFail()->lines()->where('title', 'Tuiles mécaniques grand moule')->firstOrFail();
        $this->assertSame(1800000, $line->quantity);
    }

    public function test_materials_added_to_the_measurement_go_to_the_result_quote_and_order(): void
    {
        $measurement = $this->store([
            'materials' => ['faitieres' => ['key' => 'faitieres', 'on' => '1']],
            'extras' => [
                ['name' => 'Bâche 6 × 10 m', 'qty' => '2', 'unit' => 'u', 'cost' => '35', 'price' => '60'],
                ['name' => 'Sable', 'qty' => '0,5', 'unit' => 'm³', 'price' => '', 'option' => '1'],
                ['name' => '', 'qty' => '3'],
                ['name' => 'Inconnu', 'qty' => '1', 'unit' => 'brouette'],
            ],
        ]);
        $this->assertSame(['Bâche 6 × 10 m', 'Sable', 'Inconnu'], array_column($measurement->data['extras'], 'name'), 'Ligne sans nom retirée.');
        $this->assertSame('u', $measurement->data['extras'][2]['unit'], 'Unité inconnue : pièce.');

        $r = app(MeasurementCalculator::class)->calculate($measurement->data);
        $tarp = $this->find($r, 'libre-1');
        $this->assertSame(['Bâche 6 × 10 m', 2.0, 'u', 7000, 6000, true], [$tarp['name'], $tarp['quantity'], $tarp['unit'], $tarp['cost'], $tarp['price'], $tarp['free']]);
        $this->assertTrue($this->find($r, 'libre-2')['option']);

        $this->get(route('measurements.show', $measurement))->assertOk()->assertSee('Bâche 6 × 10 m')->assertSee('ajouté à ce métré');
        $this->get(route('measurements.order', $measurement))->assertOk()->assertSee('Bâche 6 × 10 m')->assertDontSee('Sable', false);

        $this->post(route('measurements.quote', $measurement), ['with_services' => '0', 'with_materials' => '1'])
            ->assertSessionHas('status', fn ($status) => str_contains($status, 'Indiquez le prix des 3 fourniture(s) à 0 €'));
        $quote = Quote::query()->latest('id')->firstOrFail();
        $tarpLine = $quote->lines()->where('title', 'Bâche 6 × 10 m')->firstOrFail();
        $this->assertSame([2000, 6000, 'u', false], [$tarpLine->quantity, $tarpLine->unit_price, $tarpLine->unit, (bool) $tarpLine->is_optional]);
        $this->assertTrue((bool) $quote->lines()->where('title', 'Sable')->firstOrFail()->is_optional);
    }

    public function test_an_added_material_can_be_kept_in_my_materials(): void
    {
        $measurement = $this->store(['extras' => [
            ['name' => 'Mortier de scellement', 'qty' => '3', 'unit' => 'sac', 'cost' => '9,5', 'price' => '15', 'keep' => '1'],
            ['name' => 'Bâche', 'qty' => '1'],
        ]]);
        $custom = app(MaterialLibrary::class)->all()['perso_1'];
        $this->assertSame(['Mortier de scellement', 'fixed', 3.0, 'sac', 950, 1500, 'divers', true], [$custom['name'], $custom['basis'], $custom['per'], $custom['unit'], $custom['cost'], $custom['price'], $custom['category'], $custom['custom']]);
        $this->assertSame(['Bâche'], array_column($measurement->data['extras'], 'name'), 'Le matériau gardé n\'est plus une ligne ajoutée…');
        $this->assertContains('perso_1', array_column($measurement->data['materials'], 'key'), '… il est coché dans le métré.');
        $this->assertSame(3.0, $this->find(app(MeasurementCalculator::class)->calculate($measurement->data), 'perso_1')['quantity']);

        // Proposé dans les métrés suivants, dans « Divers ».
        $this->get(route('measurements.create'))->assertOk()->assertSee('Mortier de scellement')->assertSee('3 sac par chantier · mon matériau');

        // Un commercial n'ajoute rien aux réglages, et ne voit pas les prix d'achat.
        $seller = User::factory()->create(['role' => 'commercial']);
        $this->actingAs($seller)->post(route('measurements.store'), $this->form(['extras' => [['name' => 'Silicone', 'qty' => '2', 'keep' => '1', 'cost' => '5']]]))->assertSessionHasNoErrors();
        $this->assertCount(1, app(MaterialLibrary::class)->custom());
        $this->get(route('measurements.create'))->assertOk()->assertDontSee('Garder dans mes matériaux')->assertDontSee('name="extras[__i__][cost]"', false);
        $own = Measurement::query()->latest('id')->firstOrFail();
        $this->assertSame('', $own->data['extras'][0]['cost'], 'Prix d\'achat saisi par un commercial : ignoré.');
    }

    public function test_my_materials_are_created_edited_and_deleted_in_the_settings(): void
    {
        $catalog = CatalogItem::query()->create(['name' => 'Tuile romane posée', 'unit' => 'u', 'unit_price' => 250, 'vat_rate' => 1000, 'is_active' => true]);
        $this->get(route('settings.materials'))->assertOk()->assertSee('Mes matériaux')->assertSee('Nouveau matériau')->assertSee('js/materials.js', false);

        // Nouvelle tuile, rang par rang, à la palette.
        $this->put(route('settings.materials'), ['custom' => ['new' => [
            'name' => 'Tuile romane XL', 'category' => 'couverture', 'rule' => 'rows', 'pureau' => '38', 'width' => '21',
            'pack' => '280', 'pallet_cost' => '260', 'unit_cost' => '1,10', 'min_slope' => '30', 'catalog_item_id' => (string) $catalog->id,
        ]]])->assertSessionHas('status', fn ($s) => str_contains($s, '« Tuile romane XL » est ajouté à vos matériaux'));
        $tile = app(MaterialLibrary::class)->all()['perso_1'];
        $this->assertSame(['rows', 0.38, 0.21, 280.0, 'palette de 280', 26000, 110, 30.0, $catalog->id, true], [$tile['mode'], $tile['pureau'], $tile['width'], $tile['pack'], $tile['pack_label'], $tile['cost'], $tile['detail_cost'], $tile['min_slope'], $tile['catalog_item_id'], $tile['enabled']]);
        $this->assertContains('perso_1', app(MaterialLibrary::class)->coverings(), 'Votre tuile est une couverture.');

        // Dans le métré : catégorie Couverture, liteaux et rives d'après elle, palettes + détail.
        $this->get(route('measurements.create'))->assertOk()->assertSee('Tuile romane XL')->assertSee('pureau 38 cm, largeur utile 21 cm · Pan de toiture · mon matériau');
        $r = app(MeasurementCalculator::class)->calculate($this->form(['materials' => [['key' => 'perso_1'], ['key' => 'liteaux'], ['key' => 'tuiles_rive']]]));
        $own = $this->find($r, 'perso_1');
        $this->assertSame([2244.0, 8, 4.0, 208440], [$own['quantity'], $own['packs'], $own['loose'], $own['cost']]);
        $this->assertStringContainsString('Tuile romane XL, pureau 38 cm', $this->find($r, 'liteaux')['detail']);
        $this->assertSame(75.0, $this->find($r, 'tuiles_rive')['quantity']);

        // Un matériau au ml de faîtage, puis modifié, retiré du métré, et supprimé.
        $this->put(route('settings.materials'), ['custom' => ['new' => ['name' => 'Mortier', 'rule' => 'per', 'base' => 'length:ridge', 'per' => '0,5', 'unit' => 'sac', 'pack_size' => '10', 'pack_label' => 'palette de 10 sacs', 'cost' => '60', 'price' => '18']]]);
        $mortar = app(MaterialLibrary::class)->all()['perso_2'];
        $this->assertSame(['length', ['ridge'], 0.5, 'sac', 10.0, 'palette de 10 sacs', 6000, 1800], [$mortar['basis'], $mortar['applies'], $mortar['per'], $mortar['unit'], $mortar['pack'], $mortar['pack_label'], $mortar['cost'], $mortar['price']]);
        $this->assertSame(7.0, $this->find(app(MeasurementCalculator::class)->calculate($this->form(['materials' => [['key' => 'perso_2']]])), 'perso_2')['quantity'], '12,6 ml × 0,5 + 10 % → 7 sacs.');

        $measurement = $this->store(['materials' => ['perso_2' => ['key' => 'perso_2', 'on' => '1']]]);
        $this->put(route('settings.materials'), ['custom' => ['perso_2' => ['name' => 'Mortier bâtard', 'rule' => 'per', 'base' => 'length:ridge', 'per' => '0,5', 'unit' => 'sac']]]);
        $this->assertFalse(app(MaterialLibrary::class)->all()['perso_2']['enabled'], 'Case « proposé » décochée.');
        $this->get(route('measurements.create'))->assertOk()->assertDontSee('Mortier bâtard');
        $this->get(route('measurements.edit', $measurement))->assertOk()->assertSee('Mortier bâtard', false);

        $this->put(route('settings.materials'), ['custom' => ['perso_2' => ['delete' => '1']]]);
        $this->assertTrue(app(MaterialLibrary::class)->all()['perso_2']['deleted']);
        $this->get(route('settings.materials'))->assertOk()->assertDontSee('Mortier bâtard');
        // Le métré déjà fait le garde : calculé, et gardé s'il est enregistré à nouveau.
        $this->assertSame(7.0, $this->find(app(MeasurementCalculator::class)->calculate($measurement->fresh()->data), 'perso_2')['quantity']);
        $this->put(route('measurements.update', $measurement), $this->form(['materials' => ['perso_2' => ['key' => 'perso_2', 'on' => '1']]]))->assertSessionHasNoErrors();
        $this->assertContains('perso_2', array_column($measurement->fresh()->data['materials'], 'key'));

        // « Rétablir les valeurs par défaut » garde vos matériaux.
        $this->post(route('settings.materials.reset'));
        $this->assertCount(2, app(MaterialLibrary::class)->custom());
    }

    public function test_tiles_are_bought_by_the_pallet_with_the_rest_at_the_unit_price(): void
    {
        $this->get(route('settings.materials'))->assertOk()->assertSee('Tuiles par palette')->assertSee('Prix de la palette TTC (€)')->assertSee('Ardoises par palette');
        $this->put(route('settings.materials'), ['materials' => [
            'tuile_meca_gm' => ['enabled' => '1', 'pack' => '240', 'pallet_cost' => '250', 'unit_cost' => '1,20'],
            'tuile_plate' => ['enabled' => '1', 'pack' => '600', 'pallet_cost' => '', 'unit_cost' => '0,50'],
            'ardoise' => ['enabled' => '1', 'pack' => '', 'unit_cost' => '0,80'],
        ]])->assertSessionHasNoErrors();
        $library = app(MaterialLibrary::class)->all();
        $this->assertSame([240.0, 'palette de 240', 25000, 120], [(float) $library['tuile_meca_gm']['pack'], $library['tuile_meca_gm']['pack_label'], $library['tuile_meca_gm']['cost'], $library['tuile_meca_gm']['detail_cost']]);
        $this->assertSame([30000, 50], [$library['tuile_plate']['cost'], $library['tuile_plate']['detail_cost']], 'Sans prix de palette : 600 × 0,50 €.');
        $this->assertSame([null, 80, null], [$library['ardoise']['pack'], $library['ardoise']['cost'], $library['ardoise']['detail_cost']], 'Sans palette : prix à l\'unité.');

        $calc = fn (string $qty) => $this->find(app(MeasurementCalculator::class)->calculate($this->form(['materials' => [['key' => 'tuile_meca_gm', 'qty' => $qty]]])), 'tuile_meca_gm');
        // 1 571 tuiles : 6 palettes (1 440) + 131 au détail (157,20 € < 250 €).
        $m = $calc('1571');
        $this->assertSame([6, 131.0, 165720], [$m['packs'], $m['loose'], $m['cost']]);
        // 1 900 tuiles : le reste (220 × 1,20 = 264 €) coûte plus qu'une palette → 8 palettes.
        $m = $calc('1900');
        $this->assertSame([8, null, 200000], [$m['packs'], $m['loose'], $m['cost']]);

        // Liste de commande et devis (prestation vendue à la palette : en palettes, la palette entamée en fraction).
        $palette = CatalogItem::query()->create(['name' => 'Palette de tuiles GM', 'unit' => 'palette', 'unit_price' => 45000, 'vat_rate' => 1000, 'is_active' => true]);
        app(Settings::class)->set(['metre.materials' => array_replace_recursive((array) app(Settings::class)->get('metre.materials'), ['tuile_meca_gm' => ['catalog_item_id' => $palette->id]])]);
        $measurement = $this->store(['materials' => ['tuile_meca_gm' => ['key' => 'tuile_meca_gm', 'on' => '1', 'qty' => '1571']]]);
        $this->get(route('measurements.order', $measurement))->assertOk()->assertSee('6 × palette de 240 + 131 u au détail');
        $this->get(route('measurements.show', $measurement))->assertOk()->assertSee('soit 6 × palette de 240 + 131 u au détail');
        $this->post(route('measurements.quote', $measurement), ['with_services' => '0', 'with_materials' => '1'])->assertRedirect();
        $line = Quote::query()->latest('id')->firstOrFail()->lines()->where('title', 'Palette de tuiles GM')->firstOrFail();
        $this->assertSame([6550, 'palette'], [$line->quantity, $line->unit], '6 palettes + 131 ÷ 240 = 6,55 palettes.');
    }

    public function test_a_zero_quantity_is_always_explained(): void
    {
        // Cote oubliée : la surface compterait 0 m² sans rien dire ; c'est dit.
        $half = $this->store(['surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '12,6', 'h' => '']], 'lengths' => [], 'materials' => ['ecran' => ['key' => 'ecran', 'on' => '1']]]);
        $this->get(route('measurements.show', $half))->assertOk()->assertSee('Surface 1 : indiquez aussi la largeur (H), sinon cette surface compte 0 m².');

        // Un de vos matériaux enregistré sans sa quantité (avant le contrôle des réglages) : 1 par défaut, signalé à compléter.
        app(Settings::class)->set([MaterialLibrary::CUSTOM_SETTING => ['perso_1' => ['name' => 'Clous inox', 'rule' => 'per', 'base' => 'surface:roof', 'unit' => 'u', 'enabled' => true]]]);
        $this->assertSame(1.0, (float) app(MaterialLibrary::class)->all()['perso_1']['per']);
        $this->get(route('settings.materials'))->assertSee('à compléter')->assertSee('Indiquez la quantité par m², par ml ou par pièce : en attendant, le métré compte 1 par défaut pour « Clous inox ».');

        // Ancien réglage vide d'un matériau de la liste : la valeur par défaut reste (jamais 0).
        app(Settings::class)->set(['metre.materials' => ['ecran' => ['per' => null], 'demoussant' => ['coverage' => 0]]]);
        $all = app(MaterialLibrary::class)->all();
        $this->assertSame([(float) MaterialLibrary::DEFAULTS['ecran']['per'], (float) MaterialLibrary::DEFAULTS['demoussant']['coverage']], [(float) $all['ecran']['per'], (float) $all['demoussant']['coverage']]);
    }

    public function test_roof_windows_typed_in_centimetres_no_longer_wipe_out_the_roof(): void
    {
        // Cas réel : 4 fenêtres de toit tapées 78 × 98 (cm). Lues en mètres, elles couvraient tout le toit : 0 partout.
        $velux = ['kind' => 'roof_window', 'label' => 'Velux', 'w' => '78', 'h' => '98', 'count' => '4', 'surface' => '1'];
        $measurement = $this->store(['openings' => [$velux], 'materials' => ['tuile_meca_gm' => ['key' => 'tuile_meca_gm', 'on' => '1'], 'ecran' => ['key' => 'ecran', 'on' => '1'], 'liteaux' => ['key' => 'liteaux', 'on' => '1']]]);
        $result = app(MeasurementCalculator::class)->calculate($measurement->data);
        $this->assertSame(3.06, (float) $result['surfaces'][0]['openings'], '4 × 0,78 × 0,98 m déduits, pas 4 × 78 × 98 m.');
        foreach (['tuile_meca_gm', 'ecran', 'liteaux'] as $key) {
            $this->assertGreaterThan(100, $this->find($result, $key)['quantity'], "$key n'est plus à 0.");
        }
        $this->get(route('measurements.show', $measurement))->assertSee('Ouverture 1 (« Velux ») : cotes lues en centimètres, soit 0,78 × 0,98 m.');

        // Cotes en millimètres : l'ouverture couvre tout le pan ; c'est dit en rouge au lieu d'un 0 muet.
        $huge = $this->store(['openings' => [['w' => '780', 'h' => '980', 'count' => '4', 'surface' => '1']], 'materials' => ['ecran' => ['key' => 'ecran', 'on' => '1']]]);
        $this->get(route('measurements.show', $huge))->assertSee('Surface 1 : les ouvertures (305,76 m²) couvrent toute la surface')->assertSee('vérifiez leurs cotes, en mètres.');
    }

    public function test_my_materials_are_not_saved_without_their_quantity(): void
    {
        // Nouveau matériau sans quantité : pas enregistré, le reste l'est, la saisie revient pour la compléter.
        $this->from(route('settings.materials'))->put(route('settings.materials'), [
            'materials' => ['tuile_meca_gm' => ['name' => 'Tuiles GM du dépôt', 'enabled' => '1']],
            'custom' => ['new' => ['name' => 'Clous inox', 'rule' => 'per', 'base' => 'surface:roof', 'unit' => 'u', 'per' => '']],
        ])->assertRedirect(route('settings.materials').'#mes-materiaux')
            ->assertSessionHasErrors(['custom.new' => '« Clous inox » n\'est pas enregistré : indiquez la quantité par m², par ml ou par pièce, sinon le métré compte 1 par défaut.']);
        $this->assertSame([], app(MaterialLibrary::class)->custom());
        $this->assertSame('Tuiles GM du dépôt', app(MaterialLibrary::class)->all()['tuile_meca_gm']['name'], 'Le reste des réglages est enregistré.');
        $this->followRedirects($this->from(route('settings.materials'))->put(route('settings.materials'), ['custom' => ['new' => ['name' => 'Clous inox', 'rule' => 'fixed', 'fixed' => '']]]))
            ->assertSee('value="Clous inox"', false)->assertSee('indiquez la quantité par chantier');

        // Complété : enregistré. Puis sa quantité effacée par erreur : l'ancienne reste.
        $this->put(route('settings.materials'), ['custom' => ['new' => ['name' => 'Clous inox', 'rule' => 'per', 'base' => 'surface:roof', 'unit' => 'u', 'per' => '12']]])->assertSessionHasNoErrors();
        $this->put(route('settings.materials'), ['custom' => ['perso_1' => ['name' => 'Clous inox A2', 'rule' => 'per', 'base' => 'surface:roof', 'unit' => 'u', 'per' => '', 'enabled' => '1']]])->assertSessionHasNoErrors();
        $nails = app(MaterialLibrary::class)->all()['perso_1'];
        $this->assertSame(['Clous inox A2', 12.0], [$nails['name'], (float) $nails['per']]);
        // Tuile sans pureau ni largeur utile : refusée aussi.
        $this->put(route('settings.materials'), ['custom' => ['new' => ['name' => 'Tuile sans cotes', 'rule' => 'rows']]])->assertSessionHasErrors('custom.new');
        $this->assertCount(1, app(MaterialLibrary::class)->custom());
    }

    public function test_measurement_prices_are_ttc_without_vat_and_ht_with_vat(): void
    {
        $measurement = $this->store(['materials' => ['tuile_meca_gm' => ['key' => 'tuile_meca_gm', 'on' => '1']], 'extras' => [['name' => 'Bâche', 'qty' => '2', 'unit' => 'u', 'cost' => '35', 'price' => '60']]]);
        app(Settings::class)->set(['metre.materials' => ['tuile_meca_gm' => ['pack' => 240, 'cost' => 25000]]]);

        // Franchise de TVA (pas de TVA) : prix TTC dans le métré et ses réglages.
        app(Settings::class)->set(['vat.regime' => 'franchise']);
        $this->get(route('measurements.edit', $measurement))->assertSee('Prix d\'achat TTC (€ par unité)', false)->assertSee('Prix de vente TTC (€ par unité)')->assertSee('"tax":"TTC"', false);
        $this->get(route('measurements.show', $measurement))->assertSee('vente '.Money::format(12000).' TTC')->assertDontSee(' HT<', false);
        $this->get(route('settings.materials'))->assertSee('Prix de la palette TTC (€)')->assertDontSee('Prix de la palette HT');

        // Entreprise assujettie : HT, comme avant.
        app(Settings::class)->set(['vat.regime' => 'assujetti']);
        $this->get(route('measurements.edit', $measurement))->assertSee('Prix d\'achat HT (€ par unité)', false)->assertSee('"tax":"HT"', false);
        $this->get(route('measurements.show', $measurement))->assertSee('vente '.Money::format(12000).' HT');
        $this->get(route('settings.materials'))->assertSee('Prix de la palette HT (€)');
    }
}
