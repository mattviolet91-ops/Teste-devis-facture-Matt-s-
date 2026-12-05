<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Intervention;
use App\Models\User;
use App\Services\PushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery;
use Tests\TestCase;

/** Plusieurs personnes sur un même rendez-vous : « Pour qui » + « Avec ». */
class AppointmentParticipantsTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private User $seller;

    private Client $client;

    /** @var list<array{title: string, body: string, user: ?int}> */
    private array $pushes = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-16 10:00');
        $push = Mockery::mock(PushService::class);
        $push->shouldReceive('send')->andReturnUsing(function ($title, $body, $url = null, $user = null) {
            $this->pushes[] = ['title' => $title, 'body' => $body, 'user' => $user];

            return 1;
        });
        $this->app->instance(PushService::class, $push);
        $this->manager = User::factory()->create(['role' => 'admin', 'name' => 'Gérant']);
        $this->seller = User::factory()->create(['role' => 'commercial', 'name' => 'Léo Vendeur']);
        $this->client = Client::factory()->create(['civility' => 'M.', 'first_name' => null, 'last_name' => 'Martin', 'city' => 'Massy']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function rdv(array $overrides = []): array
    {
        return $overrides + ['kind' => 'rdv', 'user_id' => $this->manager->id, 'client_id' => $this->client->id, 'title' => 'Expertise / assurance',
            'starts_on' => '2026-11-18', 'start_time' => '14:00', 'end_time' => '15:00', 'participants_form' => '1'];
    }

    private function titlesFor(?int $user): array
    {
        return array_values(array_map(fn ($p) => $p['title'], array_filter($this->pushes, fn ($p) => $p['user'] === $user)));
    }

    public function test_the_manager_puts_himself_and_a_commercial_on_one_appointment(): void
    {
        $this->actingAs($this->manager);
        $this->get(route('planning.create', ['type' => 'rdv']))->assertOk()->assertSee('Avec')->assertSee('data-participant="'.$this->seller->id.'"', false);
        $this->post(route('planning.store'), $this->rdv(['participants' => [$this->seller->id, $this->manager->id]]))->assertSessionHasNoErrors();
        $rdv = Intervention::query()->sole();
        $this->assertSame([$this->seller->id], $rdv->participants->pluck('id')->all(), 'La personne principale n\'est pas comptée deux fois.');
        $this->assertSame('Moi + Léo Vendeur', $rdv->peopleLabel($this->manager));
        $this->assertSame(['Nouveau rendez-vous dans votre agenda'], $this->titlesFor($this->seller->id));

        $this->get(route('planning.show', $rdv))->assertSee('Moi + Léo Vendeur');
        $this->get(route('planning.index', ['date' => '2026-11-18', 'pour' => $this->seller->id]))->assertSee('Expertise / assurance', false);
        $this->get(route('planning.index', ['vue' => 'equipe', 'date' => '2026-11-18']))->assertOk();
        $this->assertSame(2, substr_count($this->get(route('planning.index', ['vue' => 'equipe', 'date' => '2026-11-18']))->getContent(), 'href="'.route('planning.show', $rdv).'"'),
            'Dans la vue Équipe, le rendez-vous est dans la colonne de chacun.');

        // Le commercial le voit dans son agenda, sans pouvoir le modifier.
        $this->actingAs($this->seller);
        $this->get(route('planning.index', ['date' => '2026-11-18']))->assertSee('Gérant + Moi');
        $this->get(route('planning.show', $rdv))->assertOk()->assertSee('Rendez-vous géré par Gérant')
            ->assertDontSee(route('planning.edit', $rdv), false)->assertDontSee('Comment nous a-t-il connus');
        $this->get(route('planning.edit', $rdv))->assertForbidden();
        $this->put(route('planning.update', $rdv), $this->rdv(['start_time' => '16:00', 'end_time' => '17:00']))->assertForbidden();
        $this->post(route('planning.done', $rdv))->assertForbidden();
        $this->delete(route('planning.destroy', $rdv))->assertForbidden();
        $this->get(route('planning.ics', $rdv))->assertOk();
    }

    public function test_each_person_is_told_and_checked_for_overlaps(): void
    {
        $this->actingAs($this->manager);
        // Léo a déjà un rendez-vous à 14 h 30 : l'alerte le nomme.
        $this->post(route('planning.store'), $this->rdv(['user_id' => $this->seller->id, 'title' => 'Visite pour devis (métré)', 'start_time' => '14:30', 'end_time' => '15:30']))->assertSessionHasNoErrors();
        $this->post(route('planning.store'), $this->rdv(['participants' => [$this->seller->id]]))
            ->assertSessionHasErrors(['conflict' => 'Léo Vendeur a déjà un rendez-vous « Visite pour devis (métré) » le 18/11 de 14h30 à 15h30 (M. Martin). Cochez « Enregistrer quand même » pour confirmer.']);
        $this->post(route('planning.store'), $this->rdv(['start_time' => '09:00', 'end_time' => '10:00', 'participants' => [$this->seller->id]]))->assertSessionHasNoErrors();
        $rdv = Intervention::query()->latest('id')->firstOrFail();

        // Déplacé : Léo est prévenu. Retiré : prévenu aussi. Une autre commerciale ajoutée : prévenue.
        $other = User::factory()->create(['role' => 'commercial', 'name' => 'Inès Conseil']);
        $this->pushes = [];
        $this->put(route('planning.update', $rdv), $this->rdv(['start_time' => '10:00', 'end_time' => '11:00', 'participants' => [$this->seller->id]]))->assertSessionHasNoErrors();
        $this->assertSame(['Rendez-vous déplacé'], $this->titlesFor($this->seller->id));
        $this->pushes = [];
        $this->put(route('planning.update', $rdv), $this->rdv(['start_time' => '10:00', 'end_time' => '11:00', 'participants' => [$other->id]]))->assertSessionHasNoErrors();
        $this->assertSame(['Rendez-vous retiré de votre agenda'], $this->titlesFor($this->seller->id));
        $this->assertSame(['Nouveau rendez-vous dans votre agenda'], $this->titlesFor($other->id));
        $this->assertSame([$other->id], $rdv->fresh()->participants->pluck('id')->all());

        // « Fait » sans le formulaire : les personnes présentes restent.
        $this->put(route('planning.update', $rdv), collect($this->rdv(['start_time' => '10:00', 'end_time' => '11:00', 'status' => 'done']))->except('participants_form')->all())->assertSessionHasNoErrors();
        $this->assertSame([$other->id], $rdv->fresh()->participants->pluck('id')->all());
        $this->put(route('planning.update', $rdv), $this->rdv(['start_time' => '10:00', 'end_time' => '11:00', 'participants' => [$other->id]]));

        $this->pushes = [];
        $this->delete(route('planning.destroy', $rdv));
        $this->assertSame(['Rendez-vous supprimé de votre agenda'], $this->titlesFor($other->id));
    }

    public function test_reminders_and_phone_calendar_include_the_people_present(): void
    {
        $this->actingAs($this->manager);
        $this->post(route('planning.store'), $this->rdv(['starts_on' => '2026-11-17', 'participants' => [$this->seller->id]]))->assertSessionHasNoErrors();
        $rdv = Intervention::query()->sole();

        // La veille : le commercial présent reçoit aussi son récapitulatif.
        $this->pushes = [];
        $this->artisan('app:planning-notifications')->assertSuccessful();
        $this->assertSame(['Demain : 1 rendez-vous'], $this->titlesFor($this->seller->id));
        $this->assertSame(['Demain : 1 rendez-vous'], $this->titlesFor(null));

        // Son calendrier de téléphone : « [avec Gérant] ».
        $this->actingAs($this->seller)->post(route('settings.account.calendar'));
        $ics = $this->get(route('calendar.feed', $this->seller->fresh()->calendar_token))->getContent();
        $this->assertStringContainsString('SUMMARY:[avec Gérant] Expertise / assurance – M. Martin', $ics);

        // Un commercial qui modifie son propre rendez-vous garde les personnes choisies par le gérant ;
        // il ne peut pas en ajouter lui-même.
        $this->actingAs($this->manager);
        $this->post(route('planning.store'), $this->rdv(['user_id' => $this->seller->id, 'title' => 'Métré', 'starts_on' => '2026-11-20', 'participants' => [$this->manager->id]]))->assertSessionHasNoErrors();
        $his = Intervention::query()->latest('id')->firstOrFail();
        $this->actingAs($this->seller);
        $this->put(route('planning.update', $his), $this->rdv(['user_id' => null, 'title' => 'Métré', 'starts_on' => '2026-11-20', 'start_time' => '15:00', 'end_time' => '16:00', 'participants' => [User::factory()->create()->id]]))
            ->assertSessionHasNoErrors();
        $this->assertSame([$this->manager->id], $his->fresh()->participants->pluck('id')->all());
        $this->post(route('planning.store'), $this->rdv(['user_id' => null, 'title' => 'Seul', 'starts_on' => '2026-11-25', 'participants' => [$this->manager->id]]))->assertSessionHasNoErrors();
        $this->assertSame([], Intervention::query()->latest('id')->first()->participants->pluck('id')->all());
        $this->assertNotNull($rdv);
    }
}
