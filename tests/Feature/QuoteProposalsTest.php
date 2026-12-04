<?php

namespace Tests\Feature;

use App\Mail\ClientMessage;
use App\Models\Client;
use App\Models\Quote;
use App\Models\User;
use App\Services\PdfService;
use App\Services\ProposalService;
use App\Services\PushService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\TestCase;

/**
 * Plusieurs propositions pour le même travail, selon des méthodes différentes : envoyées
 * ensemble (même numéro + lettre), le client en accepte une, les autres sont « Non retenu ».
 */
class QuoteProposalsTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-04 10:00');
        Mail::fake();
        $this->app->instance(PushService::class, Mockery::mock(PushService::class)->shouldIgnoreMissing());
        $this->actingAs($this->admin());
        $this->put(route('settings.emails'), ['username' => 'atelier.essai@example.com', 'password' => 'abcdabcdabcdabcd']);
        $this->client = Client::factory()->create(['civility' => 'Mme', 'last_name' => 'Morel', 'email' => 'morel@example.com']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function draft(string $price = '9000'): Quote
    {
        $this->post(route('quotes.store'), [
            'client_id' => $this->client->id, 'title' => 'Toiture de la maison', 'validity_days' => 30,
            'lines' => [['type' => 'item', 'title' => 'Réfection complète en tuiles', 'quantity' => '1', 'unit_price' => $price]],
        ])->assertSessionHasNoErrors();

        return Quote::query()->latest('id')->firstOrFail();
    }

    /** Deux propositions brouillon : A (tuiles, 9 000 €) et B (bac acier, 7 500 €). */
    private function twoDrafts(): array
    {
        $a = $this->draft();
        $this->post(route('quotes.proposal.add', $a), ['current_label' => 'Réfection en tuiles', 'new_label' => 'Couverture en bac acier'])
            ->assertSessionHasNoErrors();
        $b = Quote::query()->latest('id')->firstOrFail();
        $this->put(route('quotes.update', $b), [
            'client_id' => $this->client->id, 'title' => 'Toiture de la maison', 'validity_days' => 30,
            'lines' => [['type' => 'item', 'title' => 'Couverture en bac acier', 'quantity' => '1', 'unit_price' => '7500']],
        ])->assertSessionHasNoErrors();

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

    public function test_another_proposal_is_a_copy_in_the_same_group(): void
    {
        $a = $this->draft();
        $this->get(route('quotes.show', $a))->assertSee('Autre proposition')->assertSee('Méthode de ce devis');
        $this->post(route('quotes.proposal.add', $a), ['new_label' => 'Bac acier'])->assertSessionHasErrors('current_label');

        $response = $this->post(route('quotes.proposal.add', $a), ['current_label' => 'Réfection en tuiles', 'new_label' => 'Couverture en bac acier']);
        $b = Quote::query()->latest('id')->firstOrFail();
        $response->assertRedirect(route('quotes.edit', $b));
        $a->refresh();
        $this->assertNotNull($a->proposal_group);
        $this->assertSame($a->proposal_group, $b->proposal_group);
        $this->assertSame(['Réfection en tuiles', 'Couverture en bac acier'], [$a->proposal_label, $b->proposal_label]);
        $this->assertSame(['draft', 'draft'], [$a->status, $b->status]);
        $this->assertSame($a->lines->pluck('title')->all(), $b->lines->pluck('title')->all(), 'Copie complète, à adapter.');
        $this->assertSame(['A', 'B'], [$a->proposalLetter(), $b->proposalLetter()]);

        $this->get(route('quotes.show', $a))->assertOk()->assertSee('Propositions pour ce travail')
            ->assertSee('Couverture en bac acier')->assertSee('Proposition A : Réfection en tuiles');
        $this->get(route('quotes.index'))->assertSee('Proposition A/2 · Réfection en tuiles')->assertSee('Proposition B/2 · Couverture en bac acier');

        // Renommer la méthode d'un brouillon.
        $this->put(route('quotes.proposal.update', $b), ['proposal_label' => 'Bac acier laqué'])->assertRedirect(route('quotes.show', $b).'#propositions');
        $this->assertSame('Bac acier laqué', $b->fresh()->proposal_label);
    }

    public function test_proposals_are_sent_together_with_the_same_number_and_a_letter(): void
    {
        [$a, $b] = $this->twoDrafts();
        $this->post(route('quotes.send', $a))->assertSessionHasNoErrors()
            ->assertSessionHas('status', fn ($s) => str_contains($s, 'Propositions'));

        $a->refresh();
        $b->refresh();
        $this->assertSame(['sent', 'sent'], [$a->status, $b->status]);
        $this->assertMatchesRegularExpression('/^DEV-2026-\d+-A$/', $a->number);
        $this->assertSame(substr($a->number, 0, -1).'B', $b->number);
        $this->assertNotNull($b->public_token);

        $view = (new \ReflectionMethod(PdfService::class, 'viewData'))->invoke(app(PdfService::class), $b);
        $html = view('pdf.document', $view)->render();
        $this->assertStringContainsString('Proposition B sur 2', $html);
        $this->assertStringContainsString('Couverture en bac acier', $html);
        $this->assertStringContainsString('une seule proposition est à accepter', $html);

        // Proposition ajoutée après l'envoi : même numéro, lettre suivante.
        $this->post(route('quotes.proposal.add', $a), ['new_label' => 'Réparation et démoussage'])->assertSessionHasNoErrors();
        $c = Quote::query()->latest('id')->firstOrFail();
        $this->assertSame('C', $c->proposalLetter());
        $this->post(route('quotes.send', $c));
        $this->assertSame(substr($a->number, 0, -1).'C', $c->fresh()->number);
        $this->assertSame(['sent', 'sent'], [$a->fresh()->status, $b->fresh()->status], 'Les autres ne sont pas renvoyées.');
    }

    public function test_one_email_presents_all_proposals(): void
    {
        [$a, $b] = $this->twoDrafts();
        $this->get(route('emails.create', ['devis' => $a->id]))->assertOk()
            ->assertSee('Nous vous faisons 2 propositions pour ces travaux', false)->assertSee('Joindre aussi les PDF des 2 propositions');

        $this->post(route('emails.store', ['devis' => $a->id]), [
            'to' => 'morel@example.com', 'subject' => 'Vos devis {numero}', 'body' => 'Bonjour, choisissez en ligne : {lien}', 'attach_pdf' => '1',
        ])->assertSessionHasNoErrors();

        $this->assertSame(['sent', 'sent'], [$a->fresh()->status, $b->fresh()->status]);
        Mail::assertSentCount(1);
        Mail::assertSent(ClientMessage::class, function (ClientMessage $m) use ($a, $b) {
            return $m->hasTo('morel@example.com')
                && $m->buttonLabel === 'Voir les propositions et choisir'
                && str_starts_with((string) $m->pdf, '%PDF')
                && str_contains((string) $m->pdfName, $a->fresh()->number)
                && count($m->files) === 1 && str_contains($m->files[0]['name'], $b->fresh()->number);
        });
    }

    public function test_client_compares_and_signs_one_proposal_the_others_are_not_chosen(): void
    {
        [$a, $b] = $this->twoDrafts();
        $this->post(route('quotes.send', $a));
        $a->refresh();
        $b->refresh();
        auth()->logout();

        $this->get(route('portal.quote', $a->public_token))->assertOk()
            ->assertSee('Proposition A sur 2')->assertSee('Nos propositions pour ces travaux')
            ->assertSee('Réfection en tuiles')->assertSee('Couverture en bac acier')
            ->assertSee(route('portal.quote', $b->public_token), false)
            ->assertSee('J&#039;accepte la proposition A', false)->assertSee('Refuser toutes les propositions');

        $this->post(route('portal.quote.sign', $b->public_token), ['name' => 'Claire Morel', 'signature' => $this->signature(), 'agree' => '1'])
            ->assertRedirect(route('portal.quote', $b->public_token));

        $this->assertSame('accepted', $b->fresh()->status);
        $this->assertSame('not_chosen', $a->fresh()->status);
        $this->get(route('portal.quote', $a->public_token))->assertOk()->assertSee('Proposition non retenue')
            ->assertSee('Vous avez choisi la')->assertDontSee('J&#039;accepte la proposition', false);
        $this->post(route('portal.quote.sign', $a->public_token), ['name' => 'X', 'signature' => $this->signature(), 'agree' => '1'])->assertStatus(409);

        $this->actingAs($this->admin());
        $this->get(route('quotes.show', $a))->assertSee('Non retenu')->assertSee('Le client a choisi la proposition B (Couverture en bac acier)');
        // Un « non retenu » n'est pas un refus : les statistiques ne le comptent pas comme tel.
        $this->assertSame(0, Quote::query()->where('status', 'refused')->count());
    }

    public function test_client_can_refuse_all_proposals_and_the_manager_can_record_answers(): void
    {
        [$a, $b] = $this->twoDrafts();
        $this->post(route('quotes.send', $a));
        auth()->logout();
        $this->post(route('portal.quote.refuse', $a->fresh()->public_token), ['comment' => 'Trop cher'])->assertRedirect();
        $this->assertSame(['refused', 'refused'], [$a->fresh()->status, $b->fresh()->status]);

        // Réponse notée par le gérant : accepter B ferme A.
        $this->actingAs($this->admin());
        [$c, $d] = $this->twoDrafts();
        $this->post(route('quotes.send', $c));
        $this->post(route('quotes.accept', $d))->assertSessionHas('status', fn ($s) => str_contains($s, 'Non retenu'));
        $this->assertSame(['not_chosen', 'accepted'], [$c->fresh()->status, $d->fresh()->status]);

        // Refus noté par le gérant : une seule, ou toutes.
        [$e, $f] = $this->twoDrafts();
        $this->post(route('quotes.send', $e));
        $this->post(route('quotes.refuse', $e), ['refusal_reason' => 'Pas maintenant']);
        $this->assertSame(['refused', 'sent'], [$e->fresh()->status, $f->fresh()->status]);
        $this->post(route('quotes.refuse', $f), ['all_proposals' => '1']);
        $this->assertSame('refused', $f->fresh()->status);
    }

    public function test_a_modified_proposal_keeps_its_letter_and_group(): void
    {
        [$a, $b] = $this->twoDrafts();
        $this->post(route('quotes.send', $a));
        $b->refresh();
        $this->post(route('quotes.revise', $b))->assertRedirect();
        $draft = Quote::query()->where('replaces_id', $b->id)->firstOrFail();
        $this->assertSame([$b->proposal_group, 'Couverture en bac acier', 'B'], [$draft->proposal_group, $draft->proposal_label, $draft->proposalLetter()]);

        // L'email de la nouvelle version présente A et la nouvelle B (pas l'ancienne).
        $this->put(route('quotes.update', $draft), [
            'client_id' => $this->client->id, 'title' => 'Toiture de la maison', 'validity_days' => 30,
            'lines' => [['type' => 'item', 'title' => 'Couverture en bac acier laqué', 'quantity' => '1', 'unit_price' => '8000']],
        ])->assertSessionHasNoErrors();
        $draft->refresh();
        $this->assertSame([$a->id, $draft->id], ProposalService::offered($draft)->pluck('id')->all());
        $this->get(route('emails.create', ['devis' => $draft->id]))->assertOk()
            ->assertSee('B : Couverture en bac acier ('.Money::format((int) $draft->total_ttc).')', false)
            ->assertDontSee(Money::format((int) $b->total_ttc), false);

        $this->post(route('quotes.send', $draft));
        $this->assertSame($b->number.'-V2', $draft->fresh()->number);
        $this->assertSame('replaced', $b->fresh()->status);
        $this->assertSame('sent', $a->fresh()->status, 'L\'autre proposition n\'est pas touchée.');
        $this->assertSame(['A', 'B'], $a->fresh()->proposals()->map->proposalLetter()->all());
    }

    public function test_a_group_counts_once_on_the_dashboard_and_is_followed_up_once(): void
    {
        [$a, $b] = $this->twoDrafts();
        $this->post(route('quotes.send', $a));
        $single = $this->draft('500');
        $this->post(route('quotes.send', $single));

        $kpis = $this->get(route('dashboard'))->viewData('kpis');
        $this->assertSame(2, $kpis['pending_quotes'], 'Deux propositions = un seul devis en attente.');
        $this->assertSame((9000 + 500) * 100, $kpis['pending_amount'], 'Montant HT : la proposition la plus chère (9 000 €), pas la somme des deux.');

        $this->put(route('settings.emails.quote-follow-ups'), ['quotes_auto' => '1', 'quotes_first_days' => 7, 'quotes_second_days' => 15])->assertSessionHasNoErrors();
        Carbon::setTestNow('2026-12-12 10:30');
        $this->artisan('app:quote-follow-ups')->expectsOutputToContain('2 devis relancé(s)');
        Mail::assertSentCount(2);
        Mail::assertSent(ClientMessage::class, fn (ClientMessage $m) => str_contains($m->text, 'Pour rappel, nous vous avons fait 2 propositions pour ces travaux')
            && str_contains($m->text, 'B : Couverture en bac acier') && $m->buttonLabel === 'Voir les propositions et choisir');
        $this->assertSame([1, 1], [$a->fresh()->follow_up_count, $b->fresh()->follow_up_count]);
    }

    public function test_proposals_can_be_signed_on_site(): void
    {
        [$a, $b] = $this->twoDrafts();
        $this->get(route('quotes.on-site', $b))->assertOk()
            ->assertSee('Proposition B sur 2 : Couverture en bac acier')->assertSee('Une autre proposition vous convient mieux ?')
            ->assertSee(route('quotes.on-site', $a), false)->assertSee('J&#039;accepte la proposition B', false);

        // Le client choisit B sur place : les deux partent (numérotées), A n'est pas retenue.
        $this->post(route('quotes.on-site.sign', $b), ['name' => 'Claire Morel', 'signature' => $this->signature(), 'agree' => '1'])
            ->assertRedirect(route('quotes.show', $b));
        $a->refresh();
        $b->refresh();
        $this->assertSame(['not_chosen', 'accepted'], [$a->status, $b->status]);
        $this->assertSame([substr($b->number, 0, -1).'A', 'B'], [$a->number, substr($b->number, -1)]);
    }

    public function test_once_a_proposal_is_accepted_no_other_one_can_be_sent(): void
    {
        [$a, $b] = $this->twoDrafts();
        $this->post(route('quotes.send', $a));
        $this->post(route('quotes.proposal.add', $a->fresh()), ['new_label' => 'Réparation et démoussage'])->assertSessionHasNoErrors();
        $c = Quote::query()->latest('id')->firstOrFail();
        $this->post(route('quotes.accept', $a));
        $this->assertSame(['accepted', 'not_chosen', 'draft'], [$a->fresh()->status, $b->fresh()->status, $c->fresh()->status]);

        // La proposition C, restée en brouillon, ne part plus ; plus d'autre proposition possible.
        $this->post(route('quotes.send', $c))->assertSessionHasErrors(['send' => 'Le client a déjà accepté la proposition '.$a->fresh()->number.' (Réfection en tuiles) : celle-ci ne peut plus lui être envoyée. Mettez-la à la corbeille, ou dupliquez-la pour en faire un devis séparé.']);
        $this->assertSame('draft', $c->fresh()->status);
        $this->post(route('quotes.proposal.add', $c), ['new_label' => 'Autre'])->assertForbidden();
        $this->get(route('quotes.show', $c))->assertOk()->assertDontSee('data-open-sheet="proposal-dialog"', false);

        // La proposition non retenue, modifiée, ne repart pas non plus.
        $this->post(route('quotes.revise', $b))->assertRedirect();
        $draft = Quote::query()->where('replaces_id', $b->id)->firstOrFail();
        $this->post(route('quotes.send', $draft))->assertSessionHasErrors('send');
        $this->assertSame(['not_chosen', 'draft'], [$b->fresh()->status, $draft->fresh()->status]);
    }

    public function test_proposals_are_reserved_to_their_author(): void
    {
        $a = $this->draft();
        $this->actingAs(User::factory()->create(['role' => 'commercial']));
        $this->post(route('quotes.proposal.add', $a), ['current_label' => 'X', 'new_label' => 'Y'])->assertForbidden();
        $this->assertSame(1, Quote::query()->count());

        // Accepté : plus d'autre proposition possible.
        $this->actingAs($this->admin());
        $this->post(route('quotes.send', $a));
        $this->post(route('quotes.accept', $a));
        $this->post(route('quotes.proposal.add', $a), ['current_label' => 'X', 'new_label' => 'Y'])->assertForbidden();
    }
}
