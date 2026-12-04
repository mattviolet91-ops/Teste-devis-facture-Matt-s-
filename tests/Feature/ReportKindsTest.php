<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\MaintenanceReminder;
use App\Models\Quote;
use App\Models\Report;
use App\Models\User;
use App\Models\Worksite;
use App\Services\PdfService;
use App\Services\PushService;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

/** Rapport de vérification, certificat d'entretien / de travaux, procès-verbal de réception et cachet. */
class ReportKindsTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private Worksite $worksite;

    /** @var list<string> */
    private array $pushes = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-04 10:00');
        Storage::fake('local');
        $push = Mockery::mock(PushService::class);
        $push->shouldReceive('send')->andReturnUsing(function ($title) {
            $this->pushes[] = $title;

            return 1;
        });
        $this->app->instance(PushService::class, $push);
        $this->actingAs($this->admin());
        $this->client = Client::factory()->create(['civility' => 'M.', 'first_name' => 'Paul', 'last_name' => 'Garnier', 'email' => 'garnier@example.com']);
        $this->worksite = Worksite::factory()->for($this->client)->create(['address' => '12 rue des Lilas', 'postal_code' => '91300', 'city' => 'Massy']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function html(Report $report, array $extra = []): string
    {
        $settings = app(Settings::class);

        return view('pdf.report', $extra + [
            'report' => $report->fresh(), 'company' => $settings->group('company'), 'insurance' => $settings->group('insurance'),
            'colors' => $settings->group('branding'), 'logo' => null,
        ])->render();
    }

    private function acceptedQuote(): Quote
    {
        $this->post(route('quotes.store'), [
            'client_id' => $this->client->id, 'worksite_id' => $this->worksite->id, 'title' => 'Réfection de la couverture', 'validity_days' => 30,
            'lines' => [['type' => 'item', 'title' => 'Couverture en tuiles', 'quantity' => '1', 'unit_price' => '8000']],
        ])->assertSessionHasNoErrors();
        $quote = Quote::query()->latest('id')->firstOrFail();
        $this->post(route('quotes.send', $quote));
        $this->post(route('quotes.accept', $quote));

        return $quote->fresh();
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

    public function test_verification_report_with_a_checklist_and_a_repair_quote(): void
    {
        $this->get(route('clients.show', $this->client))->assertSee('Rapports et certificats')->assertSee('Rapport de vérification')->assertSee('Procès-verbal de réception');
        $this->get(route('reports.create', ['client' => $this->client->id, 'type' => 'verification']))->assertOk()
            ->assertSee('Points contrôlés')->assertSee('Faîtage')->assertSee('Gouttières et chéneaux')->assertSee('Autre point (facultatif)');

        $this->post(route('reports.store'), [
            'kind' => 'verification', 'client_id' => $this->client->id, 'worksite_id' => $this->worksite->id,
            'title' => 'Vérification avant vente', 'visit_date' => '2026-12-03',
            'items' => [
                ['label' => 'Couverture (tuiles, ardoises, plaques)', 'state' => 'repair', 'comment' => '6 tuiles cassées côté nord'],
                ['label' => 'Faîtage', 'state' => 'ok', 'comment' => ''],
                ['label' => 'Gouttières et chéneaux', 'state' => 'urgent', 'comment' => 'Gouttière décrochée au-dessus de la porte'],
                ['label' => 'Cheminée et souches', 'state' => '', 'comment' => ''],
                ['label' => 'Abri de jardin', 'state' => 'watch', 'comment' => 'Mousses', 'custom' => '1'],
                ['label' => '', 'state' => 'ok', 'custom' => '1'],
            ],
            'overall' => '',
            'findings' => 'Toiture saine pour son âge.',
            'recommendations' => 'Refixer la gouttière rapidement.',
        ])->assertSessionHasNoErrors();
        $report = Report::query()->sole();
        $this->assertSame(['verification', null], [$report->kind, $report->number]);
        $this->assertSame(['Couverture (tuiles, ardoises, plaques)', 'Faîtage', 'Gouttières et chéneaux', 'Abri de jardin'], array_column($report->checkedItems(), 'label'));
        $this->assertSame('urgent', $report->overall(), 'Le point le plus grave donne l\'état général.');

        $this->get(route('reports.show', $report))->assertOk()->assertSee('Travaux urgents à réaliser')->assertSee('Abri de jardin')
            ->assertSee('Faire le devis des réparations')->assertDontSee('Cheminée et souches');
        $html = $this->html($report);
        $this->assertStringContainsString('Rapport de vérification', $html);
        $this->assertStringContainsString('État général : Travaux urgents à réaliser', $html);
        $this->assertStringContainsString('Gouttière décrochée au-dessus de la porte', $html);
        $this->assertStringContainsString('sans démontage ni sondage', $html);
        $this->assertStringStartsWith('%PDF', app(PdfService::class)->renderReport($report));

        // Devis des réparations : une ligne par point à réparer, l'urgent d'abord, à chiffrer.
        $this->post(route('reports.quote', $report))->assertRedirect();
        $quote = Quote::query()->sole();
        $this->assertSame(['draft', $this->client->id], [$quote->status, $quote->client_id]);
        $this->assertSame(['Gouttières et chéneaux (urgent)', 'Couverture (tuiles, ardoises, plaques)'], $quote->lines->pluck('title')->all());
        $this->assertSame([0, 0], $quote->lines->pluck('unit_price')->map(fn ($p) => (int) $p)->all());
        $this->post(route('reports.quote', $report))->assertRedirect(route('quotes.show', $quote));
        $this->assertSame(1, Quote::query()->count());

        // Modifier garde les points saisis et l'état choisi à la main.
        $this->get(route('reports.edit', $report))->assertOk()->assertSee('Abri de jardin')->assertSee('6 tuiles cassées côté nord');
        $this->put(route('reports.update', $report), [
            'kind' => 'verification', 'client_id' => $this->client->id, 'title' => 'Vérification avant vente', 'visit_date' => '2026-12-03',
            'items' => [['label' => 'Faîtage', 'state' => 'watch']], 'overall' => 'good',
        ])->assertSessionHasNoErrors();
        $this->assertSame('good', $report->fresh()->overall());
    }

    public function test_maintenance_certificate_is_numbered_and_plans_the_next_maintenance(): void
    {
        $this->get(route('reports.create', ['client' => $this->client->id, 'type' => 'certificate']))->assertOk()
            ->assertSee('Ce que certifie le document')->assertSee('Démoussage de la toiture')->assertSee('Prochain entretien conseillé');

        $this->post(route('reports.store'), [
            'kind' => 'certificate', 'client_id' => $this->client->id, 'worksite_id' => $this->worksite->id, 'title' => 'Entretien annuel',
            'visit_date' => '2026-12-02', 'issued_on' => '2026-12-04', 'maintenance' => '1', 'works' => '0',
        ])->assertSessionHasErrors('operations');

        $this->post(route('reports.store'), [
            'kind' => 'certificate', 'client_id' => $this->client->id, 'worksite_id' => $this->worksite->id, 'title' => 'Entretien annuel',
            'visit_date' => '2026-12-02', 'issued_on' => '2026-12-04', 'maintenance' => '1', 'works' => '0',
            'operations' => ['Démoussage de la toiture', 'Traitement hydrofuge'], 'operations_other' => "Nettoyage du vélux\n",
            'next_maintenance' => '24',
        ])->assertSessionHasNoErrors()->assertSessionHas('status', fn ($s) => str_contains($s, 'Certificat CERT-2026-0001 enregistré'));
        $report = Report::query()->sole();
        $this->assertSame(['certificate', 'CERT-2026-0001', 'Certificat d\'entretien'], [$report->kind, $report->number, $report->documentTitle()]);

        $reminder = MaintenanceReminder::query()->sole();
        $this->assertSame([$this->client->id, '2028-12-02', 'pending'], [$reminder->client_id, $reminder->due_on->toDateString(), $reminder->status]);
        $this->assertStringContainsString('CERT-2026-0001', $reminder->label);

        $html = $this->html($report);
        $this->assertStringContainsString('N° CERT-2026-0001', $html);
        $this->assertStringContainsString('certifie avoir réalisé', $html);
        $this->assertStringContainsString('Nettoyage du vélux', $html);
        $this->assertStringContainsString('Prochain entretien conseillé', $html);
        $this->assertStringContainsString('Certificat établi pour servir et valoir ce que de droit.', $html);
        $this->assertStringContainsString('Fait à ', $html);
        $this->assertStringContainsString('Cachet et signature de l\'entreprise', $html);
        $this->assertStringContainsString('data:image/png;base64,', $this->html($report, ['stamp' => 'data:image/png;base64,AAAA']), 'Le cachet est imprimé quand il existe.');
        $this->assertStringStartsWith('%PDF', app(PdfService::class)->renderReport($report));
        $this->assertStringContainsString('CERT-2026-0001', app(PdfService::class)->reportFilename($report));

        // Plus de rappel : il est retiré.
        $this->put(route('reports.update', $report), [
            'kind' => 'certificate', 'client_id' => $this->client->id, 'title' => 'Entretien annuel', 'visit_date' => '2026-12-02', 'issued_on' => '2026-12-04',
            'maintenance' => '1', 'works' => '0', 'operations' => ['Démoussage de la toiture'], 'next_maintenance' => '0',
        ])->assertSessionHasNoErrors();
        $this->assertSame(0, MaintenanceReminder::query()->count());
        $this->assertSame('CERT-2026-0001', $report->fresh()->number, 'Le numéro ne change pas.');

        // Second certificat : numéro suivant.
        $this->post(route('reports.store'), [
            'kind' => 'certificate', 'client_id' => $this->client->id, 'title' => 'Entretien', 'visit_date' => '2026-12-04', 'issued_on' => '2026-12-04',
            'maintenance' => '1', 'operations' => ['Démoussage de la toiture'],
        ])->assertSessionHasNoErrors();
        $this->assertSame('CERT-2026-0002', Report::query()->latest('id')->first()->number);
        $this->get(route('settings.numbering'))->assertSee('Certificats');
    }

    public function test_works_certificate_from_an_accepted_quote(): void
    {
        $quote = $this->acceptedQuote();
        $this->get(route('quotes.show', $quote))->assertSee('Certificat de travaux')->assertSee('Réception des travaux');
        $this->get(route('reports.create', ['type' => 'certificate', 'devis' => $quote->id]))->assertOk()->assertSee('Réfection de la couverture');

        $base = ['kind' => 'certificate', 'client_id' => $this->client->id, 'title' => 'Réfection de la couverture', 'visit_date' => '2026-12-03', 'issued_on' => '2026-12-04'];
        $this->post(route('reports.store'), $base + ['maintenance' => '0', 'works' => '0'])->assertSessionHasErrors('maintenance');
        $this->post(route('reports.store'), $base + ['works' => '1'])->assertSessionHasErrors('work_done');
        $other = Client::factory()->create();
        $this->post(route('reports.store'), $base + ['works' => '1', 'work_done' => 'Couverture neuve', 'quote_ref' => Quote::query()->forceCreate(['client_id' => $other->id, 'status' => 'draft', 'validity_days' => 30])->id])
            ->assertSessionHasErrors('quote_ref');

        $this->post(route('reports.store'), $base + ['works' => '1', 'work_done' => 'Couverture neuve en tuiles mécaniques.', 'works_start' => '2026-11-24', 'quote_ref' => $quote->id])
            ->assertSessionHasNoErrors();
        $report = Report::query()->sole();
        $this->assertSame(['Certificat de travaux', $quote->id], [$report->documentTitle(), $report->detail('quote_id')]);
        $this->assertSame(0, MaintenanceReminder::query()->count());

        $html = $this->html($report, ['refQuote' => $quote]);
        $this->assertStringContainsString('Travaux réalisés du 24/11/2026 au 03/12/2026', $html);
        $this->assertStringContainsString('Devis n° '.$quote->number, $html);
        $this->assertStringContainsString('Assurance décennale', $html);
    }

    public function test_reception_report_signed_on_site_then_locked(): void
    {
        $quote = $this->acceptedQuote();
        $this->get(route('reports.create', ['type' => 'reception', 'devis' => $quote->id]))->assertOk()->assertSee('Décision du client');

        $base = ['kind' => 'reception', 'client_id' => $this->client->id, 'title' => 'Réfection de la couverture', 'visit_date' => '2026-12-04',
            'work_done' => 'Réfection complète de la couverture.', 'quote_ref' => $quote->id, 'works_end' => '2026-12-03'];
        $this->post(route('reports.store'), $base + ['reserves_mode' => 'with'])->assertSessionHasErrors('recommendations');
        $this->post(route('reports.store'), $base + ['reserves_mode' => 'with', 'recommendations' => 'Tuile de rive à recaler.', 'reserves_deadline' => '2026-12-31'])
            ->assertSessionHasNoErrors();
        $report = Report::query()->sole();
        $this->assertTrue($report->detail('reserves'));
        $this->get(route('reports.show', $report))->assertSee('À faire signer')->assertSee('Faire signer sur place');
        $this->get(route('clients.show', $this->client))->assertSee('À signer');

        $this->get(route('reports.on-site', $report))->assertOk()->assertSee('Réception avec réserves')->assertSee('Tuile de rive à recaler.')
            ->assertSee('Réserves levées au plus tard le 31/12/2026')->assertSee('Je signe le procès-verbal');
        $this->post(route('reports.on-site.sign', $report), ['name' => 'Paul Garnier', 'signature' => $this->signature()])->assertSessionHasErrors('agree');
        $this->post(route('reports.on-site.sign', $report), ['name' => 'Paul Garnier', 'signature' => $this->signature(), 'agree' => '1'])
            ->assertRedirect(route('reports.show', $report));

        $report->refresh();
        $this->assertTrue($report->isSigned());
        $this->assertSame(['Paul Garnier', true], [$report->detail('signature.name'), $report->detail('signature.on_site')]);
        Storage::disk('local')->assertExists($report->detail('signature.path'));
        $this->assertSame([], $this->pushes, 'Signé devant l\'artisan : pas de notification.');

        $this->get(route('reports.show', $report))->assertSee('Signé par')->assertDontSee('Faire signer sur place');
        $this->get(route('reports.edit', $report))->assertForbidden();
        $this->put(route('reports.update', $report), $base + ['reserves_mode' => 'none'])->assertForbidden();
        $this->delete(route('reports.destroy', $report))->assertForbidden();
        $this->get(route('reports.on-site', $report))->assertForbidden();

        $html = $this->html($report, ['refQuote' => $quote, 'clientSignature' => Storage::disk('local')->path($report->detail('signature.path'))]);
        $this->assertStringContainsString('Procès-verbal de réception des travaux', $html);
        $this->assertStringContainsString('accepter la réception <b>avec les réserves</b> suivantes, à lever au plus tard le 31/12/2026', $html);
        $this->assertStringContainsString('garantie décennale (10 ans)', $html);
        $this->assertStringContainsString('Signé sur place le 04/12/2026', $html);
        $this->assertStringStartsWith('%PDF', app(PdfService::class)->renderReport($report));
    }

    public function test_reception_report_signed_online_by_the_client(): void
    {
        $this->post(route('reports.store'), ['kind' => 'reception', 'client_id' => $this->client->id, 'title' => 'Zinguerie', 'visit_date' => '2026-12-04',
            'work_done' => 'Remplacement des gouttières.', 'reserves_mode' => 'none'])->assertSessionHasNoErrors();
        $report = Report::query()->sole();
        $this->assertSame(false, $report->detail('reserves'));
        $url = $report->publicUrl();
        $token = $report->fresh()->public_token;

        auth()->logout();
        $this->get(route('portal.report', $token))->assertOk()->assertSee('Réception sans réserve')->assertSee('Je signe le procès-verbal')
            ->assertSee(route('portal.report.pdf', $token), false);
        $this->get(route('portal.report.pdf', $token))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->post(route('portal.report.sign', $token), ['name' => 'Paul Garnier', 'signature' => 'pas une image', 'agree' => '1'])->assertSessionHasErrors('signature');
        $this->post(route('portal.report.sign', $token), ['name' => 'Paul Garnier', 'signature' => $this->signature(), 'agree' => '1'])
            ->assertRedirect(route('portal.report', $token));

        $this->assertTrue($report->fresh()->isSigned());
        $this->assertFalse($report->fresh()->detail('signature.on_site'));
        $this->assertContains('Procès-verbal de réception signé', $this->pushes);
        $this->get(route('portal.report', $token))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->post(route('portal.report.sign', $token), ['name' => 'X', 'signature' => $this->signature(), 'agree' => '1'])->assertStatus(409);
        $this->assertStringEndsWith('/r/'.$token, $url);
    }

    public function test_certificates_and_receptions_are_reserved_to_the_manager(): void
    {
        $this->post(route('reports.store'), ['kind' => 'certificate', 'client_id' => $this->client->id, 'title' => 'Entretien', 'visit_date' => '2026-12-04',
            'issued_on' => '2026-12-04', 'maintenance' => '1', 'operations' => ['Démoussage de la toiture']])->assertSessionHasNoErrors();
        $certificate = Report::query()->sole();

        $this->actingAs(User::factory()->create(['role' => 'commercial']));
        $this->get(route('clients.show', $this->client))->assertOk()->assertSee('Rapport de vérification')
            ->assertDontSee('Procès-verbal de réception')->assertDontSee(route('reports.show', $certificate), false);
        $this->get(route('reports.create', ['client' => $this->client->id, 'type' => 'certificate']))->assertForbidden();
        $this->get(route('reports.create', ['client' => $this->client->id, 'type' => 'reception']))->assertForbidden();
        $this->post(route('reports.store'), ['kind' => 'reception', 'client_id' => $this->client->id, 'title' => 'X', 'visit_date' => '2026-12-04', 'work_done' => 'X', 'reserves_mode' => 'none'])->assertForbidden();
        foreach (['reports.show', 'reports.edit', 'reports.pdf'] as $route) {
            $this->get(route($route, $certificate))->assertForbidden();
        }
        $this->post(route('reports.photos', $certificate), ['photos' => []])->assertForbidden();

        // Le rapport de vérification reste ouvert aux commerciaux.
        $this->get(route('reports.create', ['client' => $this->client->id, 'type' => 'verification']))->assertOk();
        $this->post(route('reports.store'), ['kind' => 'verification', 'client_id' => $this->client->id, 'title' => 'Vérification', 'visit_date' => '2026-12-04',
            'items' => [['label' => 'Faîtage', 'state' => 'ok']]])->assertSessionHasNoErrors();
    }

    public function test_lists_and_stamp_are_set_in_the_settings(): void
    {
        $this->put(route('settings.documents'), [
            'pdf' => ['waste_mention' => 'Déchets évacués.', 'verification_points' => "Faîtage\n\nFaîtage\nVélux du salon ", 'maintenance_operations' => "Démoussage\nNettoyage des chéneaux"],
        ])->assertSessionHasNoErrors();
        $this->assertSame("Faîtage\nVélux du salon", app(Settings::class)->get('pdf.verification_points'));
        $this->get(route('reports.create', ['client' => $this->client->id, 'type' => 'verification']))->assertSee('Vélux du salon')->assertDontSee('Gouttières et chéneaux');
        $this->get(route('reports.create', ['client' => $this->client->id, 'type' => 'certificate']))->assertSee('Nettoyage des chéneaux');

        // Cachet : déposé dans Apparence, servi au gérant seulement, jamais par l'adresse publique.
        $this->get(route('settings.branding'))->assertSee('Cachet et signature de l\'entreprise', false);
        $this->post(route('settings.branding'), [
            'color_accent' => '#3CBDE8', 'color_primary' => '#494949', 'color_text' => '#2C3E50', 'color_background' => '#ECF0F1',
            'font_heading' => 'Montserrat', 'font_body' => 'Figtree', 'stamp' => UploadedFile::fake()->image('cachet.png', 400, 200),
        ])->assertSessionHasNoErrors();
        $path = app(Settings::class)->get('branding.stamp_path');
        Storage::disk('local')->assertExists($path);
        $this->get(route('settings.branding.stamp'))->assertOk();
        $this->get('/marque/cachet')->assertNotFound();

        $this->actingAs(User::factory()->create(['role' => 'commercial']));
        $this->get(route('settings.branding.stamp'))->assertForbidden();
        auth()->logout();
        $this->get(route('settings.branding.stamp'))->assertRedirect(route('login'));
    }
}
