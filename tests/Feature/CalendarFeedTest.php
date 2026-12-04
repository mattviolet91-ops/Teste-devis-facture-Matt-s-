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

/** Agenda de chacun dans le calendrier du téléphone : lien secret personnel (.ics). */
class CalendarFeedTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-16 10:00');
        $this->app->instance(PushService::class, Mockery::mock(PushService::class)->shouldIgnoreMissing());
        $this->manager = $this->admin();
        $this->seller = User::factory()->create(['role' => 'commercial', 'name' => 'Léo Vendeur']);
        $client = Client::factory()->create(['civility' => 'M.', 'first_name' => null, 'last_name' => 'Martin', 'phone' => '06 11 22 33 44']);
        $base = ['ends_on' => null, 'status' => 'planned'];
        foreach ([
            ['user_id' => $this->seller->id, 'kind' => 'rdv', 'client_id' => $client->id, 'title' => 'Visite pour devis', 'starts_on' => '2026-11-18', 'start_time' => '09:00', 'end_time' => '10:00'],
            ['user_id' => $this->seller->id, 'kind' => 'absence', 'title' => 'Congés', 'starts_on' => '2026-11-23', 'ends_on' => '2026-11-27'],
            ['user_id' => $this->seller->id, 'kind' => 'rdv', 'title' => 'Annulé', 'starts_on' => '2026-11-19', 'start_time' => '09:00', 'end_time' => '10:00', 'status' => 'cancelled'],
            ['user_id' => $this->manager->id, 'kind' => 'chantier', 'client_id' => $client->id, 'title' => 'Toiture Martin', 'starts_on' => '2026-11-17', 'start_time' => '08:00'],
        ] as $item) {
            $item += $base;
            $item['ends_on'] ??= $item['starts_on'];
            Intervention::query()->forceCreate($item);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_commercial_subscribes_his_phone_calendar_to_his_agenda(): void
    {
        $this->actingAs($this->seller);
        $this->get(route('settings.account'))->assertOk()->assertSee('Agenda sur votre téléphone')->assertSee('Activer le lien');
        $this->post(route('settings.account.calendar'))->assertRedirect(route('settings.account').'#agenda');
        $token = $this->seller->fresh()->calendar_token;
        $this->assertSame(48, strlen((string) $token));
        $feed = route('calendar.feed', $token);
        $this->get(route('settings.account'))->assertSee($feed, false)->assertSee(preg_replace('#^https?://#', 'webcal://', $feed), false)->assertSee('Changer le lien');

        auth()->logout();
        $ics = $this->get($feed)->assertOk()->assertHeader('Content-Type', 'text/calendar; charset=utf-8')->getContent();
        $this->assertStringContainsString('X-WR-CALNAME:Matt\'s Couverture — Agenda de Léo Vendeur', $ics);
        $this->assertStringContainsString('SUMMARY:Visite pour devis – M. Martin', $ics);
        $this->assertStringContainsString('DTSTART;TZID=Europe/Paris:20261118T090000', $ics);
        $this->assertStringContainsString('SUMMARY:Absence — Congés', $ics);
        $this->assertStringContainsString("DTSTART;VALUE=DATE:20261123\r\nDTEND;VALUE=DATE:20261128", $ics);
        $this->assertStringContainsString('Tél. 06 11 22 33 44', $ics);
        $this->assertStringNotContainsString('Annulé', $ics, 'Un rendez-vous annulé disparaît du calendrier.');
        $this->assertStringNotContainsString('Toiture Martin', $ics, 'Le commercial ne voit que son agenda.');
        $this->assertSame(2, substr_count($ics, 'BEGIN:VEVENT'));

        // Nouveau lien : l'ancien ne marche plus. Désactivé : plus rien.
        $this->actingAs($this->seller);
        $this->post(route('settings.account.calendar'))->assertSessionHas('status', fn ($s) => str_contains($s, 'l\'ancien ne marche plus'));
        $new = $this->seller->fresh()->calendar_token;
        $this->assertNotSame($token, $new);
        $this->get(route('calendar.feed', $token))->assertNotFound();
        $this->get(route('calendar.feed', $new))->assertOk();
        $this->delete(route('settings.account.calendar.destroy'));
        $this->assertNull($this->seller->fresh()->calendar_token);
        $this->get(route('calendar.feed', $new))->assertNotFound();
        $this->get('/agenda/court.ics')->assertNotFound();
    }

    public function test_the_manager_sees_the_whole_team_and_can_cut_a_link(): void
    {
        $this->actingAs($this->manager);
        $this->post(route('settings.account.calendar'));
        $ics = $this->get(route('calendar.feed', $this->manager->fresh()->calendar_token))->getContent();
        $this->assertStringContainsString('X-WR-CALNAME:Matt\'s Couverture — Agenda de l\'équipe', $ics);
        $this->assertStringContainsString('SUMMARY:[Léo Vendeur] Visite pour devis – M. Martin', $ics);
        $this->assertStringContainsString('SUMMARY:Toiture Martin – M. Martin', $ics);
        $this->assertSame(3, substr_count($ics, 'BEGIN:VEVENT'));

        // Lien d'un commercial : visible et coupable depuis les comptes ; compte désactivé : plus rien.
        $this->actingAs($this->seller)->post(route('settings.account.calendar'));
        $token = $this->seller->fresh()->calendar_token;
        $this->actingAs($this->manager)->get(route('settings.users'))->assertSee('agenda sur téléphone')->assertSee('Couper l\'agenda', false);
        $this->delete(route('settings.users.calendar.destroy', $this->seller))->assertSessionHas('status');
        $this->get(route('calendar.feed', $token))->assertNotFound();

        $this->actingAs($this->seller)->post(route('settings.account.calendar'));
        $token = $this->seller->fresh()->calendar_token;
        $this->seller->forceFill(['disabled_at' => now()])->save();
        auth()->logout();
        $this->get(route('calendar.feed', $token))->assertNotFound();

        // Un commercial ne coupe pas le lien d'un autre.
        $other = User::factory()->create(['role' => 'commercial']);
        $this->actingAs($other)->delete(route('settings.users.calendar.destroy', $this->manager))->assertForbidden();
    }
}
