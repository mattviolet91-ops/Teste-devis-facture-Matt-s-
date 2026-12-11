<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Intervention;
use App\Models\Measurement;
use App\Models\Photo;
use App\Models\Quote;
use App\Models\User;
use App\Models\Worksite;
use App\Services\RoadPermits;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Repères avant d'envoyer un devis : prix au m² comparé aux devis acceptés, déclaration
 * préalable, secteur protégé (service public de l'IGN) ; autorisation de voirie avant un chantier.
 */
class QuoteInsightsTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private Worksite $worksite;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->admin());
        $this->client = Client::factory()->create();
        $this->worksite = Worksite::factory()->create(['client_id' => $this->client->id, 'address' => '3 rue des Tuiles', 'postal_code' => '91300', 'city' => 'Massy', 'roof_type' => 'tuile_mecanique']);
    }

    /** Toit de 100 m² (2 pans de 10 × 5 m) et les matériaux donnés. */
    private function measurement(array $materials, array $extra = []): Measurement
    {
        return Measurement::query()->create(['client_id' => $this->client->id, 'worksite_id' => $this->worksite->id, 'title' => 'Métré', 'data' => $extra + [
            'margin' => '0',
            'surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '10', 'h' => '5', 'count' => '2']],
            'materials' => array_map(fn ($key) => ['key' => $key], $materials),
        ]]);
    }

    private function quote(?Measurement $measurement, string $euros, string $status = 'draft'): Quote
    {
        $this->post(route('quotes.store'), [
            'client_id' => $this->client->id, 'worksite_id' => $this->worksite->id, 'title' => 'Toiture', 'validity_days' => 30,
            'lines' => [['type' => 'item', 'title' => 'Travaux de couverture', 'quantity' => '1', 'unit' => 'forfait', 'unit_price' => $euros]],
        ])->assertSessionHasNoErrors();
        $quote = Quote::query()->latest('id')->firstOrFail();
        $quote->forceFill(['measurement_id' => $measurement?->id, 'status' => $status, 'accepted_at' => $status === 'accepted' ? now() : null])->save();

        return $quote;
    }

    public function test_price_per_square_metre_is_compared_with_accepted_quotes_of_the_same_kind(): void
    {
        $this->quote($this->measurement(['tuile_meca_gm']), '9000', 'accepted');
        $this->quote($this->measurement(['tuile_plate'], ['removal' => ['kind' => 'tuile_meca']]), '11000', 'accepted');
        $this->quote($this->measurement(['demoussant']), '2000', 'accepted');   // traitement : pas comparé
        $draft = $this->quote($this->measurement(['tuile_meca_gm']), '7000');

        $this->get(route('quotes.show', $draft))->assertOk()
            ->assertSee('Prix au m² de toiture')->assertSee(Money::format(7000).' HT par m²')
            ->assertSee('100 m² de toiture, réfection de couverture')
            ->assertSee('Vos devis acceptés du même genre : '.Money::format(9000).' à '.Money::format(11000).' HT par m²')
            ->assertSee('(médiane '.Money::format(10000).', 2 devis)', false)
            ->assertSee('En dessous de vos prix habituels');

        // À partir de 4 devis acceptés : la moitié du milieu, sans le devis atypique (3 €/m²).
        $this->quote($this->measurement(['tuile_meca_gm']), '300', 'accepted');
        $this->quote($this->measurement(['tuile_meca_gm']), '10000', 'accepted');
        $this->get(route('quotes.show', $draft))->assertOk()
            ->assertSee('le plus souvent entre '.Money::format(9000).' et '.Money::format(10000).' HT par m²')
            ->assertSee('(médiane '.Money::format(9500).', 4 devis)', false);

        // Traitement de toiture : un seul devis accepté comparable, pas encore de fourchette.
        $this->get(route('quotes.show', $this->quote($this->measurement(['demoussant', 'hydrofuge']), '2500')))->assertOk()
            ->assertSee('traitement ou peinture de toiture')->assertSee('La comparaison viendra avec vos devis acceptés');

        // Sans métré relié : pas de prix au m².
        $this->get(route('quotes.show', $this->quote(null, '5000')))->assertOk()->assertDontSee('Prix au m² de toiture');

        // Un commercial ne voit pas les prix des autres devis.
        $seller = User::factory()->create(['role' => 'commercial']);
        $own = $this->quote($this->measurement(['tuile_meca_gm']), '8000');
        $own->forceFill(['created_by' => $seller->id])->save();
        $this->actingAs($seller)->get(route('quotes.show', $own))->assertOk()->assertDontSee('Prix au m² de toiture');
    }

    public function test_a_change_of_look_calls_for_a_planning_declaration(): void
    {
        $quote = $this->quote($this->measurement(['bac_acier', 'peinture_facade'], [
            'surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '10', 'h' => '5', 'count' => '2'], ['type' => 'wall', 'shape' => 'rect', 'a' => '10', 'h' => '3']],
        ]), '9000');
        $this->get(route('quotes.show', $quote))->assertOk()
            ->assertSee('Déclaration préalable à prévoir')
            ->assertSee('nouvelle couverture (tuile mécanique → bac acier) ; peinture (si la couleur change)')
            ->assertSee('1 mois d\'instruction, 2 mois en secteur protégé', false);

        // Même couverture que l'existante : rien à déclarer… sauf une simulation de couleur jointe.
        $same = $this->quote($this->measurement(['tuile_meca_gm']), '9000');
        $this->get(route('quotes.show', $same))->assertOk()->assertDontSee('Déclaration préalable à prévoir')->assertSee('Vérifier le secteur protégé');
        $photo = Photo::query()->forceCreate(['client_id' => $this->client->id, 'worksite_id' => $this->worksite->id, 'category' => 'simulation', 'path' => 'photos/x.jpg', 'thumb_path' => 'photos/x-thumb.jpg']);
        $same->photos()->attach($photo->id, ['position' => 1]);
        $this->get(route('quotes.show', $same))->assertOk()->assertSee('simulation de couleur jointe (si la couleur change)');
    }

    public function test_protected_sector_is_checked_with_the_public_ign_services(): void
    {
        Http::fake([
            'data.geopf.fr/*' => Http::response(['features' => [['geometry' => ['type' => 'Point', 'coordinates' => [2.2745, 48.7301]], 'properties' => ['label' => '3 Rue des Tuiles 91300 Massy', 'score' => 0.92]]]]),
            'apicarto.ign.fr/*' => Http::response(['type' => 'FeatureCollection', 'features' => [
                ['properties' => ['suptype' => 'ac1', 'nomsuplitt' => 'Ã‰glise Sainte-Marie-Madeleine']],
                ['properties' => ['suptype' => 'ac1', 'nomsuplitt' => 'Ã‰glise Sainte-Marie-Madeleine']],
                ['properties' => ['suptype' => 't1', 'nomsuplitt' => 'Voie ferrée']],
            ]]),
        ]);
        $quote = $this->quote($this->measurement(['tuile_meca_gm']), '9000');

        $this->post(route('quotes.urbanism', $quote))->assertRedirect(route('quotes.show', $quote).'#urbanisme')
            ->assertSessionHas('status', 'Chantier en secteur protégé : voir « Urbanisme ».');
        $this->get(route('quotes.show', $quote))->assertOk()
            ->assertSee('En secteur protégé')->assertSee('Monument historique ou ses abords — Église Sainte-Marie-Madeleine')
            ->assertDontSee('Voie ferrée')->assertSee('Vérifier à nouveau');

        // L'adresse va seulement au service d'adresses ; le service des servitudes reçoit le point.
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'data.geopf.fr/geocodage/search') && $r['q'] === '3 rue des Tuiles, 91300 Massy');
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'apicarto.ign.fr/api/gpu/assiette-sup-s')
            && $r['geom'] === '{"type":"Point","coordinates":[2.2745,48.7301]}' && ! str_contains($r->url(), 'Tuiles'));
    }

    public function test_protected_sector_check_handles_unknown_addresses_and_outages(): void
    {
        $quote = $this->quote($this->measurement(['tuile_meca_gm']), '9000');
        $mode = 'unknown';
        Http::fake(function (HttpRequest $request) use (&$mode) {
            return match (true) {
                $mode === 'down' => Http::response('Erreur', 500),
                $mode === 'unknown' => Http::response(['features' => [['geometry' => ['coordinates' => [2.0, 48.0]], 'properties' => ['score' => 0.2]]]]),
                str_contains($request->url(), 'data.geopf.fr') => Http::response(['features' => [['geometry' => ['coordinates' => [2.0, 48.0]], 'properties' => ['label' => '5 Rue Neuve 91300 Massy', 'score' => 0.9]]]]),
                default => Http::response(['type' => 'FeatureCollection', 'features' => []]),
            };
        });
        $this->post(route('quotes.urbanism', $quote))->assertSessionHas('status', 'Secteur protégé : vérification impossible.');
        $this->get(route('quotes.show', $quote))->assertSee('Adresse du chantier introuvable');

        $this->worksite->update(['address' => '5 rue Neuve']);
        $mode = 'down';
        $this->post(route('quotes.urbanism', $quote->fresh()))->assertSessionHas('status', 'Secteur protégé : vérification impossible.');
        $this->get(route('quotes.show', $quote))->assertSee('Vérification impossible pour le moment');

        $mode = 'ok';
        $this->post(route('quotes.urbanism', $quote->fresh()))->assertSessionHas('status', 'Aucun secteur protégé trouvé à cette adresse.');
        $this->get(route('quotes.show', $quote))->assertSee('Aucun secteur protégé trouvé (adresse reconnue : 5 Rue Neuve 91300 Massy)', false);
    }

    public function test_road_permit_is_recalled_three_weeks_before_a_site_with_a_skip_or_scaffolding(): void
    {
        $quote = $this->quote($this->measurement(['tuile_meca_gm'], [
            'scaffolds' => [['label' => 'Façade rue', 'length' => '12', 'height' => '6', 'count' => '1']],
            'removal' => ['kind' => 'tuile_meca', 'kg' => ''],
        ]), '9000', 'accepted');
        $site = Intervention::query()->create(['kind' => 'chantier', 'client_id' => $this->client->id, 'quote_id' => $quote->id, 'title' => 'Réfection Massy',
            'starts_on' => today()->addDays(10), 'ends_on' => today()->addDays(12), 'status' => 'planned', 'user_id' => auth()->id()]);
        $later = Intervention::query()->create(['kind' => 'chantier', 'client_id' => $this->client->id, 'quote_id' => $quote->id, 'title' => 'Chantier lointain',
            'starts_on' => today()->addDays(40), 'ends_on' => today()->addDays(41), 'status' => 'planned', 'user_id' => auth()->id()]);

        // Le chantier dans 40 jours n'est pas encore rappelé (il reste dans « Prochains rendez-vous »).
        $this->get(route('dashboard'))->assertOk()->assertSee('Autorisations de voirie à demander')->assertSee('planning/'.$site->id.'#voirie', false)->assertDontSee('planning/'.$later->id.'#voirie', false);
        $this->get(route('planning.show', $site))->assertOk()->assertSee('Autorisation de voirie')->assertSee('À demander')
            ->assertSee('échafaudage (12 ml de façade), benne pour la dépose (1 × 8 m³)');

        $this->post(route('planning.road-permit', $site), ['state' => 'done'])->assertSessionHas('status', 'Autorisation de voirie notée comme demandée.');
        $this->assertSame('done', app(RoadPermits::class)->state($site));
        $this->get(route('dashboard'))->assertDontSee('Autorisations de voirie à demander');
        $this->get(route('planning.show', $site))->assertSee('Demandée')->assertSee('Remettre le rappel');
        $this->post(route('planning.road-permit', $site), ['state' => ''])->assertSessionHas('status', 'Rappel de l\'autorisation de voirie remis.');
        $this->assertNull(app(RoadPermits::class)->state($site));

        // Un commercial ne modifie pas le chantier du gérant.
        $seller = User::factory()->create(['role' => 'commercial']);
        $this->actingAs($seller)->post(route('planning.road-permit', $site), ['state' => 'skip'])->assertForbidden();

        // Démoussage sans échafaudage ni dépose : pas de rappel.
        $plain = $this->actingAs(User::query()->where('role', 'admin')->firstOrFail())->quote($this->measurement(['demoussant']), '2000', 'accepted');
        $small = Intervention::query()->create(['kind' => 'chantier', 'client_id' => $this->client->id, 'quote_id' => $plain->id, 'title' => 'Démoussage',
            'starts_on' => today()->addDays(5), 'ends_on' => today()->addDays(5), 'status' => 'planned', 'user_id' => auth()->id()]);
        $this->assertSame([], app(RoadPermits::class)->reasons($small));
        $this->assertSame([$site->id], app(RoadPermits::class)->upcoming(auth()->user())->pluck('intervention.id')->all());
        $this->assertNotNull($later);
    }
}
