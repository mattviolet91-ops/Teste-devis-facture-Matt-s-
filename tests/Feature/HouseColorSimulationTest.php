<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Measurement;
use App\Models\Photo;
use App\Models\Quote;
use App\Models\User;
use App\Models\Worksite;
use App\Services\PhotoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Simulation de couleur sur la maison en 3D : la maison du métré, coloriée avec le nuancier Unikalo. */
class HouseColorSimulationTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private Worksite $worksite;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->client = Client::factory()->create(['last_name' => 'Martin']);
        $this->worksite = Worksite::factory()->for($this->client)->create();
        $this->actingAs($this->admin());
    }

    private function measurement(array $house = ['kind' => 'hip4', 'length' => 12, 'width' => 9, 'wallHeight' => 3, 'slope' => 30, 'slopeUnit' => 'deg', 'overhang' => 0.4, 'source' => 'modele']): Measurement
    {
        $this->post(route('measurements.store'), [
            'title' => 'Maison Martin', 'client_id' => $this->client->id, 'worksite_id' => $this->worksite->id, 'margin' => '10',
            'surfaces' => [['type' => 'wall', 'shape' => 'rect', 'label' => 'Façades (long pans)', 'a' => '12', 'h' => '3', 'count' => '2']],
            'openings' => [['kind' => '', 'label' => 'Porte', 'w' => '0,9', 'h' => '2,15', 'count' => '1', 'surface' => '1']],
            'materials' => ['ardoise' => ['key' => 'ardoise', 'on' => '1']],
            'house' => json_encode($house),
        ])->assertSessionHasNoErrors();

        return Measurement::query()->latest('id')->firstOrFail();
    }

    public function test_put_in_colours_opens_the_house_of_the_measurement_in_3d(): void
    {
        $m = $this->measurement();

        $page = $this->get(route('photos.simulator', ['client' => $this->client->id, 'metre' => $m->id]))->assertOk();
        $page->assertSee('data-mode="3d"', false)
            ->assertSee(['Sur une photo', 'Maison 3D', 'Métré : Maison Martin', 'Nuancier Unikalo', 'Soubassement'])
            ->assertSee('data-house-selected="'.$m->id.'"', false)
            ->assertSee('&quot;kind&quot;:&quot;hip4&quot;', false)
            ->assertSee('&quot;label&quot;:&quot;Porte&quot;', false)
            ->assertSee('&quot;covering&quot;:&quot;ardoise&quot;', false)
            ->assertSee('data-h3d-covering', false)
            ->assertSeeInOrder(['js/house3d-core.js', 'js/house3d-mesh.js', 'js/house3d.js', 'js/house3d-sim.js']);
        // La page du métré : la couverture cochée (ardoises) pour la 3D, et les matériaux de couverture connus.
        $this->get(route('measurements.show', $m))->assertOk()
            ->assertSee('data-covering="ardoise"', false)
            ->assertSee('&quot;bac_acier&quot;:&quot;bac_acier&quot;', false);

        // Sans métré : le choix « Maison 3D » est là, la maison type se règle sur place ; sur la photo d'un client, non.
        $this->get(route('photos.simulator'))->assertOk()->assertSee('data-mode="photo"', false)->assertSee('Maison 3D')->assertSee('data-h3d="kind"', false);
        $photo = app(PhotoService::class)->store(UploadedFile::fake()->image('maison.jpg', 800, 600), $this->client, $this->worksite, 'avant', 'Maison');
        $this->get(route('photos.simulate', $photo))->assertOk()->assertDontSee('data-sim-mode="3d"', false)->assertDontSee('js/house3d-sim.js');
    }

    public function test_the_coloured_house_is_saved_alone_and_never_in_the_quote_pdf(): void
    {
        $this->post(route('quotes.store'), [
            'client_id' => $this->client->id, 'worksite_id' => $this->worksite->id, 'validity_days' => 30,
            'lines' => [['type' => 'item', 'title' => 'Peinture de toiture', 'quantity' => '1', 'unit_price' => '4000']],
        ])->assertSessionHasNoErrors();
        $quote = Quote::query()->firstOrFail();

        $this->postJson(route('photos.simulator.store'), [
            'mode' => '3d', 'client_id' => $this->client->id, 'worksite_id' => $this->worksite->id, 'quote_id' => $quote->id,
            'image' => UploadedFile::fake()->image('maison.jpg', 1400, 1000),
            'caption' => 'Maison 3D — Toiture : RAL 7016 Gris anthracite · Façade : RAL 1015 Ivoire clair',
        ])->assertCreated()->assertJson(['url' => route('photos.worksite', $this->worksite).'#photo-'.Photo::query()->latest('id')->value('id')]);

        $this->assertSame(1, Photo::query()->count(), 'Pas de photo d\'origine pour la 3D.');
        $copy = Photo::query()->firstOrFail();
        $this->assertSame(['simulation', $this->client->id, $this->worksite->id], [$copy->category, $copy->client_id, $copy->worksite_id]);
        $this->assertStringStartsWith('Maison 3D — Toiture : RAL 7016', $copy->caption);
        $this->assertSame(0, $quote->photos()->count(), 'La maison 3D ne va pas dans le PDF du devis.');

        // Sans « mode 3d », la photo d'origine reste obligatoire.
        $this->postJson(route('photos.simulator.store'), ['client_id' => $this->client->id, 'image' => UploadedFile::fake()->image('s.jpg', 800, 600)])
            ->assertUnprocessable()->assertJsonValidationErrors('original');
    }

    public function test_a_commercial_only_sees_the_houses_of_their_own_measurements(): void
    {
        $theirs = $this->measurement();
        $this->actingAs(User::factory()->create(['role' => 'commercial']));

        $this->get(route('photos.simulator', ['client' => $this->client->id, 'metre' => $theirs->id]))->assertOk()
            ->assertDontSee('Métré : Maison Martin')
            ->assertSee('data-mode="photo"', false);
    }
}
