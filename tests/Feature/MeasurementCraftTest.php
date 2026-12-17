<?php

namespace Tests\Feature;

use App\Models\CatalogItem;
use App\Models\Client;
use App\Models\Measurement;
use App\Models\Quote;
use App\Services\MeasurementCalculator;
use App\Services\Settings;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Métré pensé chantier : oublis signalés, petites pièces comptées d'après la forme du toit,
 * fixation des tuiles, ouvertures avec leurs raccords, diamètre des descentes, chantier
 * difficile, pente minimale de la couverture, dépose de fibrociment.
 */
class MeasurementCraftTest extends TestCase
{
    use RefreshDatabase;

    private function calc(array $data): array
    {
        return app(MeasurementCalculator::class)->calculate($data);
    }

    private function find(array $result, string $key): array
    {
        return collect($result['materials'])->firstWhere('key', $key);
    }

    /** Toit à 2 pans de 12,60 × 5,25 m (au sol) à 35°, faîtage, égouts et rives. */
    private function gable(array $extra = []): array
    {
        return $extra + [
            'margin' => '10',
            'surfaces' => [['type' => 'roof', 'shape' => 'rect', 'label' => 'Pans', 'a' => '12,6', 'h' => '5,25', 'slope' => '35', 'slope_unit' => 'deg', 'count' => '2']],
            'lengths' => [['type' => 'ridge', 'length' => '12,6'], ['type' => 'eaves', 'length' => '12,6', 'count' => '2'], ['type' => 'verge', 'length' => '6,41', 'count' => '4']],
        ];
    }

    public function test_forgotten_items_are_pointed_out_when_the_roof_is_redone(): void
    {
        $r = $this->calc($this->gable([
            'openings' => [
                ['kind' => 'roof_window', 'w' => '0,78', 'h' => '0,98', 'count' => '2', 'surface' => '1'],
                ['kind' => 'chimney', 'w' => '0,6', 'h' => '0,5', 'surface' => '1'],
                ['kind' => 'vent'],
            ],
            'counts' => ['downpipes' => '2'],
            'materials' => [['key' => 'tuile_meca_gm'], ['key' => 'tuiles_rive'], ['key' => 'gouttiere']],
        ]));
        $this->assertSame([
            'Oubli ? Faîtage : 12,6 ml mesurés, sans matériau ni prestation (faîtières, closoir…).',
            'Oubli ? Solin : 2,2 ml mesurés, sans matériau ni prestation (bande de solin…).',
            'Oubli ? Fenêtres de toit : 2, « Raccords de fenêtre de toit » n\'est pas coché.',
            'Oubli ? Cheminées : 1, « Abergements de cheminée » n\'est pas coché.',
            'Oubli ? Sorties de toit : 1, « Tuiles à douille (sorties de toit) » n\'est pas coché.',
            'Oubli ? Abouts de faîtage : 2, « Abouts de faîtage » n\'est pas coché.',
            'Oubli ? Descentes : 2 à poser, « Tuyau de descente » n\'est pas coché.',
        ], $r['notes']);

        // Tout est prévu (une prestation au ml de faîtage couvre aussi le faîtage) : plus d'oubli.
        $r = $this->calc($this->gable([
            'openings' => [['kind' => 'roof_window', 'w' => '0,78', 'h' => '0,98', 'surface' => '1'], ['kind' => 'chimney', 'w' => '0,6', 'h' => '0,5', 'surface' => '1']],
            'counts' => ['downpipes' => '2'],
            'materials' => [['key' => 'tuile_meca_gm'], ['key' => 'tuiles_rive'], ['key' => 'abouts_faitage'], ['key' => 'raccords_fenetre'], ['key' => 'abergements'], ['key' => 'bande_solin'], ['key' => 'gouttiere'], ['key' => 'descente']],
            'services' => [['catalog_item_id' => '7', 'basis' => 'length:ridge']],
        ]));
        $this->assertSame(['« Tuyau de descente » : quantité 0, aucune longueur « Descente » saisie.'], $r['notes'], 'Seule reste la descente sans longueur (hauteur des murs).');

        // Démoussage seulement (pas de couverture refaite) : pas de liste d'oublis.
        $this->assertSame([], $this->calc($this->gable(['materials' => [['key' => 'demoussant']], 'openings' => [['kind' => 'chimney', 'w' => '0,6', 'h' => '0,5', 'surface' => '1']]]))['notes']);

        // Gouttière sans aucune descente.
        $r = $this->calc(['lengths' => [['type' => 'eaves', 'length' => '12']], 'materials' => [['key' => 'gouttiere'], ['key' => 'crochets']]]);
        $this->assertSame(['Oubli ? Gouttière sans descente : ajoutez une longueur « Descente » (ou le nombre de descentes).'], $r['notes']);

        // Dépose seule : la couverture est refaite, les rives sont signalées.
        $r = $this->calc($this->gable(['removal' => ['kind' => 'tuile_meca'], 'materials' => [['key' => 'faitieres']]]));
        $this->assertContains('Oubli ? Rive : 25,64 ml mesurés, sans matériau ni prestation (tuiles de rive ou bande de rive…).', $r['notes']);
    }

    public function test_small_pieces_follow_the_shape_of_the_roof(): void
    {
        $counts = fn (array $lengths, array $given = []) => $this->calc(['lengths' => $lengths, 'counts' => $given])['counts'];
        // 2 pans : deux abouts de faîtage.
        $c = $counts([['type' => 'ridge', 'length' => '10']]);
        $this->assertSame([2, 0, 0], [$c['ridge_ends'], $c['hip_meets'], $c['hip_ends']]);
        // 4 pans : deux rencontres, quatre abouts d'arêtier, pas d'about de faîtage.
        $c = $counts([['type' => 'ridge', 'length' => '4'], ['type' => 'hip', 'length' => '6,87', 'count' => '4']]);
        $this->assertSame([0, 2, 4], [$c['ridge_ends'], $c['hip_meets'], $c['hip_ends']]);
        // Croupe d'un seul côté : une rencontre, un about de faîtage.
        $c = $counts([['type' => 'ridge', 'length' => '6'], ['type' => 'hip', 'length' => '5', 'count' => '2']]);
        $this->assertSame([1, 1, 2], [$c['ridge_ends'], $c['hip_meets'], $c['hip_ends']]);
        // Pyramide : une rencontre à 4 voies.
        $c = $counts([['type' => 'hip', 'length' => '6', 'count' => '4']]);
        $this->assertSame([0, 1, 4], [$c['ridge_ends'], $c['hip_meets'], $c['hip_ends']]);
        // Nombres saisis : gardés.
        $c = $counts([['type' => 'ridge', 'length' => '10']], ['ridge_ends' => '3', 'hip_meets' => '0']);
        $this->assertSame([3, 0], [$c['ridge_ends'], $c['hip_meets']]);

        // Pièce que ce toit n'a pas (about de faîtage sur 4 pans) : quantité 0 sans alerte.
        $r = $this->calc(['surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '10', 'h' => '4']], 'lengths' => [['type' => 'ridge', 'length' => '4'], ['type' => 'hip', 'length' => '6', 'count' => '4']], 'materials' => [['key' => 'abouts_faitage'], ['key' => 'rencontres']]]);
        $this->assertSame(0.0, $this->find($r, 'abouts_faitage')['quantity']);
        $this->assertSame(2.0, $this->find($r, 'rencontres')['quantity']);
        $this->assertSame([], $r['notes']);
        // Fonds saisis à 0 (gouttière tout autour) : pas d'alerte non plus.
        $r = $this->calc(['lengths' => [['type' => 'eaves', 'length' => '40'], ['type' => 'downpipe', 'length' => '3']], 'counts' => ['ends' => '0'], 'materials' => [['key' => 'fonds'], ['key' => 'gouttiere'], ['key' => 'descente']]]);
        $this->assertSame([], $r['notes']);

        // Bande d'égout, peigne, crapaudines : à la longueur d'égout et au nombre de descentes.
        $r = $this->calc($this->gable(['counts' => ['downpipes' => '2'], 'materials' => [['key' => 'bande_egout'], ['key' => 'peigne_egout'], ['key' => 'crapaudines']]]));
        $this->assertSame([27.72, 14], [$this->find($r, 'bande_egout')['quantity'], $this->find($r, 'bande_egout')['packs']]);
        $this->assertSame(28, $this->find($r, 'peigne_egout')['packs']);
        $this->assertSame(2.0, $this->find($r, 'crapaudines')['quantity']);
    }

    public function test_verge_tiles_are_split_left_and_right_and_tiles_are_fixed_by_the_chosen_rule(): void
    {
        $r = $this->calc($this->gable(['materials' => [['key' => 'tuile_meca_gm'], ['key' => 'tuiles_rive'], ['key' => 'fixations_tuiles', 'fixing' => 'half']]]));
        $verge = $this->find($r, 'tuiles_rive');
        $this->assertSame(72.0, $verge['quantity']);    // 25,64 ml ÷ 0,40 + 10 % = 70,5 → 71 → 72 (autant de gauches que de droites)
        $this->assertStringEndsWith('36 gauches et 36 droites', $verge['detail']);

        $fixings = $this->find($r, 'fixations_tuiles');
        $this->assertSame('fixing', $fixings['follows']);
        // 2 × 17 rangs × 51 tuiles = 1 734 tuiles ; rives 25,64 ÷ 0,40 → 65 ; égout 25,2 ÷ 0,25 → 101 ; sous le faîtage 2 × 12,6 ÷ 0,25 → 101 ;
        // 1 tuile sur 2 des 1 532 autres → 766 ; 1 033 + 10 % → 1 137.
        $this->assertSame(1137.0, $fixings['quantity']);
        $this->assertSame(5, $fixings['packs']);
        $this->assertSame("rives 65 + égout 101 + faîtage, arêtiers et noues 101 + 1 tuile sur 2 ailleurs 766 = 1\u{202F}033 (Tuiles mécaniques grand moule) + 10 % de marge", $fixings['detail']);

        $rule = fn (string $fixing) => $this->find($this->calc($this->gable(['margin' => '0', 'materials' => [['key' => 'tuile_meca_gm'], ['key' => 'fixations_tuiles', 'fixing' => $fixing]]])), 'fixations_tuiles')['quantity'];
        $this->assertSame(267.0, $rule(''));            // rives, égout et faîtage seulement
        $this->assertSame(778.0, $rule('third'));       // + 1 532 ÷ 3 → 511
        $this->assertSame(1799.0, $rule('all'));        // 1 734 tuiles + 65 tuiles de rive
        $this->assertSame(267.0, $rule('n\'importe quoi'));

        // Plaques en bac acier : pas de tuile, la valeur au m² des réglages sert.
        $r = $this->calc($this->gable(['margin' => '0', 'materials' => [['key' => 'bac_acier'], ['key' => 'fixations_tuiles']]]));
        $this->assertNull($this->find($r, 'fixations_tuiles')['follows']);
    }

    public function test_roof_openings_count_their_flashings_and_downpipes_get_a_diameter(): void
    {
        $r = $this->calc($this->gable([
            'openings' => [
                ['kind' => 'roof_window', 'w' => '0,78', 'h' => '0,98', 'count' => '2', 'surface' => '1'],
                ['kind' => 'chimney', 'w' => '0,6', 'h' => '0,5', 'count' => '2', 'surface' => '1'],
                ['kind' => 'vent', 'count' => '3'],
            ],
            'counts' => ['downpipes' => '2'],
            'materials' => [['key' => 'raccords_fenetre'], ['key' => 'abergements'], ['key' => 'tuiles_douille'], ['key' => 'bande_solin']],
        ]));
        $this->assertSame([2, 2, 3], [$r['counts']['roof_windows'], $r['counts']['chimneys'], $r['counts']['vents']]);
        $this->assertSame(4.4, $r['by_length']['flashing']);    // 2 cheminées × 2 × (0,60 + 0,50)
        $this->assertSame(2.13, $r['surfaces'][0]['openings']); // fenêtres et cheminées déduites, pas les sorties de toit
        $this->assertSame([2.0, 2.0, 3.0, 4.84], [$this->find($r, 'raccords_fenetre')['quantity'], $this->find($r, 'abergements')['quantity'], $this->find($r, 'tuiles_douille')['quantity'], $this->find($r, 'bande_solin')['quantity']]);

        // 159,38 m² de toit (130,53 m² en plan) pour 2 descentes : 65 m² chacune → Ø 100 (78,5 cm²).
        $this->assertSame(['plan' => 130.53, 'per' => 65.27, 'diameter' => 100], $r['downpipe']);
        $this->assertSame(80, $this->calc($this->gable(['counts' => ['downpipes' => '3']]))['downpipe']['diameter']);
        $this->assertNull($this->calc($this->gable(['counts' => ['downpipes' => '1']]))['downpipe']['diameter'], 'Plus de 113 m² par descente : en ajouter une.');
        $this->assertNull($this->calc($this->gable(['counts' => ['downpipes' => '0']]))['downpipe']);
    }

    public function test_common_doors_and_windows_are_added_in_one_tap(): void
    {
        $this->actingAs($this->admin());
        $this->get(route('measurements.create'))->assertOk()
            ->assertSee("Ajouter d'un geste, déduit de", false)->assertSee('data-quick-surface', false)
            ->assertSee('data-quick-opening data-kind="" data-label="Fenêtre" data-w="1,2" data-h="1,35"', false)
            ->assertSee('data-kind="" data-label="Porte" data-w="0,9" data-h="2,15"', false)
            ->assertSee('data-kind="" data-label="Porte-fenêtre" data-w="1,2" data-h="2,15"', false)
            ->assertSee('data-kind="" data-label="Porte de garage" data-w="2,4" data-h="2"', false)
            ->assertSee('data-kind="roof_window" data-label="Fenêtre de toit" data-w="0,78" data-h="0,98"', false)
            ->assertSee('<span class="muted">120×135</span>', false);

        // Ce que les boutons ajoutent : 2 fenêtres et une porte déduites de la façade (10 × 2,50 m).
        $r = $this->calc([
            'surfaces' => [['type' => 'wall', 'shape' => 'rect', 'label' => 'Façade sud', 'a' => '10', 'h' => '2,5', 'count' => '1']],
            'openings' => [
                ['kind' => '', 'label' => 'Fenêtre', 'w' => '1,2', 'h' => '1,35', 'count' => '2', 'surface' => '1'],
                ['kind' => '', 'label' => 'Porte', 'w' => '0,9', 'h' => '2,15', 'count' => '1', 'surface' => '1'],
            ],
        ]);
        $this->assertSame(5.18, $r['surfaces'][0]['openings']);   // 2 × 1,62 + 1,935
        $this->assertSame(19.82, $r['by_surface']['wall']);
    }

    public function test_a_difficult_site_adds_time_and_a_plus_value_in_the_quote(): void
    {
        $this->actingAs($this->admin());
        app(Settings::class)->set(['metre.difficulty' => ['steep' => 15, 'high' => 10, 'access' => 25]]);
        $item = CatalogItem::query()->create(['name' => 'Réfection de couverture', 'unit' => 'm²', 'unit_price' => 6000, 'vat_rate' => 1000, 'is_active' => true]);
        $client = Client::factory()->create();
        $this->post(route('measurements.store'), [
            'title' => 'Toit raide', 'client_id' => $client->id, 'margin' => '0',
            'surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '10', 'h' => '5', 'count' => '2']],
            'services' => [['catalog_item_id' => (string) $item->id, 'basis' => 'surface:roof', 'hours' => '0,5']],
            'difficulty' => ['steep' => '1', 'access' => '1'],
            'team' => '2', 'day_hours' => '7',
        ])->assertSessionHasNoErrors();
        $measurement = Measurement::query()->latest('id')->firstOrFail();
        $this->assertSame(['steep' => '1', 'high' => '', 'access' => '1'], $measurement->data['difficulty']);

        $r = $this->calc($measurement->data);
        $this->assertSame([50.0, 70.0, 40.0, ['pente forte', 'accès difficile']], [$r['time']['base_hours'], $r['time']['hours'], $r['time']['extra'], $r['time']['extra_labels']]);
        $this->assertSame(5.0, $r['time']['days']);

        $this->get(route('measurements.show', $measurement))->assertOk()
            ->assertSee('Plus-value pour difficulté (+40 %)')->assertSee(Money::format(240000))
            ->assertSee('50 h + 40 % (pente forte, accès difficile)');

        $this->post(route('measurements.quote', $measurement), ['with_services' => '1', 'with_materials' => '0', 'with_difficulty' => '1'])->assertRedirect();
        $quote = Quote::query()->latest('id')->firstOrFail();
        $line = $quote->lines()->where('title', 'Plus-value pour difficulté du chantier')->firstOrFail();
        $this->assertSame([240000, 1000, 'forfait'], [$line->unit_price, $line->vat_rate, $line->unit]);
        $this->assertSame('Pente forte, accès difficile : +40 % sur la main d\'œuvre', $line->description);

        $this->post(route('measurements.quote', $measurement), ['with_services' => '1', 'with_materials' => '0', 'with_difficulty' => '0'])->assertRedirect();
        $this->assertFalse(Quote::query()->latest('id')->firstOrFail()->lines()->where('title', 'Plus-value pour difficulté du chantier')->exists());

        // Réglages : les pourcentages se modifient (0 = pas de majoration).
        $this->get(route('settings.materials'))->assertOk()->assertSee('Difficulté du chantier')->assertSee('Accès difficile (rue étroite, cour, toiture fragile…) (+ %)', false);
    }

    public function test_minimum_slope_and_fibre_cement_removal_raise_warnings(): void
    {
        $this->actingAs($this->admin());
        // Réglages : la pente minimale se garde pour une couverture seulement.
        $this->put(route('settings.materials'), ['materials' => ['tuile_meca_gm' => ['enabled' => '1', 'min_slope' => '80'], 'gouttiere' => ['enabled' => '1', 'min_slope' => '30']]])->assertSessionHasNoErrors();
        $materials = app(Settings::class)->get('metre.materials');
        $this->assertEquals(80, $materials['tuile_meca_gm']['min_slope']);
        $this->assertNull($materials['gouttiere']['min_slope']);

        // Pans à 35° = 70 %, sous les 80 % réglés.
        $r = $this->calc($this->gable(['materials' => [['key' => 'tuile_meca_gm']]]));
        $this->assertSame(['« Tuiles mécaniques grand moule » : pente minimale 80 % (réglages) ; en dessous : « Pans » (70 %). Vérifiez la notice du fabricant (écran, recouvrement) ou choisissez une autre couverture.'], $r['warnings']);
        $this->assertSame([], $this->calc($this->gable(['materials' => [['key' => 'tuile_plate']]]))['warnings'], 'Pas de pente minimale réglée : pas d\'alerte.');

        $r = $this->calc($this->gable(['removal' => ['kind' => 'fibrociment', 'kg' => '']]));
        $this->assertSame(2746.0, $r['removal']['weight']);   // 161,51 m² × 17 kg
        $this->assertStringStartsWith('Fibrociment : les plaques posées avant juillet 1997 peuvent contenir de l\'amiante.', $r['warnings'][0]);

        $client = Client::factory()->create();
        $item = CatalogItem::query()->create(['name' => 'Dépose', 'unit' => 'm²', 'unit_price' => 1500, 'vat_rate' => 1000, 'is_active' => true]);
        $measurement = Measurement::query()->create(['client_id' => $client->id, 'title' => 'Hangar', 'data' => $this->gable([
            'removal' => ['kind' => 'fibrociment', 'kg' => ''],
            'services' => [['catalog_item_id' => (string) $item->id, 'basis' => 'surface:roof']],
        ])]);
        $this->get(route('measurements.show', $measurement))->assertOk()->assertSee('alert alert-warning small measure-warning', false)->assertSee('Repérage amiante avant travaux obligatoire');
        $this->post(route('measurements.quote', $measurement), ['with_services' => '1'])->assertRedirect();
        $this->assertSame('environ 2,7 t de plaques fibrociment (≈ 2,5 m³, 3 big bags ou 1 benne de 8 m³), en filière amiante si les plaques en contiennent (repérage avant travaux)', Quote::query()->latest('id')->value('waste_estimate'));
    }

    public function test_the_form_offers_the_new_fields_and_keeps_them(): void
    {
        $this->actingAs($this->admin());
        $this->get(route('measurements.create'))->assertOk()
            ->assertSee('Pièces comptées')->assertSee('Abouts de faîtage')->assertSee('Rencontres d&#039;arêtiers', false)
            ->assertSee('Difficulté du chantier')->assertSee('Pente forte (plus de 45°)')
            ->assertSee('Tuiles fixées')->assertSee('Et 1 tuile sur 2 ailleurs')
            ->assertSee('data-opening-kind', false)->assertSee('Fenêtre de toit')->assertSee('Sortie de toit (ventilation)')
            ->assertSee('Plaques fibrociment (amiante possible)')
            ->assertSee('"openingCounts":{"roof_window":"roof_windows","chimney":"chimneys","vent":"vents"}', false)
            ->assertSee('value="flashing"', false)->assertSee('>Solin</option>', false);

        $client = Client::factory()->create();
        $this->post(route('measurements.store'), [
            'title' => 'Ouvertures', 'client_id' => $client->id,
            'surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '10', 'h' => '5', 'count' => '1']],
            'openings' => [['kind' => 'chimney', 'label' => 'Conduit', 'w' => '0,6', 'h' => '0,5', 'count' => '1', 'surface' => '1'], ['kind' => 'garage', 'w' => '1', 'h' => '1', 'surface' => '1']],
            'materials' => ['fixations_tuiles' => ['key' => 'fixations_tuiles', 'on' => '1', 'fixing' => 'third'], 'tuile_meca_gm' => ['key' => 'tuile_meca_gm', 'on' => '1', 'fixing' => 'all']],
        ])->assertSessionHasNoErrors();
        $data = Measurement::query()->latest('id')->firstOrFail()->data;
        $this->assertSame(['chimney', ''], array_column($data['openings'], 'kind'), 'Type inconnu : ouverture simple.');
        $this->assertSame('third', collect($data['materials'])->firstWhere('key', 'fixations_tuiles')['fixing']);
        $this->assertArrayNotHasKey('fixing', collect($data['materials'])->firstWhere('key', 'tuile_meca_gm'));
    }
}
