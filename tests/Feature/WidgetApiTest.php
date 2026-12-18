<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Client;
use App\Models\Intervention;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\User;
use App\Models\Worksite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Widget iPhone « Mon activité » : la clé du widget lit le tableau de bord du gérant, et rien d'autre. */
class WidgetApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-14 10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Facture du client <nom> pour <prix> € TTC, avec les valeurs voulues (numéro, statut, échéance). */
    private function invoice(string $name, string $price, array $values): Invoice
    {
        $client = Client::factory()->create(['last_name' => $name, 'first_name' => 'Jean']);
        $this->post(route('invoices.store'), ['client_id' => $client->id, 'title' => 'Facture '.$name, 'due_days' => 30,
            'lines' => [['type' => 'item', 'title' => 'Couverture', 'quantity' => '1', 'unit_price' => $price]]])->assertSessionHasNoErrors();
        $invoice = Invoice::query()->latest('id')->firstOrFail();
        $invoice->forceFill($values)->save();

        return $invoice;
    }

    /** Devis du client <nom>, avec les valeurs voulues (numéro, statut, montant, fin de validité). */
    private function quote(string $name, array $values): Quote
    {
        $client = Client::factory()->create(['last_name' => $name, 'first_name' => 'Jean']);
        $this->post(route('quotes.store'), ['client_id' => $client->id, 'title' => 'Toiture '.$name, 'validity_days' => 30,
            'lines' => [['type' => 'item', 'title' => 'Couverture', 'quantity' => '1', 'unit_price' => '100']]])->assertSessionHasNoErrors();
        $quote = Quote::query()->latest('id')->firstOrFail();
        $quote->forceFill($values)->save();

        return $quote;
    }

    private function pay(Invoice $invoice, string $amount, string $date): void
    {
        $this->post(route('payments.store', $invoice), ['amount' => $amount, 'paid_at' => $date, 'method' => 'virement'])->assertSessionHasNoErrors();
    }

    public function test_widget_key_reads_what_is_due_late_pending_and_today_only(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);

        // À encaisser : 500 € chez Durand (en retard depuis 43 jours), 400 € chez Bernard (13 jours), 300 € chez Martin (pas encore dû) ; l'avoir ne compte pas.
        $durand = $this->invoice('Durand', '1000', ['status' => 'sent', 'number' => 'FAC-2026-0001', 'issue_date' => '2026-08-01', 'due_date' => '2026-09-01']);
        $bernard = $this->invoice('Bernard', '500', ['status' => 'sent', 'number' => 'FAC-2026-0002', 'issue_date' => '2026-09-01', 'due_date' => '2026-10-01']);
        $this->invoice('Martin', '300', ['status' => 'sent', 'number' => 'FAC-2026-0003', 'issue_date' => '2026-10-10', 'due_date' => '2026-11-09']);
        $this->invoice('Avoir', '200', ['kind' => 'credit', 'status' => 'sent', 'number' => 'AV-2026-0001', 'issue_date' => '2026-08-01', 'due_date' => '2026-09-01']);
        $this->pay($durand, '100', '2026-09-30');   // le mois dernier : pas dans « encaissé ce mois »
        $this->pay($durand, '400', '2026-10-10');
        $this->pay($bernard, '100', '2026-10-01');  // le 1er du mois compte

        // Devis en attente : la fin de validité la plus proche d'abord, le devis expiré à la fin ; ni brouillon, ni accepté.
        $this->quote('Leroy', ['status' => 'sent', 'number' => 'DEV-2026-0001', 'total_ttc' => 200000, 'valid_until' => '2026-10-20']);
        $this->quote('Moreau', ['status' => 'sent', 'number' => 'DEV-2026-0002', 'total_ttc' => 300000, 'valid_until' => '2026-11-30']);
        $this->quote('Simon', ['status' => 'sent', 'number' => 'DEV-2026-0003', 'total_ttc' => 100000, 'valid_until' => '2026-10-01']);
        $this->quote('Laurent', ['total_ttc' => 900000]);
        $this->quote('Michel', ['status' => 'accepted', 'number' => 'DEV-2026-0004', 'total_ttc' => 800000, 'valid_until' => '2026-11-01']);

        // Agenda du jour : le chantier commencé hier, le rendez-vous de 9 h, le rappel sans heure ; ni annulé, ni absence, ni demain.
        $client = Client::factory()->create(['last_name' => 'Leroy', 'first_name' => 'Anne', 'city' => 'Orléans']);
        $site = Worksite::factory()->create(['client_id' => $client->id, 'city' => 'Olivet']);
        foreach ([
            ['kind' => 'rdv', 'client_id' => $client->id, 'title' => 'Visite pour devis (métré)', 'starts_on' => '2026-10-14', 'start_time' => '09:00', 'end_time' => '10:00'],
            ['kind' => 'chantier', 'client_id' => $client->id, 'worksite_id' => $site->id, 'title' => 'Réfection de toiture', 'starts_on' => '2026-10-13', 'ends_on' => '2026-10-15', 'start_time' => '08:00'],
            ['kind' => 'rappel', 'title' => 'Commander les tuiles', 'starts_on' => '2026-10-14'],
            ['kind' => 'rdv', 'title' => 'Annulé', 'starts_on' => '2026-10-14', 'start_time' => '11:00', 'status' => 'cancelled'],
            ['kind' => 'absence', 'title' => 'Congés', 'starts_on' => '2026-10-14'],
            ['kind' => 'rdv', 'title' => 'Demain', 'starts_on' => '2026-10-15', 'start_time' => '09:00'],
        ] as $item) {
            $item += ['user_id' => $admin->id, 'status' => 'planned'];
            $item['ends_on'] ??= $item['starts_on'];
            Intervention::query()->forceCreate($item);
        }

        // La clé se crée dans Réglages → Accès Claude.
        $this->get(route('settings.api'))->assertOk()->assertSee('Créer la clé du widget iPhone');
        $this->post(route('settings.api.store'), ['name' => 'Widget iPhone', 'scope' => 'widget'])->assertSessionHas('new_api_token_scope', 'widget');
        $widget = session('new_api_token');
        $this->get(route('settings.api'))->assertSee('formulaire sécurisé que Claude vous ouvre', false)->assertSee('Le widget iPhone ne sera plus mis à jour.', false);
        auth()->logout();

        $response = $this->withToken($widget)->getJson('/api/v1/widget')->assertOk();
        $response->assertJsonPath('summary.to_collect', 120000)
            ->assertJsonPath('summary.overdue_count', 2)
            ->assertJsonPath('summary.overdue_amount', 90000)
            ->assertJsonPath('summary.pending_count', 3)
            ->assertJsonPath('summary.pending_amount', 600000)
            ->assertJsonPath('summary.collected_month', 50000)
            ->assertJsonPath('overdue.*.number', ['FAC-2026-0001', 'FAC-2026-0002'])
            ->assertJsonPath('overdue.*.due', [50000, 40000])
            ->assertJsonPath('overdue.*.days_late', [43, 13])
            ->assertJsonPath('overdue.0.url', route('invoices.show', $durand))
            ->assertJsonPath('pending.*.number', ['DEV-2026-0001', 'DEV-2026-0002', 'DEV-2026-0003'])
            ->assertJsonPath('pending.0.amount', 200000)
            ->assertJsonPath('pending.0.valid_until', '2026-10-20')
            ->assertJsonPath('today.*.time', ['jour 2/3', '9h00 – 10h00', ''])
            ->assertJsonPath('today.*.what', ['Réfection de toiture', 'Visite pour devis (métré)', 'Commander les tuiles'])
            ->assertJsonPath('today.*.place', ['Olivet', 'Orléans', null])
            ->assertJsonPath('today.2.client', null);
        $this->assertStringContainsString('Durand', (string) $response->json('overdue.0.client'));
        $this->assertStringContainsString('Leroy', (string) $response->json('today.1.client'));

        // Elle n'ouvre rien d'autre, et les autres clés n'ouvrent pas le widget.
        $this->withToken($widget)->getJson('/api/v1/argent')->assertForbidden();
        $this->withToken($widget)->getJson('/api/v1/clients')->assertForbidden();
        $this->withToken($widget)->postJson('/api/v1/devis', [])->assertForbidden();
        $this->withToken(ApiToken::issue($admin, 'App Argent', 'argent'))->getJson('/api/v1/widget')->assertForbidden();
        $this->withToken(ApiToken::issue($admin, 'Claude'))->getJson('/api/v1/widget')->assertForbidden();
        $this->withoutToken()->getJson('/api/v1/widget')->assertUnauthorized();
    }

    public function test_a_commercial_key_is_refused_and_a_quiet_day_reads_zero(): void
    {
        $commercial = User::factory()->create(['role' => 'commercial']);
        $this->withToken(ApiToken::issue($commercial, 'Widget iPhone', 'widget'))->getJson('/api/v1/widget')->assertUnauthorized();

        $this->withToken(ApiToken::issue($this->admin(), 'Widget iPhone', 'widget'))->getJson('/api/v1/widget')->assertOk()
            ->assertJsonPath('summary.to_collect', 0)
            ->assertJsonPath('summary.overdue_count', 0)
            ->assertJsonPath('summary.pending_amount', 0)
            ->assertJsonPath('summary.collected_month', 0)
            ->assertJsonPath('overdue', [])
            ->assertJsonPath('pending', [])
            ->assertJsonPath('today', []);
    }
}
