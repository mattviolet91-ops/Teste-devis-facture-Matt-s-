<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Photo;
use App\Models\Quote;
use App\Models\User;
use App\Models\Worksite;
use App\Services\PhotoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Simulation de couleur directe : la photo est prise sur la page, puis rangée chez le client (et dans le devis). */
class DirectColorSimulationTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private Worksite $worksite;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->client = Client::factory()->create(['civility' => 'Mme', 'first_name' => null, 'last_name' => 'Dupont', 'phone' => '06 12 34 56 78']);
        $this->worksite = Worksite::factory()->for($this->client)->create();
        $this->actingAs($this->admin());
    }

    private function draftQuote(): Quote
    {
        $this->post(route('quotes.store'), [
            'client_id' => $this->client->id, 'worksite_id' => $this->worksite->id, 'validity_days' => 30,
            'lines' => [['type' => 'item', 'title' => 'Réfection de toiture', 'quantity' => '1', 'unit_price' => '9000']],
        ])->assertSessionHasNoErrors();

        return Quote::query()->latest('id')->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function images(array $extra = []): array
    {
        return $extra + [
            'image' => UploadedFile::fake()->image('simulation.jpg', 1600, 1250),
            'original' => UploadedFile::fake()->image('photo-origine.jpg', 1600, 1200),
            'caption' => 'Simulation — Toiture : RAL 7016 Gris anthracite',
        ];
    }

    public function test_the_simulator_opens_directly_from_the_menus_without_a_photo(): void
    {
        $quote = $this->draftQuote();
        $this->get(route('dashboard'))->assertOk()->assertSee('href="'.route('photos.simulator').'"', false)->assertSee('Simulation couleur');
        $this->get(route('photos.index'))->assertSee(route('photos.simulator'));
        $this->get(route('clients.show', $this->client))->assertSee(route('photos.simulator', ['client' => $this->client->id]));
        $this->get(route('quotes.show', $quote))->assertSee(route('photos.simulator', ['devis' => $quote->id]));

        // Sans client : le grand bouton pour la photo, puis « Enregistrer chez » (client ou nouveau client).
        $this->get(route('photos.simulator'))->assertOk()
            ->assertSee('Prendre ou choisir la photo')->assertSee('Enregistrer chez')->assertSee('Mme Dupont')
            ->assertSee('Nouveau client')->assertSee('Partager')->assertSee('Télécharger')
            ->assertDontSee('data-src=', false)
            ->assertSee('href="'.route('photos.index').'" data-back', false);

        // Depuis la fiche client : client déjà choisi, chantier proposé.
        $this->get(route('photos.simulator', ['client' => $this->client->id]))->assertOk()
            ->assertSee('Enregistrer chez <strong>Mme Dupont</strong>', false)
            ->assertDontSee('Choisir le client…')
            ->assertSee('<option value="'.$this->worksite->id.'" selected', false)
            ->assertSee('href="'.route('clients.show', $this->client).'" data-back', false);

        // Depuis le devis : la simulation rejoindra son PDF.
        $this->get(route('photos.simulator', ['devis' => $quote->id]))->assertOk()
            ->assertSee('Elle sera aussi ajoutée au PDF du devis', false)
            ->assertSee('name="quote_id" value="'.$quote->id.'"', false)
            ->assertSee('href="'.route('quotes.show', $quote).'" data-back', false);
        $this->get(route('photos.simulator', ['client' => 999]))->assertNotFound();
    }

    public function test_the_original_and_the_simulation_are_saved_for_the_chosen_client(): void
    {
        $response = $this->postJson(route('photos.simulator.store'), $this->images(['client_id' => $this->client->id, 'worksite_id' => $this->worksite->id]))
            ->assertCreated();
        [$original, $copy] = Photo::query()->orderBy('id')->get()->all();
        $this->assertSame(['avant', 'simulation'], [$original->category, $copy->category]);
        $this->assertSame($copy->id - 1, $original->id);
        foreach ([$original, $copy] as $photo) {
            $this->assertSame([$this->client->id, $this->worksite->id], [$photo->client_id, $photo->worksite_id]);
            Storage::disk('local')->assertExists([$photo->path, $photo->thumb_path]);
        }
        $this->assertSame('Photo d\'origine de la simulation', $original->caption);
        $this->assertSame('Simulation — Toiture : RAL 7016 Gris anthracite', $copy->caption);
        $response->assertJson(['id' => $copy->id, 'url' => route('photos.worksite', $this->worksite).'#photo-'.$copy->id]);
        $this->get(route('photos.worksite', $this->worksite))->assertSee('Simulation et photo d&#039;origine enregistrées dans les photos de Mme Dupont.', false);

        // Il faut un client (ou un nouveau client), un chantier du même client, et les deux images.
        $this->postJson(route('photos.simulator.store'), $this->images())->assertUnprocessable()->assertJsonValidationErrors('client_id');
        $other = Worksite::factory()->for(Client::factory())->create();
        $this->postJson(route('photos.simulator.store'), $this->images(['client_id' => $this->client->id, 'worksite_id' => $other->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('worksite_id');
        $this->postJson(route('photos.simulator.store'), ['client_id' => $this->client->id, 'image' => UploadedFile::fake()->image('s.jpg')])
            ->assertUnprocessable()->assertJsonValidationErrors('original');
        $this->assertSame(2, Photo::query()->count());
    }

    public function test_a_new_client_is_created_on_the_spot_without_duplicates(): void
    {
        $this->postJson(route('photos.simulator.store'), $this->images(['new_client' => '1', 'civility' => 'M.', 'last_name' => 'Martin', 'phone' => '06 99 88 77 66']))
            ->assertCreated()->assertJson(['url' => route('photos.index', ['categorie' => 'simulation'])]);
        $client = Client::query()->where('last_name', 'Martin')->sole();
        $this->assertSame(['particulier', 'prospect', 'M.', '06 99 88 77 66'], [$client->type, $client->status, $client->civility, $client->phone]);
        $this->assertSame(2, $client->photos()->count());
        $this->assertNull($client->photos()->first()->worksite_id);

        // Numéro déjà connu : pas de doublon, on choisit le client dans la liste.
        $this->postJson(route('photos.simulator.store'), $this->images(['new_client' => '1', 'last_name' => 'Autre', 'phone' => '0612345678']))
            ->assertUnprocessable()->assertJsonValidationErrors(['phone' => 'Ce numéro est déjà celui de Mme Dupont']);
        $this->postJson(route('photos.simulator.store'), $this->images(['new_client' => '1']))->assertUnprocessable()->assertJsonValidationErrors('last_name');
        $this->assertSame(2, Client::query()->count());

        // Un commercial aussi.
        $this->actingAs(User::factory()->create(['role' => 'commercial']));
        $this->get(route('photos.simulator'))->assertOk();
        $this->postJson(route('photos.simulator.store'), $this->images(['client_id' => $this->client->id]))->assertCreated();
    }

    public function test_from_a_quote_the_photo_and_its_simulation_are_side_by_side_in_the_pdf(): void
    {
        $quote = $this->draftQuote();
        $this->postJson(route('photos.simulator.store'), $this->images(['client_id' => $this->client->id, 'worksite_id' => $this->worksite->id, 'quote_id' => $quote->id]))
            ->assertCreated()->assertJson(['url' => route('quotes.show', $quote).'#photos']);
        [$original, $copy] = $quote->fresh()->photos->all();
        $this->assertSame(['avant', 'simulation'], [$original->category, $copy->category]);
        $groups = Photo::pairBeforeAfter($quote->fresh()->photos);
        $this->assertSame([[$original->id, $copy->id]], array_map(fn ($pair) => [$pair[0]->id, $pair[1]->id], $groups['pairs']));
        $this->assertCount(0, $groups['others']);
        $this->get(route('quotes.show', $quote))->assertSee('Simulation ajoutée au PDF du devis, à côté de la photo d&#039;origine.', false)
            // Les photos du devis ont aussi leur bouton « Couleur » (sauf la simulation).
            ->assertSee(route('photos.simulate', ['photo' => $original, 'devis' => $quote->id]))
            ->assertDontSee(route('photos.simulate', ['photo' => $copy, 'devis' => $quote->id]));

        // Simulation d'une photo déjà dans le devis : elle vient juste après elle.
        $loose = app(PhotoService::class)->store(UploadedFile::fake()->image('cote-jardin.jpg', 900, 700), $this->client, $this->worksite, 'probleme');
        $this->post(route('quotes.photos', $quote), ['photos' => [$loose->id, $original->id, $copy->id]])->assertSessionHasNoErrors();
        $this->get(route('photos.simulate', ['photo' => $loose, 'devis' => $quote->id]))->assertOk()->assertSee('name="quote_id"', false);
        $this->postJson(route('photos.simulation', $loose), ['image' => UploadedFile::fake()->image('s.jpg', 900, 760), 'quote_id' => $quote->id])->assertCreated();
        $order = $quote->fresh()->photos;
        $this->assertSame([$loose->id, Photo::query()->max('id'), $original->id, $copy->id], $order->pluck('id')->all());
        $this->assertCount(2, Photo::pairBeforeAfter($order)['pairs']);

        // Devis d'un autre client : refusé. Devis signé : rangée chez le client, sans toucher au PDF.
        $otherQuote = Quote::query()->forceCreate(['client_id' => Client::factory()->create()->id, 'status' => 'draft', 'validity_days' => 30]);
        $this->postJson(route('photos.simulator.store'), $this->images(['client_id' => $this->client->id, 'quote_id' => $otherQuote->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('quote_id');
        $quote->forceFill(['status' => 'accepted', 'signed_at' => now()])->save();
        $count = $quote->photos()->count();
        $this->postJson(route('photos.simulator.store'), $this->images(['client_id' => $this->client->id, 'quote_id' => $quote->id]))->assertCreated();
        $this->assertSame($count, $quote->photos()->count());

        // Un commercial ne passe pas par le devis d'un autre.
        $this->actingAs(User::factory()->create(['role' => 'commercial']));
        $this->get(route('photos.simulator', ['devis' => $quote->id]))->assertForbidden();
        $this->postJson(route('photos.simulator.store'), $this->images(['client_id' => $this->client->id, 'quote_id' => $quote->id]))->assertForbidden();
    }

    public function test_pairs_in_the_pdf_stay_as_before_for_other_photos(): void
    {
        $store = fn (string $category) => app(PhotoService::class)->store(UploadedFile::fake()->image($category.'.jpg', 600, 400), $this->client, $this->worksite, $category);
        $before = $store('avant');
        $after = $store('apres');
        $original = $store('avant');
        $copy = $store('simulation');
        $groups = Photo::pairBeforeAfter(collect([$before, $after, $original, $copy]));
        $this->assertSame([[$before->id, $after->id], [$original->id, $copy->id]], array_map(fn ($p) => [$p[0]->id, $p[1]->id], $groups['pairs']));

        // Une simulation sans sa photo d'origine reste seule (pas de mauvaise paire avec une photo plus récente).
        $later = $store('autre');
        $groups = Photo::pairBeforeAfter(collect([$later, $copy]));
        $this->assertSame([], $groups['pairs']);
        $this->assertCount(2, $groups['others']);
    }
}
