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

/** Agenda des commerciaux : notifications, chevauchements, absences et vue Équipe. */
class TeamAgendaTest extends TestCase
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
        $this->manager = $this->admin();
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
        return $overrides + ['kind' => 'rdv', 'user_id' => $this->seller->id, 'client_id' => $this->client->id, 'title' => 'Visite pour devis (métré)',
            'starts_on' => '2026-11-18', 'start_time' => '09:00', 'end_time' => '10:00', 'remind_days' => 1];
    }

    private function pushesTo(?int $user): array
    {
        return array_values(array_map(fn ($p) => $p['title'].' | '.$p['body'], array_filter($this->pushes, fn ($p) => $p['user'] === $user)));
    }

    public function test_the_commercial_is_told_at_once_when_the_manager_changes_his_agenda(): void
    {
        $this->actingAs($this->manager);
        $this->post(route('planning.store'), $this->rdv())->assertSessionHasNoErrors();
        $rdv = Intervention::query()->sole();
        $this->assertSame(['Nouveau rendez-vous dans votre agenda | Mercredi 18 novembre de 9h00 à 10h00 — Visite pour devis (métré) · M. Martin (Massy)'], $this->pushesTo($this->seller->id));
        $this->assertSame([], $this->pushesTo(null), 'Le gérant a fait le changement : il n\'est pas prévenu.');

        // Notes seulement : pas de notification. Puis déplacé.
        $this->pushes = [];
        $this->put(route('planning.update', $rdv), $this->rdv(['notes' => 'Code portail 1234']))->assertSessionHasNoErrors();
        $this->assertSame([], $this->pushes);
        $this->put(route('planning.update', $rdv), $this->rdv(['starts_on' => '2026-11-19', 'start_time' => '14:00', 'end_time' => '15:00']))->assertSessionHasNoErrors();
        $this->assertSame(['Rendez-vous déplacé | Jeudi 19 novembre de 14h00 à 15h00 (au lieu de mercredi 18 novembre de 9h00 à 10h00) — M. Martin'], $this->pushesTo($this->seller->id));

        // Donné à une autre commerciale : l'un est prévenu du retrait, l'autre du nouveau rendez-vous.
        $other = User::factory()->create(['role' => 'commercial', 'name' => 'Inès Conseil']);
        $this->pushes = [];
        $this->put(route('planning.update', $rdv), $this->rdv(['user_id' => $other->id, 'starts_on' => '2026-11-19', 'start_time' => '14:00', 'end_time' => '15:00']))->assertSessionHasNoErrors();
        $this->assertStringStartsWith('Rendez-vous retiré de votre agenda | ', $this->pushesTo($this->seller->id)[0]);
        $this->assertStringEndsWith('— donné à Inès Conseil', $this->pushesTo($this->seller->id)[0]);
        $this->assertStringStartsWith('Nouveau rendez-vous dans votre agenda | ', $this->pushesTo($other->id)[0]);

        // Annulé, puis supprimé.
        $this->pushes = [];
        $this->put(route('planning.update', $rdv), $this->rdv(['user_id' => $other->id, 'starts_on' => '2026-11-19', 'start_time' => '14:00', 'end_time' => '15:00', 'status' => 'cancelled']));
        $this->assertStringStartsWith('Rendez-vous annulé | ', $this->pushesTo($other->id)[0]);
        $this->put(route('planning.update', $rdv), $this->rdv(['user_id' => $other->id, 'starts_on' => '2026-11-19', 'start_time' => '14:00', 'end_time' => '15:00', 'status' => 'planned']));
        $this->pushes = [];
        $this->delete(route('planning.destroy', $rdv))->assertRedirect();
        $this->assertStringStartsWith('Rendez-vous supprimé de votre agenda | ', $this->pushesTo($other->id)[0]);

        // Passé : plus de notification.
        $this->pushes = [];
        $this->post(route('planning.store'), $this->rdv(['starts_on' => '2026-11-10']))->assertSessionHasNoErrors();
        $this->assertSame([], $this->pushes);
    }

    public function test_the_manager_is_told_when_a_commercial_changes_his_own_agenda(): void
    {
        $this->actingAs($this->seller);
        $this->post(route('planning.store'), $this->rdv(['user_id' => null]))->assertSessionHasNoErrors();
        $rdv = Intervention::query()->sole();
        $this->assertSame([], $this->pushesTo($this->seller->id), 'Pas de notification pour ce qu\'on fait soi-même.');
        $this->assertSame(['Léo Vendeur a ajouté un rendez-vous | Mercredi 18 novembre de 9h00 à 10h00 — Visite pour devis (métré) · M. Martin (Massy)'], $this->pushesTo(null));

        $this->pushes = [];
        $this->put(route('planning.update', $rdv), $this->rdv(['user_id' => null, 'start_time' => '11:00', 'end_time' => '12:00']))->assertSessionHasNoErrors();
        $this->assertStringStartsWith('Léo Vendeur a déplacé un rendez-vous | ', $this->pushesTo(null)[0]);

        // « Fait » : rien à signaler.
        $this->pushes = [];
        $this->put(route('planning.update', $rdv), $this->rdv(['user_id' => null, 'start_time' => '11:00', 'end_time' => '12:00', 'status' => 'done']))->assertSessionHasNoErrors();
        $this->assertSame([], $this->pushes);
    }

    public function test_overlaps_are_flagged_and_can_be_confirmed(): void
    {
        $this->actingAs($this->manager);
        $this->post(route('planning.store'), $this->rdv())->assertSessionHasNoErrors();
        $first = Intervention::query()->sole();

        $this->post(route('planning.store'), $this->rdv(['client_id' => null, 'title' => 'Rendez-vous fournisseur', 'start_time' => '09:30', 'end_time' => '10:30']))
            ->assertSessionHasErrors(['conflict' => 'Léo Vendeur a déjà un rendez-vous « Visite pour devis (métré) » le 18/11 de 9h00 à 10h00 (M. Martin). Cochez « Enregistrer quand même » pour confirmer.']);
        $this->assertSame(1, Intervention::query()->count());
        $this->get(route('planning.create', ['type' => 'rdv']))->assertSee('Enregistrer quand même');
        $this->post(route('planning.store'), $this->rdv(['client_id' => null, 'title' => 'Rendez-vous fournisseur', 'start_time' => '09:30', 'end_time' => '10:30', 'confirm_conflict' => '1']))
            ->assertSessionHasNoErrors();
        // Juste après : pas de chevauchement. Un rappel : jamais.
        $this->post(route('planning.store'), $this->rdv(['start_time' => '10:30', 'end_time' => '11:00']))->assertSessionHasNoErrors();
        $this->post(route('planning.store'), ['kind' => 'rappel', 'user_id' => $this->seller->id, 'title' => 'Rappeler', 'starts_on' => '2026-11-18', 'start_time' => '09:15'])->assertSessionHasNoErrors();
        // Modifier un rendez-vous ne le compare pas à lui-même ; « Fait » passe toujours.
        $this->put(route('planning.update', $first), $this->rdv(['notes' => 'Échelle', 'confirm_conflict' => '1']))->assertSessionHasNoErrors();
        $this->put(route('planning.update', $first), $this->rdv(['status' => 'done']))->assertSessionHasNoErrors();

        // Absence : rendez-vous pendant l'absence signalé, et l'inverse.
        $this->post(route('planning.store'), ['kind' => 'absence', 'user_id' => $this->seller->id, 'title' => 'Congés', 'starts_on' => '2026-11-23', 'ends_on' => '2026-11-27'])
            ->assertSessionHasNoErrors();
        $this->post(route('planning.store'), $this->rdv(['starts_on' => '2026-11-25']))
            ->assertSessionHasErrors(['conflict' => 'Léo Vendeur a déjà une absence (Congés) du 23/11 au 27/11. Cochez « Enregistrer quand même » pour confirmer.']);
        $this->post(route('planning.store'), ['kind' => 'chantier', 'user_id' => $this->seller->id, 'client_id' => $this->client->id, 'title' => 'Toiture', 'starts_on' => '2026-11-27', 'ends_on' => '2026-11-30'])
            ->assertSessionHasErrors('conflict');
        $this->post(route('planning.store'), ['kind' => 'absence', 'user_id' => $this->seller->id, 'title' => 'Formation', 'starts_on' => '2026-11-18', 'ends_on' => '2026-11-18'])
            ->assertSessionHasErrors('conflict');
        // Deux chantiers le même jour : courant, pas d'alerte.
        $this->post(route('planning.store'), ['kind' => 'chantier', 'client_id' => $this->client->id, 'title' => 'Matin', 'starts_on' => '2026-11-19'])->assertSessionHasNoErrors();
        $this->post(route('planning.store'), ['kind' => 'chantier', 'client_id' => $this->client->id, 'title' => 'Après-midi', 'starts_on' => '2026-11-19'])->assertSessionHasNoErrors();

        // Son propre agenda : « Vous avez déjà… ».
        $this->actingAs($this->seller);
        $this->post(route('planning.store'), $this->rdv(['user_id' => null, 'starts_on' => '2026-11-24']))
            ->assertSessionHasErrors(['conflict' => 'Vous avez déjà une absence (Congés) du 23/11 au 27/11. Cochez « Enregistrer quand même » pour confirmer.']);
    }

    public function test_absences_have_no_client_and_no_reminder(): void
    {
        $this->actingAs($this->manager);
        $this->get(route('planning.create', ['type' => 'absence', 'pour' => $this->seller->id]))->assertOk()
            ->assertSee('Congés, formation, maladie')->assertSee('absence-reasons', false);
        $this->post(route('planning.store'), ['kind' => 'absence', 'user_id' => $this->seller->id, 'client_id' => $this->client->id, 'title' => 'Congés',
            'starts_on' => '2026-11-17', 'ends_on' => '2026-11-20', 'start_time' => '08:00', 'remind_days' => 2, 'remind_client' => '1'])->assertSessionHasNoErrors();
        $absence = Intervention::query()->sole();
        $this->assertSame(['absence', null, null, 0, false, '2026-11-20'], [$absence->kind, $absence->client_id, $absence->start_time, $absence->remind_days, $absence->remind_client, $absence->ends_on->toDateString()]);
        $this->assertSame(['Nouvelle absence dans votre agenda | Du mardi 17 novembre au vendredi 20 novembre — absence (Congés)'], $this->pushesTo($this->seller->id));

        $this->get(route('planning.index', ['date' => '2026-11-17']))->assertSee('Absence · ')->assertSee('Léo Vendeur');
        $this->get(route('planning.show', $absence))->assertOk()->assertDontSee('Me rappeler')->assertDontSee('> Fait</button>', false);

        // Pas de rappel « Demain » pour une absence.
        $this->pushes = [];
        $this->artisan('app:planning-notifications')->assertSuccessful();
        $this->assertSame([], $this->pushes);
    }

    public function test_team_view_shows_each_person_side_by_side(): void
    {
        $this->actingAs($this->manager);
        $this->post(route('planning.store'), $this->rdv())->assertSessionHasNoErrors();
        $this->post(route('planning.store'), $this->rdv(['user_id' => $this->manager->id, 'title' => 'Expertise / assurance', 'start_time' => '14:00', 'end_time' => '15:30']))->assertSessionHasNoErrors();
        $other = User::factory()->create(['role' => 'commercial', 'name' => 'Inès Conseil']);
        $this->post(route('planning.store'), ['kind' => 'absence', 'user_id' => $other->id, 'title' => 'Formation', 'starts_on' => '2026-11-18'])->assertSessionHasNoErrors();

        $this->get(route('planning.index'))->assertSee('Équipe');
        $this->get(route('planning.index', ['vue' => 'equipe', 'date' => '2026-11-18']))->assertOk()
            ->assertSee('Planning de l\'équipe', false)->assertSee('Mercredi 18 novembre 2026')
            ->assertSee('Moi')->assertSee('Léo Vendeur')->assertSee('Inès Conseil')
            ->assertSee('9h00 – 10h00')->assertSee('14h00 – 15h30')->assertSee('Absent · Formation')
            ->assertSee(route('planning.create', ['type' => 'rdv', 'pour' => $this->seller->id, 'date' => '2026-11-18', 'heure' => '11:00']))
            ->assertSee('top: 15.385%; height: 7.692%;', false);

        // Une heure libre touchée : le rendez-vous est prérempli.
        $this->get(route('planning.create', ['type' => 'rdv', 'pour' => $this->seller->id, 'date' => '2026-11-18', 'heure' => '11:00']))->assertOk()
            ->assertSee('value="11:00"', false)->assertSee('value="12:00"', false);

        // Le commercial n'a que son agenda.
        $this->actingAs($this->seller);
        $this->get(route('planning.index', ['vue' => 'equipe', 'date' => '2026-11-18']))->assertOk()->assertDontSee('Planning de l\'équipe', false)->assertDontSee('Expertise / assurance');
    }
}
