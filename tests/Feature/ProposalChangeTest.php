<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Expense;
use App\Models\Intervention;
use App\Models\Quote;
use App\Models\User;
use App\Services\JobCostService;
use App\Services\PushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\TestCase;

/**
 * Le client a signé une proposition, puis préfère finalement une autre méthode :
 * l'autre proposition lui est reproposée ; quand il l'accepte, elle remplace la première.
 */
class ProposalChangeTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    /** @var list<array{0: string, 1: string}> */
    private array $pushes = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-04 10:00');
        Mail::fake();
        $push = Mockery::mock(PushService::class);
        $push->shouldReceive('send')->andReturnUsing(function ($title, $body) {
            $this->pushes[] = [$title, $body];

            return 1;
        });
        $this->app->instance(PushService::class, $push);
        $this->actingAs($this->admin());
        $this->client = Client::factory()->create(['civility' => 'Mme', 'last_name' => 'Morel', 'email' => 'morel@example.com']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A (tuiles, 9 000 € HT) et B (bac acier, 7 500 € HT) envoyées ; le client signe A en ligne. */
    private function signedA(): array
    {
        $this->post(route('quotes.store'), [
            'client_id' => $this->client->id, 'title' => 'Toiture de la maison', 'validity_days' => 30,
            'lines' => [['type' => 'item', 'title' => 'Réfection complète en tuiles', 'quantity' => '1', 'unit_price' => '9000']],
        ])->assertSessionHasNoErrors();
        $a = Quote::query()->latest('id')->firstOrFail();
        $this->post(route('quotes.proposal.add', $a), ['current_label' => 'Réfection en tuiles', 'new_label' => 'Couverture en bac acier']);
        $b = Quote::query()->latest('id')->firstOrFail();
        $this->put(route('quotes.update', $b), [
            'client_id' => $this->client->id, 'title' => 'Toiture de la maison', 'validity_days' => 30,
            'lines' => [['type' => 'item', 'title' => 'Couverture en bac acier', 'quantity' => '1', 'unit_price' => '7500']],
        ])->assertSessionHasNoErrors();
        $this->post(route('quotes.send', $a));
        $a->refresh();
        $this->post(route('portal.quote.sign', $a->public_token), ['name' => 'Claire Morel', 'signature' => $this->signature(), 'agree' => '1']);

        return [$a->fresh(), $b->fresh()];
    }

    private function signature(): string
    {
        $image = imagecreatetruecolor(300, 120);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imageline($image, 10, 60, 290, 70, imagecolorallocate($image, 0, 0, 0));
        ob_start();
        imagepng($image);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }

    public function test_the_client_changes_his_mind_and_signs_the_other_proposal(): void
    {
        [$a, $b] = $this->signedA();
        $this->assertSame(['accepted', 'not_chosen'], [$a->status, $b->status]);

        // Le chantier de A est préparé : intervention prévue et frais.
        $project = app(JobCostService::class)->projectForQuote($a);
        $this->post(route('planning.store'), ['kind' => 'chantier', 'client_id' => $this->client->id, 'quote_id' => $a->id, 'title' => 'Toiture Morel', 'starts_on' => '2027-01-11'])
            ->assertSessionHasNoErrors();
        $expense = Expense::query()->forceCreate(['spent_on' => '2026-12-04', 'label' => 'Tuiles', 'amount_ttc' => 120000, 'quote_id' => $a->id, 'project_id' => $project->id]);

        $this->get(route('quotes.show', $b))->assertOk()->assertSee('Le client préfère finalement cette proposition ?')->assertSee('Le client préfère cette proposition');
        $this->post(route('quotes.proposal.reopen', $b))->assertRedirect(route('quotes.show', $b))
            ->assertSessionHas('status', fn ($s) => str_contains($s, 'reproposée au client, valable jusqu\'au 03/01/2027') && str_contains($s, "la proposition {$a->number} reste acceptée"));
        $b->refresh();
        $this->assertSame(['accepted', 'sent', '2027-01-03'], [$a->fresh()->status, $b->status, $b->valid_until->toDateString()]);
        $this->get(route('quotes.show', $b))->assertSee('Proposition reproposée au client.')->assertSee('Le client garde la proposition A');

        // Le client voit qu'il peut changer, ou garder son choix.
        auth()->logout();
        $this->get(route('portal.quote', $b->public_token))->assertOk()
            ->assertSee('Vous préférez cette proposition ?')->assertSee('Vous aviez accepté la')->assertSee('le 04/12/2026')
            ->assertSee('Je garde la proposition A')->assertSee('J&#039;accepte la proposition B', false)
            ->assertSee('La proposition A que vous aviez acceptée sera alors marquée « non retenue ».', false)
            ->assertDontSee('Refuser toutes les propositions');

        $this->post(route('portal.quote.sign', $b->public_token), ['name' => 'Claire Morel', 'signature' => $this->signature(), 'agree' => '1'])
            ->assertRedirect(route('portal.quote', $b->public_token));
        $a->refresh();
        $b->refresh();
        $this->assertSame(['not_chosen', 'accepted'], [$a->status, $b->status]);
        $this->assertNotNull($a->signed_at, 'La première signature reste gardée.');
        $this->assertSame($project->id, $b->project_id, 'Le chantier suit la nouvelle proposition.');
        $this->assertSame($b->id, (int) Intervention::query()->sole()->quote_id);
        $this->assertSame($b->id, (int) $expense->fresh()->quote_id);
        $this->assertTrue(collect($this->pushes)->contains(fn ($p) => str_contains($p[1], "Elle remplace la proposition {$a->number} qu'il avait acceptée")));

        $this->get(route('portal.quote', $a->public_token))->assertOk()->assertSee('Proposition non retenue')
            ->assertSee('Vous avez finalement choisi la')->assertSee('Ce choix remplace votre accord du 04/12/2026')->assertDontSee('Devis accepté');

        // Côté gérant : une seule proposition acceptée, la bonne.
        $this->actingAs($this->admin());
        $this->assertSame([$b->id], Quote::query()->where('status', 'accepted')->pluck('id')->all());
        $this->get(route('quotes.show', $a))->assertSee('Non retenu')->assertSee('Le client a choisi la proposition B (Couverture en bac acier)');
    }

    public function test_the_manager_records_the_new_choice_or_the_client_keeps_the_first_one(): void
    {
        [$a, $b] = $this->signedA();

        // Le client garde finalement A (réponse en ligne).
        $this->post(route('quotes.proposal.reopen', $b));
        auth()->logout();
        $this->post(route('portal.quote.keep', $b->fresh()->public_token))->assertRedirect(route('portal.quote', $a->public_token));
        $this->assertSame(['accepted', 'not_chosen'], [$a->fresh()->status, $b->fresh()->status]);
        $this->assertTrue(collect($this->pushes)->contains(fn ($p) => $p[0] === "Le client garde la proposition {$a->number}"));
        $this->post(route('portal.quote.keep', $b->fresh()->public_token))->assertStatus(409);

        // Même chose noté par le gérant.
        $this->actingAs($this->admin());
        $this->post(route('quotes.proposal.reopen', $b));
        $this->post(route('quotes.proposal.keep', $b))->assertSessionHas('status', fn ($s) => str_contains($s, 'de nouveau « Non retenu »'));
        $this->assertSame('not_chosen', $b->fresh()->status);

        // Accord donné par téléphone : « Accepté » remplace la proposition A.
        $this->post(route('quotes.proposal.reopen', $b));
        $this->post(route('quotes.accept', $b))->assertSessionHas('status', fn ($s) => str_contains($s, "Il remplace la proposition {$a->number}"));
        $this->assertSame(['not_chosen', 'accepted'], [$a->fresh()->status, $b->fresh()->status]);

        // A, déjà signée puis remplacée, ne peut plus être reproposée.
        $this->post(route('quotes.proposal.reopen', $a))->assertSessionHasErrors(['proposal' => 'Cette proposition a déjà été signée puis remplacée : pour la refaire, dupliquez-la en un nouveau devis.']);
    }

    public function test_no_change_once_the_first_proposal_is_invoiced(): void
    {
        [$a, $b] = $this->signedA();
        // Reproposée, puis un acompte est préparé sur A entre-temps.
        $this->post(route('quotes.proposal.reopen', $b));
        $this->post(route('quotes.invoice', $a), ['kind' => 'deposit', 'percent' => '30']);
        $this->assertSame(1, $a->invoices()->count());

        $this->post(route('quotes.accept', $b))->assertSessionHasErrors(['quote' => "La proposition {$a->number} a une facture en brouillon : mettez-la à la corbeille avant de changer de proposition."]);
        $this->assertSame(['accepted', 'sent'], [$a->fresh()->status, $b->fresh()->status]);

        auth()->logout();
        $this->get(route('portal.quote', $b->fresh()->public_token))->assertOk()
            ->assertSee('ne peut pas être acceptée en ligne pour le moment')->assertDontSee('J&#039;accepte la proposition B', false);
        $this->post(route('portal.quote.sign', $b->fresh()->public_token), ['name' => 'X', 'signature' => $this->signature(), 'agree' => '1'])->assertStatus(409);

        // Sans reproposition : le bouton n'est pas proposé, la raison est donnée.
        $this->actingAs($this->admin());
        $this->post(route('quotes.proposal.keep', $b));
        $this->get(route('quotes.show', $b))->assertSee('a une facture en brouillon')->assertDontSee('Le client préfère cette proposition</button>', false);
        $this->post(route('quotes.proposal.reopen', $b))->assertSessionHasErrors('proposal');
        $this->assertSame('not_chosen', $b->fresh()->status);
    }

    public function test_a_reopened_proposal_is_not_followed_up_automatically_and_stays_with_its_author(): void
    {
        [$a, $b] = $this->signedA();
        $this->post(route('quotes.proposal.reopen', $b));
        $this->put(route('settings.emails'), ['username' => 'atelier.essai@example.com', 'password' => 'abcdabcdabcdabcd']);
        $this->put(route('settings.emails.quote-follow-ups'), ['quotes_auto' => '1', 'quotes_first_days' => 7, 'quotes_second_days' => 15])->assertSessionHasNoErrors();
        Carbon::setTestNow('2026-12-20 10:30');
        $this->artisan('app:quote-follow-ups')->expectsOutputToContain('0 devis relancé(s)');

        $this->actingAs(User::factory()->create(['role' => 'commercial']));
        $this->post(route('quotes.proposal.keep', $b))->assertForbidden();
        $this->post(route('quotes.proposal.reopen', $a))->assertForbidden();
    }
}
