<?php

namespace Tests\Feature;

use App\Http\Middleware\RestoreExpiredForm;
use App\Mail\ClientMessage;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\Snapshot;
use App\Services\MyposGateway;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ClientPortalTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-09-30 10:00');
        Mail::fake();
        $this->client = Client::factory()->create(['civility' => 'Mme', 'first_name' => 'Hélène', 'last_name' => 'Dupont', 'email' => 'helene@example.com']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sentQuote(): Quote
    {
        $this->actingAs($this->admin());
        $this->put(route('settings.emails'), ['username' => 'mv.entreprise91@gmail.com', 'password' => 'abcdabcdabcdabcd']);
        $this->post(route('quotes.store'), [
            'client_id' => $this->client->id, 'title' => 'Traitement de toiture', 'validity_days' => 30,
            'lines' => [['type' => 'item', 'title' => 'Démoussage', 'quantity' => '1', 'unit_price' => '1500']],
        ]);
        $quote = Quote::query()->latest('id')->firstOrFail();
        $this->post(route('quotes.send', $quote));
        auth()->logout();

        return $quote->fresh();
    }

    /** Petite image PNG valide (signature). */
    private function signature(): string
    {
        $image = imagecreatetruecolor(300, 120);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imageline($image, 10, 60, 290, 70, imagecolorallocate($image, 0, 0, 0));
        ob_start();
        imagepng($image);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }

    public function test_client_opens_the_quote_without_account_and_you_are_notified(): void
    {
        $quote = $this->sentQuote();
        $url = $quote->publicUrl();
        $this->assertMatchesRegularExpression('#/d/[A-Za-z0-9]{48}$#', $url);

        $this->get(route('portal.quote', $quote->public_token))->assertOk()
            ->assertSee('Devis DEV-2026-0001')->assertSee('Démoussage')->assertSee('J\'accepte le devis', false)
            ->assertDontSee('Se déconnecter');

        $this->assertNotNull($quote->fresh()->viewed_at);
        Mail::assertSent(ClientMessage::class, fn (ClientMessage $m) => $m->hasTo('mv.entreprise91@gmail.com') && str_contains($m->mailSubject, 'consulté'));

        $this->get(route('portal.quote.pdf', $quote->public_token))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_unknown_token_and_drafts_are_not_found(): void
    {
        $this->get('/d/'.str_repeat('a', 48))->assertNotFound();

        $this->actingAs($this->admin());
        $this->post(route('quotes.store'), [
            'client_id' => $this->client->id, 'validity_days' => 30,
            'lines' => [['type' => 'item', 'title' => 'A', 'quantity' => '1', 'unit_price' => '10']],
        ]);
        $draft = Quote::query()->firstOrFail();
        $draft->publicUrl();
        auth()->logout();

        $this->get(route('portal.quote', $draft->fresh()->public_token))->assertNotFound();
    }

    public function test_client_signs_and_accepts_online(): void
    {
        $quote = $this->sentQuote();

        $this->post(route('portal.quote.sign', $quote->public_token), [
            'name' => 'Hélène Dupont', 'signature' => $this->signature(), 'agree' => '1',
        ], ['REMOTE_ADDR' => '203.0.113.7'])->assertSessionHasNoErrors()->assertRedirect(route('portal.quote', $quote->public_token));

        $quote->refresh();
        $this->assertSame('accepted', $quote->status);
        $this->assertSame('Hélène Dupont', $quote->signed_name);
        $this->assertSame('203.0.113.7', $quote->signed_ip);
        Storage::disk('local')->assertExists($quote->signature_path);
        $this->assertSame('client', $quote->client->fresh()->status);
        $this->assertSame(2, Snapshot::query()->where('document_id', $quote->id)->count(), 'PDF figé de nouveau avec la signature.');
        Mail::assertSent(ClientMessage::class, fn (ClientMessage $m) => str_contains($m->mailSubject, 'accepté'));

        $this->get(route('portal.quote', $quote->public_token))->assertSee('Devis accepté')->assertDontSee('J\'accepte le devis', false);
        $this->post(route('portal.quote.sign', $quote->public_token), ['name' => 'X', 'signature' => $this->signature(), 'agree' => '1'])->assertStatus(409);

        $this->actingAs($this->admin());
        $this->get(route('quotes.show', $quote))->assertSee('Signé en ligne par')->assertSee('Hélène Dupont');
        $this->get(route('quotes.signature', $quote))->assertOk();
    }

    public function test_draft_is_numbered_and_signed_on_site_without_notification(): void
    {
        $this->actingAs($this->admin());
        $this->post(route('quotes.store'), [
            'client_id' => $this->client->id, 'title' => 'Démoussage', 'validity_days' => 30,
            'lines' => [['type' => 'item', 'title' => 'Démoussage', 'quantity' => '1', 'unit_price' => '900']],
        ]);
        $quote = Quote::query()->latest('id')->firstOrFail();

        $this->get(route('quotes.show', $quote))->assertSee('Faire signer sur place');
        $this->get(route('quotes.on-site', $quote))->assertOk()
            ->assertSee('J\'accepte le devis', false)->assertDontSee('Se déconnecter');

        // Écran resté ouvert trop longtemps avant la signature : dit en orange, sur ce gabarit aussi.
        $this->withSession([RestoreExpiredForm::KEY => ['url' => route('quotes.on-site', $quote), 'input' => ['name' => 'Hélène D.'], 'at' => now()->timestamp]])
            ->get(route('quotes.on-site', $quote))->assertOk()->assertSee('value="Hélène D."', false)
            ->assertSee('<div class="alert alert-warning" role="status">La page était restée ouverte trop longtemps', false);

        $this->post(route('quotes.on-site.sign', $quote), ['name' => 'Hélène Dupont', 'signature' => $this->signature(), 'agree' => '1'])
            ->assertSessionHasNoErrors()->assertRedirect(route('quotes.show', $quote));

        $quote->refresh();
        $this->assertSame('DEV-2026-0001', $quote->number);
        $this->assertSame('accepted', $quote->status);
        $this->assertTrue($quote->signed_on_site);
        Mail::assertNotSent(ClientMessage::class);

        $this->get(route('quotes.show', $quote))->assertSee('Signé sur place par')->assertDontSee('Faire signer sur place');
        $this->get(route('quotes.on-site', $quote))->assertForbidden();
        $this->post(route('quotes.on-site.sign', $quote), ['name' => 'X', 'signature' => $this->signature(), 'agree' => '1'])->assertForbidden();
    }

    public function test_signature_name_and_agreement_are_required(): void
    {
        $quote = $this->sentQuote();

        $this->post(route('portal.quote.sign', $quote->public_token), ['name' => '', 'signature' => '', 'agree' => ''])
            ->assertSessionHasErrors(['name', 'signature', 'agree']);
        $this->post(route('portal.quote.sign', $quote->public_token), ['name' => 'Hélène', 'signature' => 'data:image/png;base64,AAAA', 'agree' => '1'])
            ->assertSessionHasErrors('signature');

        $this->assertSame('sent', $quote->fresh()->status);
    }

    public function test_client_can_refuse_or_request_a_change(): void
    {
        $quote = $this->sentQuote();

        $this->post(route('portal.quote.change', $quote->public_token), ['comment' => 'Ajouter les gouttières'])->assertSessionHasNoErrors();
        $this->assertSame('Ajouter les gouttières', $quote->fresh()->client_comment);
        $this->assertSame('sent', $quote->fresh()->status);
        Mail::assertSent(ClientMessage::class, fn (ClientMessage $m) => str_contains($m->mailSubject, 'Demande de modification'));

        $this->post(route('portal.quote.refuse', $quote->public_token), ['comment' => 'Trop cher'])->assertSessionHasNoErrors();
        $this->assertSame('refused', $quote->fresh()->status);
        $this->assertStringContainsString('Trop cher', $quote->fresh()->refusal_reason);
    }

    public function test_expired_quote_cannot_be_signed(): void
    {
        $quote = $this->sentQuote();
        Carbon::setTestNow('2026-11-15 10:00');

        $this->get(route('portal.quote', $quote->public_token))->assertSee('Devis expiré');
        $this->post(route('portal.quote.sign', $quote->public_token), ['name' => 'X', 'signature' => $this->signature(), 'agree' => '1'])->assertStatus(409);
    }

    public function test_email_contains_the_client_link(): void
    {
        $this->actingAs($this->admin());
        $this->put(route('settings.emails'), ['username' => 'mv.entreprise91@gmail.com', 'password' => 'abcdabcdabcdabcd']);
        $this->post(route('quotes.store'), [
            'client_id' => $this->client->id, 'validity_days' => 30,
            'lines' => [['type' => 'item', 'title' => 'A', 'quantity' => '1', 'unit_price' => '10']],
        ]);
        $quote = Quote::query()->firstOrFail();

        $this->get(route('emails.create', ['devis' => $quote->id]))->assertSee('{lien}');
        $this->post(route('emails.store', ['devis' => $quote->id]), [
            'to' => 'helene@example.com', 'subject' => 'Votre devis {numero}', 'body' => 'Acceptez en ligne : {lien}',
        ])->assertSessionHasNoErrors();

        $url = $quote->fresh()->publicUrl();
        Mail::assertSent(ClientMessage::class, function (ClientMessage $m) use ($url) {
            $html = $m->render();

            return str_contains($m->text, $url)
                && $m->buttonUrl === $url
                && str_contains($html, 'href="'.$url.'"')
                && str_contains($html, 'Voir et accepter le devis')
                && substr_count($html, $url) === 1;
        });
        $this->get(route('quotes.show', $quote))->assertSee('Envoyer au client')->assertSee($url)->assertSee('Voici votre devis n° DEV-2026-0001');
    }

    public function test_invoice_link_shows_and_downloads_the_invoice(): void
    {
        $this->actingAs($this->admin());
        $this->post(route('invoices.store'), [
            'client_id' => $this->client->id, 'due_days' => 30,
            'lines' => [['type' => 'item', 'title' => 'Réparation', 'quantity' => '1', 'unit_price' => '250']],
        ]);
        $invoice = Invoice::query()->firstOrFail();
        $this->post(route('invoices.send', $invoice));
        $token = basename($invoice->fresh()->publicUrl());
        auth()->logout();

        $this->get(route('portal.invoice', $token))->assertOk()->assertSee('Facture FAC-2026-0001')->assertSee('Réparation');
        $this->get(route('portal.invoice.pdf', $token))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertNotNull($invoice->fresh()->viewed_at);
    }

    public function test_card_button_only_appears_when_mypos_is_enabled(): void
    {
        $this->actingAs($this->admin());
        $this->post(route('invoices.store'), [
            'client_id' => $this->client->id, 'due_days' => 30,
            'lines' => [['type' => 'item', 'title' => 'Réparation', 'quantity' => '1', 'unit_price' => '250']],
        ]);
        $invoice = Invoice::query()->firstOrFail();
        $this->post(route('invoices.send', $invoice));
        $token = basename($invoice->fresh()->publicUrl());

        // Les anciens liens de paiement manuels ne sont plus utilisés : sans myPOS, pas de bouton.
        app(Settings::class)->set(['bank.card_link' => 'https://mypos.com/@mattscouverture']);
        $invoice->forceFill(['payment_link' => 'https://mypos.com/pay/abc123'])->save();
        $this->get(route('portal.invoice', $token))->assertDontSee('Payer par carte bancaire')->assertDontSee('mypos.com/', false);
        $this->get(route('invoices.show', $invoice))->assertSee('activez myPOS');

        $key = openssl_pkey_new(['private_key_bits' => 1024]);
        openssl_pkey_export($key, $pem);
        $package = base64_encode(json_encode(['sid' => '000000000000123', 'cn' => '61938166610', 'pk' => $pem, 'pc' => openssl_pkey_get_details($key)['key'], 'idx' => 1]));
        app(Settings::class)->set(['mypos.enabled' => true, 'mypos.test' => false, 'mypos.package' => MyposGateway::encryptPackage($package)]);
        $this->get(route('portal.invoice', $token))->assertSee('Payer par carte bancaire')->assertSee(route('portal.invoice.pay', $token), false);

        // Facture réglée : plus de bouton.
        $this->post(route('payments.store', $invoice), ['amount' => '250', 'paid_at' => today()->toDateString(), 'method' => 'mypos']);
        $this->get(route('portal.invoice', $token))->assertSee('Facture réglée')->assertDontSee('Payer par carte bancaire');
    }

    public function test_client_address_only_serves_client_pages(): void
    {
        config(['entreprise.client_url' => 'https://devis.matts-couverture.fr', 'app.url' => 'https://test.matts-couverture.fr']);
        $quote = $this->sentQuote();

        $this->assertStringStartsWith('https://devis.matts-couverture.fr/d/', $quote->publicUrl());
        $this->get('https://devis.matts-couverture.fr/d/'.$quote->public_token)->assertOk()->assertSee('Devis DEV-2026-0001');
        $this->get('https://devis.matts-couverture.fr/d/'.$quote->public_token.'/pdf')->assertOk();

        $this->get('https://devis.matts-couverture.fr/connexion')->assertNotFound();
        $this->get('https://devis.matts-couverture.fr/devis')->assertNotFound();
        $this->get('https://devis.matts-couverture.fr/')->assertRedirect(route('portal.home'));
        foreach (['portal.home', 'portal.cgv', 'portal.refunds', 'portal.legal', 'portal.payment'] as $page) {
            $this->get('https://devis.matts-couverture.fr'.parse_url(route($page), PHP_URL_PATH))->assertOk();
        }

        // L'espace de gestion reste sur son adresse.
        $this->get('https://test.matts-couverture.fr/connexion')->assertOk();
    }

    public function test_public_pages_required_for_card_payments(): void
    {
        // Accueil : présentation, paiement par carte, liens vers les pages obligatoires.
        $home = $this->get(route('portal.home'))->assertOk()->assertSee('Paiement en ligne')->assertSee('myPOS')->assertSee('Mastercard')
            ->assertSee(route('portal.cgv'))->assertSee(route('portal.refunds'))->assertSee(route('portal.legal'))->assertSee(route('portal.request'));

        // Conditions générales et politique de remboursement : articles affichés avec leur titre.
        $this->get(route('portal.cgv'))->assertOk()->assertSee('Conditions générales de vente')->assertSee('3. Droit de rétractation')->assertSee('SIRET');
        $this->get(route('portal.refunds'))->assertOk()->assertSee('Remboursement et annulation')
            ->assertSee('2. Droit de rétractation')->assertSee('6. Modalités de remboursement')->assertSee('recrédité sur la carte utilisée');
        $this->get(route('portal.legal'))->assertOk()->assertSee('Mentions légales')->assertSee('o2switch')->assertSee('Hébergeur');

        // Modifiable dans les réglages.
        $this->actingAs($this->admin());
        $this->get(route('settings.documents'))->assertSee('Politique de remboursement et d&#039;annulation', false);
        $this->put(route('settings.documents'), ['pdf' => ['waste_mention' => 'Déchets évacués.', 'refund_policy' => '1. Essai. Texte de remboursement modifié.']])->assertSessionHasNoErrors();
        auth()->logout();
        $this->get(route('portal.refunds'))->assertSee('1. Essai')->assertSee('Texte de remboursement modifié');

        // Pied de page de chaque page client : liens obligatoires.
        $quote = $this->sentQuote();
        $this->get(route('portal.quote', $quote->public_token))->assertSee(route('portal.refunds'))->assertSee(route('portal.cgv'))->assertSee(route('portal.legal'));
    }

    public function test_client_finds_an_invoice_to_pay_with_its_number_and_email(): void
    {
        $quote = $this->sentQuote();
        $this->actingAs($this->admin());
        $this->post(route('quotes.accept', $quote));
        $this->post(route('quotes.invoice', $quote), ['kind' => 'standard']);
        $invoice = Invoice::query()->latest('id')->first();
        $this->post(route('invoices.send', $invoice));
        $invoice = $invoice->fresh();
        auth()->logout();

        $this->post(route('portal.payment.find'), ['number' => strtolower($invoice->number), 'check' => 'HELENE@example.com'])
            ->assertRedirect(route('portal.invoice', $invoice->public_token));
        $this->post(route('portal.payment.find'), ['number' => $invoice->number, 'check' => 'autre@example.com'])->assertSessionHasErrors('number');
        $this->post(route('portal.payment.find'), ['number' => 'FAC-2099-9999', 'check' => 'helene@example.com'])->assertSessionHasErrors('number');
    }
}
