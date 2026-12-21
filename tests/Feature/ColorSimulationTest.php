<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Photo;
use App\Models\User;
use App\Models\Worksite;
use App\Services\PhotoService;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Simulation de couleur sur une photo du client : toiture, façade, menuiseries… */
class ColorSimulationTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private Worksite $worksite;

    private Photo $photo;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->client = Client::factory()->create(['civility' => 'M.', 'first_name' => null, 'last_name' => 'Martin']);
        $this->worksite = Worksite::factory()->for($this->client)->create();
        $this->actingAs($this->admin());
        $this->post(route('photos.store', $this->worksite), ['photos' => [UploadedFile::fake()->image('toit.jpg', 1200, 900)], 'category' => 'avant', 'caption' => 'Toit côté rue'])
            ->assertSessionHasNoErrors();
        $this->photo = Photo::query()->sole();
    }

    public function test_the_simulator_opens_from_the_photos_with_the_palette(): void
    {
        $this->get(route('photos.worksite', $this->worksite))->assertOk()->assertSee(route('photos.simulate', $this->photo));
        $this->get(route('photos.index'))->assertOk()->assertSee(route('photos.simulate', $this->photo));

        $this->get(route('photos.simulate', $this->photo))->assertOk()
            ->assertSee('Simulation de couleur')
            ->assertSee(['Toiture', 'Façade', 'Soubassement', 'Menuiseries / volets', 'Zinguerie'])
            // Nuancier Unikalo : les teintes RAL qu'Unikalo fabrique, rangées par famille ; plus de couleurs génériques.
            ->assertSee(['Nuancier Unikalo', 'RAL 7016', 'Gris anthracite', 'RAL 9010', 'Blanc pur', 'Jaunes et beiges', 'Blancs et noirs', 'Mes couleurs', 'Prendre sur une photo'])
            ->assertDontSee(['Terre cuite naturelle', 'Zinc naturel', 'Ton pierre', 'RAL 1026', 'RAL 9022'])
            ->assertSee(route('photos.file', [$this->photo, 'original']), false)
            ->assertSee(route('photos.simulation', $this->photo), false)
            ->assertSee('Simulation non contractuelle')
            ->assertSee('js/simulate.js');

        // « Retour » en haut de page : les photos du chantier.
        $this->get(route('photos.simulate', $this->photo))->assertSee('href="'.route('photos.worksite', $this->worksite).'" data-back', false);
    }

    public function test_the_simulation_becomes_a_new_photo_and_the_original_stays(): void
    {
        $original = $this->photo->path;
        $caption = 'Simulation — Toiture : RAL 7016 Gris anthracite · Façade : Ton pierre';
        $response = $this->postJson(route('photos.simulation', $this->photo), [
            'image' => UploadedFile::fake()->image('simulation.jpg', 1600, 1250),
            'caption' => $caption,
        ])->assertCreated();

        $copy = Photo::query()->latest('id')->firstOrFail();
        $this->assertNotSame($this->photo->id, $copy->id);
        $this->assertSame('simulation', $copy->category);
        $this->assertSame([$this->client->id, $this->worksite->id], [$copy->client_id, $copy->worksite_id]);
        $this->assertSame($caption, $copy->caption);
        $response->assertJson(['id' => $copy->id, 'url' => route('photos.worksite', $this->worksite).'#photo-'.$copy->id]);
        $this->assertSame($original, $this->photo->fresh()->path, 'La photo d\'origine ne change pas.');
        $this->assertNull($this->photo->fresh()->annotated_path);
        Storage::disk('local')->assertExists([$original, $copy->path, $copy->thumb_path]);

        // Rangée dans « Simulation » ; pas de nouvelle simulation sur une simulation.
        $this->get(route('photos.worksite', $this->worksite))->assertOk()
            ->assertSee('Simulation enregistrée dans les photos de M. Martin (la photo d&#039;origine ne change pas).', false)
            ->assertSee($caption)
            ->assertDontSee(route('photos.simulate', $copy));
        $this->get(route('photos.index', ['categorie' => 'simulation']))->assertOk()->assertSee(route('photos.file', [$copy, 'mini']));

        // Il faut une image.
        $this->postJson(route('photos.simulation', $this->photo), ['caption' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('image');
        $this->postJson(route('photos.simulation', $this->photo), ['image' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')])
            ->assertUnprocessable()->assertJsonValidationErrors('image');
        $this->assertSame(2, Photo::query()->count());
    }

    public function test_a_photo_without_worksite_is_simulated_too(): void
    {
        $loose = app(PhotoService::class)->store(UploadedFile::fake()->image('facade.jpg', 900, 700), $this->client, null, 'autre');
        $this->get(route('photos.simulate', $loose))->assertOk()->assertSee(route('clients.show', $this->client));
        $this->postJson(route('photos.simulation', $loose), ['image' => UploadedFile::fake()->image('s.jpg', 900, 760), 'caption' => 'Simulation — Façade : Sable clair'])
            ->assertCreated()->assertJson(['url' => route('photos.index', ['categorie' => 'simulation'])]);
        $copy = Photo::query()->latest('id')->firstOrFail();
        $this->assertSame([$this->client->id, null, 'simulation'], [$copy->client_id, $copy->worksite_id, $copy->category]);
    }

    public function test_my_colors_are_shared_by_the_team(): void
    {
        $this->postJson(route('photos.colors.store'), ['name' => 'Tuile Rouge vieilli', 'ref' => 'Terreal', 'hex' => '#9a4b32'])
            ->assertCreated()->assertJson(['colors' => [['name' => 'Tuile Rouge vieilli', 'ref' => 'Terreal', 'hex' => '#9A4B32']]]);
        $this->postJson(route('photos.colors.store'), ['name' => 'Enduit', 'hex' => 'rouge'])->assertUnprocessable()->assertJsonValidationErrors('hex');
        $this->postJson(route('photos.colors.store'), ['hex' => '#FFFFFF'])->assertUnprocessable()->assertJsonValidationErrors('name');
        // Même nom : la couleur est remplacée, pas ajoutée deux fois.
        $this->postJson(route('photos.colors.store'), ['name' => 'tuile rouge vieilli', 'hex' => '#8A4B32'])->assertCreated();
        $colors = app(Settings::class)->get('simulation.colors');
        $this->assertCount(1, $colors);
        $this->assertSame(['name' => 'tuile rouge vieilli', 'ref' => null, 'hex' => '#8A4B32'], $colors[0]);

        // Un commercial s'en sert aussi, et enregistre ses simulations.
        $this->actingAs(User::factory()->create(['role' => 'commercial']));
        $this->get(route('photos.simulate', $this->photo))->assertOk()->assertSee('tuile rouge vieilli');
        $this->postJson(route('photos.colors.store'), ['name' => 'Volets bleu', 'hex' => '#1F3855'])->assertCreated()->assertJsonCount(2, 'colors');
        $this->deleteJson(route('photos.colors.destroy', ['index' => 0, 'nom' => 'Volets bleu']))->assertNotFound();
        $this->deleteJson(route('photos.colors.destroy', ['index' => 0, 'nom' => 'Tuile rouge vieilli']))->assertOk()->assertJson(['colors' => [['name' => 'Volets bleu']]]);
        $this->deleteJson(route('photos.colors.destroy', 5))->assertNotFound();
        $this->postJson(route('photos.simulation', $this->photo), ['image' => UploadedFile::fake()->image('s.jpg', 800, 600), 'caption' => 'Simulation — Volets : Volets bleu'])
            ->assertCreated();
        $this->assertSame(1, Photo::query()->where('category', 'simulation')->count());
    }

    public function test_a_tint_filed_in_a_unikalo_card_shows_in_that_card(): void
    {
        // Sans teinte, la carte Façade K'220 n'est pas proposée ; la zone Façade s'ouvre sur le RAL.
        $this->get(route('photos.simulate', $this->photo))->assertOk()
            ->assertDontSee('data-sim-tab="facade"', false)
            ->assertSee('data-zone="facade" data-group="ral"', false);

        $this->postJson(route('photos.colors.store'), ['name' => 'Galet', 'ref' => 'UNIK-F2150', 'hex' => '#b8ad9c', 'card' => 'facade'])
            ->assertCreated()->assertJson(['colors' => [['name' => 'Galet', 'ref' => 'UNIK-F2150', 'hex' => '#B8AD9C', 'card' => 'facade']]]);
        $this->postJson(route('photos.colors.store'), ['name' => 'Tuile', 'hex' => '#8E402A', 'card' => 'tuiles'])->assertUnprocessable()->assertJsonValidationErrors('card');

        $this->get(route('photos.simulate', $this->photo))->assertOk()
            ->assertSee('data-sim-tab="facade"', false)
            ->assertSee(['Façade [K&#039;]220', 'UNIK-F2150', 'Galet'], false)
            ->assertSee('data-zone="facade" data-group="facade"', false)
            ->assertSee('data-zone="soubassement" data-group="facade"', false);

        // Plus de limite à 40 teintes : les teintes Unikalo d'une carte entière tiennent.
        app(Settings::class)->set(['simulation.colors' => array_map(fn ($i) => ['name' => 'Teinte '.$i, 'ref' => null, 'hex' => '#112233', 'card' => 'unikcolors'], range(1, 60))]);
        $this->postJson(route('photos.colors.store'), ['name' => 'Teinte 61', 'hex' => '#445566', 'card' => 'unikcolors'])->assertCreated()->assertJsonCount(61, 'colors');
    }
}
