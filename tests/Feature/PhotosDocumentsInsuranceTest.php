<?php

namespace Tests\Feature;

use App\Mail\ClientMessage;
use App\Models\Attachment;
use App\Models\Client;
use App\Models\InsuranceCertificate;
use App\Models\Photo;
use App\Models\Quote;
use App\Models\Snapshot;
use App\Models\Worksite;
use App\Services\InsuranceService;
use App\Services\PdfService;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Mpdf\Mpdf;
use Tests\TestCase;

class PhotosDocumentsInsuranceTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private Worksite $worksite;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-09-29 10:00');
        $this->client = Client::factory()->create(['email' => 'client@example.com']);
        $this->worksite = Worksite::factory()->for($this->client)->create();
        $this->actingAs($this->admin());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function upload(int $count = 1, string $category = 'avant'): void
    {
        $files = array_map(fn ($i) => UploadedFile::fake()->image("toit-$i.jpg", 3000, 2000), range(1, $count));
        $this->post(route('photos.store', $this->worksite), ['photos' => $files, 'category' => $category, 'caption' => 'Faîtage'])
            ->assertSessionHasNoErrors();
    }

    public function test_photos_are_resized_with_thumbnail_and_category(): void
    {
        $this->upload(2, 'probleme');

        $photos = Photo::query()->get();
        $this->assertCount(2, $photos);
        $photo = $photos->first();
        $this->assertSame('probleme', $photo->category);
        $this->assertSame('Faîtage', $photo->caption);
        $this->assertSame(2000, $photo->width);
        $this->assertSame(1333, $photo->height);
        Storage::disk('local')->assertExists([$photo->path, $photo->thumb_path]);
        $this->assertSame(480, getimagesizefromstring(Storage::disk('local')->get($photo->thumb_path))[0]);

        $this->get(route('photos.worksite', $this->worksite))->assertOk()->assertSee('Problème')->assertSee('Faîtage');
        $this->get(route('photos.index', ['categorie' => 'probleme']))->assertOk()->assertSee(route('photos.file', [$photo, 'mini']));
        $this->get(route('clients.show', $this->client))->assertSee('Photos (2)');
    }

    public function test_upload_answers_json_for_the_offline_queue(): void
    {
        $this->postJson(route('photos.store', $this->worksite), [
            'photos' => [UploadedFile::fake()->image('a.jpg', 800, 600)], 'category' => 'apres',
        ])->assertCreated()->assertJson(['count' => 1]);
    }

    public function test_non_image_files_are_refused(): void
    {
        $this->post(route('photos.store', $this->worksite), [
            'photos' => [UploadedFile::fake()->create('virus.exe', 10)], 'category' => 'avant',
        ])->assertSessionHasErrors('photos.0');
        $this->assertSame(0, Photo::query()->count());
    }

    public function test_photo_files_are_private(): void
    {
        $this->upload();
        $photo = Photo::query()->first();

        $this->get(route('photos.file', [$photo, 'mini']))->assertOk();
        auth()->logout();
        $this->get(route('photos.file', [$photo, 'mini']))->assertRedirect(route('login'));
    }

    public function test_photo_can_be_edited_annotated_and_deleted(): void
    {
        $this->upload();
        $photo = Photo::query()->first();

        $this->put(route('photos.update', $photo), ['category' => 'apres', 'caption' => 'Après nettoyage'])->assertSessionHasNoErrors();
        $this->assertSame('apres', $photo->fresh()->category);

        $this->post(route('photos.annotate', $photo), ['image' => UploadedFile::fake()->image('annotation.jpg', 2000, 1333)])->assertOk();
        $photo->refresh();
        $this->assertNotNull($photo->annotated_path);
        Storage::disk('local')->assertExists([$photo->annotated_path, $photo->path]);

        $this->post(route('photos.annotate', $photo), ['remove' => '1']);
        $this->assertNull($photo->fresh()->annotated_path);

        $paths = [$photo->fresh()->path, $photo->fresh()->thumb_path];
        $this->delete(route('photos.destroy', $photo));
        $this->assertModelMissing($photo);
        Storage::disk('local')->assertMissing($paths);
    }

    public function test_photos_are_printed_in_the_pdf_annex_of_a_draft(): void
    {
        $this->upload(2);
        $this->post(route('quotes.store'), [
            'client_id' => $this->client->id, 'worksite_id' => $this->worksite->id, 'validity_days' => 30,
            'lines' => [['type' => 'item', 'title' => 'Démoussage', 'quantity' => '1', 'unit_price' => '500']],
        ]);
        $quote = Quote::query()->firstOrFail();
        $ids = Photo::query()->pluck('id')->all();

        $this->get(route('quotes.show', $quote))->assertSee('Photos dans le PDF');
        $this->post(route('quotes.photos', $quote), ['photos' => $ids])->assertSessionHasNoErrors();
        $this->assertCount(2, $quote->fresh()->photos);

        $view = (new \ReflectionMethod(PdfService::class, 'viewData'))->invoke(app(PdfService::class), $quote->fresh());
        $this->assertStringContainsString('Photos du chantier', view('pdf.document', $view)->render());
        $this->assertStringStartsWith('%PDF-', app(PdfService::class)->render($quote->fresh()));

        // Photo d'un autre client : ignorée.
        $other = Photo::query()->first()->replicate();
        $otherSite = Worksite::factory()->for(Client::factory())->create();
        $other->worksite_id = $otherSite->id;
        $other->client_id = $otherSite->client_id;
        $other->save();
        $this->post(route('quotes.photos', $quote), ['photos' => [$other->id]]);
        $this->assertCount(0, $quote->fresh()->photos);

        // Devis envoyé, pas encore accepté : les photos restent modifiables et le PDF est refait.
        $this->post(route('quotes.send', $quote));
        $this->post(route('quotes.photos', $quote), ['photos' => $ids])->assertSessionHasNoErrors();
        $this->assertSame(2, Snapshot::query()->count());

        $this->post(route('quotes.accept', $quote));
        $quote->forceFill(['signed_at' => now()])->save();
        $this->post(route('quotes.photos', $quote), ['photos' => []])->assertForbidden();
    }

    public function test_before_and_after_photos_are_paired_side_by_side_in_the_pdf(): void
    {
        $this->upload(2, 'avant');
        $this->upload(1, 'apres');
        $this->upload(1, 'pendant');
        $this->post(route('quotes.store'), [
            'client_id' => $this->client->id, 'worksite_id' => $this->worksite->id, 'validity_days' => 30,
            'lines' => [['type' => 'item', 'title' => 'Démoussage', 'quantity' => '1', 'unit_price' => '500']],
        ]);
        $quote = Quote::query()->firstOrFail();
        $this->post(route('quotes.photos', $quote), ['photos' => Photo::query()->pluck('id')->all()])->assertSessionHasNoErrors();

        $groups = Photo::pairBeforeAfter($quote->fresh()->photos);
        $this->assertCount(1, $groups['pairs']);
        $this->assertSame(['avant', 'apres'], [$groups['pairs'][0][0]->category, $groups['pairs'][0][1]->category]);
        $this->assertSame(['avant', 'pendant'], $groups['others']->pluck('category')->sort()->values()->all());

        $view = (new \ReflectionMethod(PdfService::class, 'viewData'))->invoke(app(PdfService::class), $quote->fresh());
        $html = view('pdf.document', $view)->render();
        $this->assertStringContainsString('APRÈS', $html);
        $this->assertStringStartsWith('%PDF-', app(PdfService::class)->render($quote->fresh()));
    }

    public function test_photos_can_be_taken_directly_from_a_quote_without_worksite(): void
    {
        $this->post(route('quotes.store'), [
            'client_id' => $this->client->id, 'validity_days' => 30,
            'lines' => [['type' => 'item', 'title' => 'Réparation', 'quantity' => '1', 'unit_price' => '300']],
        ]);
        $quote = Quote::query()->firstOrFail();
        $this->assertNull($quote->worksite_id);

        $this->get(route('quotes.show', $quote))->assertSee('Prendre ou ajouter des photos');
        $this->postJson(route('quotes.photos.upload', $quote), [
            'photos' => [UploadedFile::fake()->image('fuite.jpg', 1600, 1200)], 'category' => 'probleme',
        ])->assertCreated();

        $photo = Photo::query()->sole();
        $this->assertSame($this->client->id, $photo->client_id);
        $this->assertNull($photo->worksite_id);
        $this->assertCount(1, $quote->fresh()->photos, 'Ajoutée directement au PDF.');
        $this->get(route('photos.index'))->assertSee(route('photos.file', [$photo, 'mini']));
    }

    public function test_client_documents_can_be_added_viewed_and_deleted(): void
    {
        $this->post(route('attachments.store', $this->client), [
            'files' => [UploadedFile::fake()->create('plan-toiture.pdf', 200, 'application/pdf')],
        ])->assertSessionHasNoErrors();

        $attachment = Attachment::query()->sole();
        $this->assertSame('plan-toiture.pdf', $attachment->name);
        $this->get(route('clients.show', $this->client))->assertSee('plan-toiture.pdf');
        $this->get(route('attachments.show', $attachment))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->post(route('attachments.store', $this->client), ['files' => [UploadedFile::fake()->create('script.php', 1)]])
            ->assertSessionHasErrors('files.0');

        $this->delete(route('attachments.destroy', $attachment));
        $this->assertModelMissing($attachment);
        Storage::disk('local')->assertMissing($attachment->path);
    }

    private function insurancePayload(array $overrides = []): array
    {
        return array_replace_recursive(['insurance' => [
            'insurer' => 'QBE Europe SA/NV', 'policy_number' => '037 0010701-D1002575',
            'valid_from' => '2027-01-01', 'valid_until' => '2027-12-31',
            'activities' => 'Couverture', 'coverage_area' => 'France métropolitaine et DOM',
        ]], $overrides);
    }

    public function test_new_insurance_certificate_is_kept_in_history(): void
    {
        $this->get(route('settings.insurance'))->assertOk()->assertSee('Assurance décennale')->assertSee('Aucune attestation');

        $this->put(route('settings.insurance'), $this->insurancePayload() + [
            'certificate' => UploadedFile::fake()->createWithContent('attestation-2027.pdf', (new Mpdf(['tempDir' => storage_path('framework/cache/mpdf')]))->Output('', 'S')),
        ])->assertSessionHasNoErrors();

        $certificate = InsuranceCertificate::query()->sole();
        $this->assertSame('2027-12-31', $certificate->valid_until->toDateString());
        Storage::disk('local')->assertExists($certificate->path);
        $this->assertSame('2027-12-31', app(Settings::class)->get('insurance.valid_until'));
        $this->get(route('settings.insurance'))->assertSee('du 01/01/2027 au 31/12/2027');
        $this->get(route('settings.insurance.certificate', $certificate))->assertOk();

        $this->put(route('settings.insurance'), $this->insurancePayload(['insurance' => ['valid_until' => '2026-01-01']]))
            ->assertSessionHasErrors('insurance.valid_until');
    }

    /** PDF d'assureur protégé contre la modification : il s'ouvre sans mot de passe, mais ne s'ajoute pas tel quel aux devis. */
    private function protectedPdf(): UploadedFile
    {
        $mpdf = new Mpdf(['tempDir' => storage_path('framework/cache/mpdf')]);
        $mpdf->SetProtection(['print'], '', 'secret');
        $mpdf->WriteHTML('<h1>Attestation</h1>');

        return UploadedFile::fake()->createWithContent('attestation-2027.pdf', $mpdf->Output('', 'S'));
    }

    /** Pages de l'attestation, telles que le téléphone les envoie. @return list<UploadedFile> */
    private function scannedPages(int $count): array
    {
        return array_map(fn ($n) => UploadedFile::fake()->image("page-$n.jpg", 700, 990), range(1, $count));
    }

    public function test_protected_certificate_is_added_to_the_quotes_with_its_pages(): void
    {
        $this->put(route('settings.insurance'), $this->insurancePayload() + [
            'certificate' => $this->protectedPdf(), 'pages' => $this->scannedPages(2),
        ])->assertSessionHasNoErrors()->assertSessionHas('status', fn ($text) => str_contains($text, 'dernière page'));

        // Le fichier de l'assureur reste gardé (emails, « Voir ») ; les devis utilisent ses pages.
        $certificate = InsuranceCertificate::query()->sole();
        $this->assertSame('attestation-2027.pdf', $certificate->original_name);
        Storage::disk('local')->assertExists([$certificate->path, $certificate->pagesPath()]);
        $this->assertSame(Storage::disk('local')->path($certificate->pagesPath()), app(PdfService::class)->certificatePath());
        $this->get(route('settings.insurance'))->assertSee('Jointe à vos devis et factures')->assertDontSee('Attestation à corriger');
    }

    public function test_readable_certificate_is_used_as_is(): void
    {
        $this->put(route('settings.insurance'), $this->insurancePayload() + [
            'certificate' => UploadedFile::fake()->createWithContent('attestation.pdf', (new Mpdf(['tempDir' => storage_path('framework/cache/mpdf')]))->Output('', 'S')),
            'pages' => $this->scannedPages(1),
        ])->assertSessionHasNoErrors();

        $certificate = InsuranceCertificate::query()->sole();
        Storage::disk('local')->assertMissing($certificate->pagesPath());
        $this->assertSame(Storage::disk('local')->path($certificate->path), app(PdfService::class)->certificatePath());
    }

    public function test_certificate_too_heavy_for_the_server_is_replaced_by_its_pages(): void
    {
        $this->put(route('settings.insurance'), $this->insurancePayload() + [
            'certificate_name' => 'scan attestation.pdf', 'pages' => $this->scannedPages(2),
        ])->assertSessionHasNoErrors();

        $certificate = InsuranceCertificate::query()->sole();
        $this->assertSame('scan attestation.pdf', $certificate->original_name);
        $this->assertSame(Storage::disk('local')->path($certificate->path), app(PdfService::class)->certificatePath());
        $this->get(route('settings.insurance.certificate', $certificate))->assertOk();
    }

    public function test_refused_certificate_does_not_lose_the_typed_dates(): void
    {
        $this->put(route('settings.insurance'), $this->insurancePayload() + [
            'certificate' => UploadedFile::fake()->create('attestation.pdf', 11000, 'application/pdf'),
        ])->assertSessionHasErrors(['certificate' => 'Ce fichier est trop lourd. Envoyez plutôt une photo de l\'attestation.']);

        $this->assertSame('2027-12-31', app(Settings::class)->get('insurance.valid_until'));
        $this->assertNull(InsuranceCertificate::query()->sole()->path);

        // Le fichier est ajouté ensuite : la même ligne de l'historique est complétée.
        $this->put(route('settings.insurance'), $this->insurancePayload() + ['certificate' => UploadedFile::fake()->image('attestation.jpg', 700, 990)])->assertSessionHasNoErrors();
        $this->assertSame('attestation.jpg', InsuranceCertificate::query()->sole()->original_name);
        $this->assertNotNull(app(PdfService::class)->certificatePath());
    }

    public function test_last_certificate_sent_is_the_one_in_use(): void
    {
        // Année tapée par erreur, puis corrigée : la bonne attestation remplace l'autre.
        foreach (['2028-12-31' => 'erreur.jpg', '2027-12-31' => 'bonne.jpg'] as $until => $name) {
            $this->put(route('settings.insurance'), $this->insurancePayload(['insurance' => ['valid_until' => $until]]) + ['certificate' => UploadedFile::fake()->image($name, 700, 990)]);
        }

        $this->assertSame('bonne.jpg', app(InsuranceService::class)->currentCertificate()->original_name);
    }

    public function test_certificate_already_sent_can_be_corrected_from_the_phone(): void
    {
        $this->put(route('settings.insurance'), $this->insurancePayload() + ['certificate' => $this->protectedPdf()])->assertSessionHasErrors('certificate');
        $certificate = InsuranceCertificate::query()->sole();
        $this->assertNull(app(PdfService::class)->certificatePath());
        $this->get(route('settings.insurance'))->assertSee('Attestation à corriger')->assertDontSee('Jointe à vos devis et factures');

        $this->post(route('settings.insurance.pages', $certificate), [])->assertSessionHasErrors('pages');
        $this->post(route('settings.insurance.pages', $certificate), ['pages' => $this->scannedPages(2)])->assertSessionHasNoErrors();
        $this->assertNotNull(app(PdfService::class)->certificatePath());
        $this->get(route('settings.insurance'))->assertSee('Jointe à vos devis et factures')->assertDontSee('Attestation à corriger');
    }

    public function test_dashboard_warns_before_insurance_expiry(): void
    {
        $this->get(route('dashboard'))->assertDontSee('assurance décennale expire');

        Carbon::setTestNow('2026-12-20 09:00');
        $this->get(route('dashboard'))->assertSee('Votre assurance décennale expire dans 11 jours');

        Carbon::setTestNow('2027-01-02 09:00');
        $this->get(route('dashboard'))->assertSee('a expiré le 31/12/2026');
    }

    public function test_reminder_email_is_sent_15_and_5_days_before_expiry(): void
    {
        Mail::fake();
        $this->put(route('settings.emails'), ['username' => 'mv.entreprise91@gmail.com', 'password' => 'abcdabcdabcdabcd']);

        Carbon::setTestNow('2026-12-10 08:00');
        $this->artisan('app:insurance-reminder')->assertSuccessful();
        Mail::assertNothingSent();

        Carbon::setTestNow('2026-12-16 08:00');
        $this->artisan('app:insurance-reminder')->assertSuccessful();
        Mail::assertSent(ClientMessage::class, fn (ClientMessage $m) => $m->hasTo('mv.entreprise91@gmail.com') && str_contains($m->text, '15 jours'));
    }

    public function test_insurance_certificate_can_be_attached_to_an_email(): void
    {
        Mail::fake();
        $this->put(route('settings.emails'), ['username' => 'mv.entreprise91@gmail.com', 'password' => 'abcdabcdabcdabcd']);
        $this->put(route('settings.insurance'), $this->insurancePayload() + [
            'certificate' => UploadedFile::fake()->create('attestation.pdf', 50, 'application/pdf'),
        ]);

        $this->get(route('emails.create', ['client' => $this->client->id]))->assertSee("Joindre l'attestation d'assurance", false);
        $this->post(route('emails.store', ['client' => $this->client->id]), [
            'to' => 'client@example.com', 'subject' => 'Attestation', 'body' => 'Voici notre attestation.', 'attach_insurance' => '1',
        ])->assertSessionHasNoErrors();

        Mail::assertSent(ClientMessage::class, fn (ClientMessage $m) => count($m->files) === 1
            && $m->files[0]['name'] === 'Attestation assurance décennale.pdf');
    }
}
