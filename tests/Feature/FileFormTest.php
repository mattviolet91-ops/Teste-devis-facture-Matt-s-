<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\InsuranceCertificate;
use App\Models\Photo;
use App\Models\QuoteRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Formulaires avec un fichier : préparés et envoyés par public/js/app.js (en-tête X-File-Form),
 * car Safari sur iPhone les enverrait vides (« L'envoi n'est pas arrivé en entier »).
 */
class FileFormTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = ['X-File-Form' => '1', 'Accept' => 'text/html'];

    private function insurance(array $changes = []): array
    {
        return ['_method' => 'PUT', 'insurance' => array_merge([
            'insurer' => 'Assureur Essai', 'insurer_address' => '1 rue du Test', 'broker' => '', 'policy_number' => 'D-2027',
            'valid_from' => '2027-01-01', 'valid_until' => '2027-12-31', 'activities' => 'Couverture', 'coverage_area' => 'France',
        ], $changes)];
    }

    private function send(string $page, string $address, array $data): TestResponse
    {
        return $this->withHeaders(self::PHONE)->from($page)->post($address, $data);
    }

    public function test_phone_receives_the_page_to_open_and_that_page_shows_the_message(): void
    {
        Storage::fake('local');
        $this->actingAs($this->admin());

        $this->send('/reglages/assurance', '/reglages/assurance', $this->insurance() + ['certificate' => UploadedFile::fake()->image('attestation.jpg')])
            ->assertOk()->assertExactJson(['url' => url('/reglages/assurance')])->assertHeader('Content-Security-Policy');

        $this->assertSame('2027-12-31', InsuranceCertificate::query()->sole()->valid_until->toDateString());
        $this->flushHeaders()->get('/reglages/assurance')->assertOk()->assertSee('Assurance enregistrée')->assertSee('2027-12-31');
    }

    public function test_input_errors_are_shown_on_the_page_to_open(): void
    {
        $this->actingAs($this->admin());

        $this->send('/reglages/assurance', '/reglages/assurance', $this->insurance(['valid_until' => '2026-01-01', 'insurer' => 'Nouvel assureur']))
            ->assertOk()->assertExactJson(['url' => url('/reglages/assurance')]);

        $this->flushHeaders()->get('/reglages/assurance')->assertSee('La fin de validité doit être après le début.')->assertSee('Nouvel assureur');
    }

    public function test_place_in_the_page_is_kept(): void
    {
        Storage::fake('local');
        $this->actingAs($this->admin());
        $client = Client::factory()->create();

        $url = $this->send('/clients/'.$client->id, route('attachments.store', $client), ['files' => [UploadedFile::fake()->create('plan.pdf', 5, 'application/pdf')]])->assertOk()->json('url');

        $this->assertStringEndsWith('/clients/'.$client->id.'#documents', $url);
    }

    public function test_form_received_twice_is_recorded_once(): void
    {
        Storage::fake('local');
        $this->actingAs($this->admin());
        $data = $this->insurance() + ['_once' => 'essai-envoi-0123456789'];

        $this->send('/reglages/assurance', '/reglages/assurance', $data)->assertExactJson(['url' => url('/reglages/assurance')]);
        $this->send('/reglages/assurance', '/reglages/assurance', $data)->assertExactJson(['url' => url('/reglages/assurance')]);

        $this->assertSame(1, InsuranceCertificate::query()->count());
    }

    public function test_empty_or_expired_form_also_gives_a_page_to_open(): void
    {
        $this->actingAs($this->admin());

        $this->send('/reglages/assurance', '/reglages/assurance', [])->assertExactJson(['url' => url('/reglages/assurance?envoi=incomplet')]);
        auth()->logout();
        $this->send('/reglages/assurance', '/reglages/assurance', $this->insurance())->assertExactJson(['url' => route('login')]);
    }

    public function test_ordinary_form_is_redirected_as_before(): void
    {
        $this->actingAs($this->admin());

        $this->from('/reglages/assurance')->post('/reglages/assurance', $this->insurance())->assertRedirect('/reglages/assurance')->assertSessionHas('status');
    }

    public function test_client_can_send_photos_with_the_quote_request(): void
    {
        Storage::fake('local');
        $started = $this->get(route('portal.request'))->assertSee('js/app.js')->viewData('started');
        $this->travel(1)->minutes();

        $this->send(route('portal.request'), route('portal.request.store'), [
            'started' => $started, 'last_name' => 'Durand', 'phone' => '06 00 00 00 00', 'works' => [array_key_first(QuoteRequest::WORKS)], 'consent' => '1',
            'photos' => [UploadedFile::fake()->image('toit.jpg')],
        ])->assertExactJson(['url' => route('portal.request.thanks')]);

        $this->assertSame(1, Photo::query()->where('client_id', QuoteRequest::query()->sole()->client_id)->count());
    }

    public function test_warning_is_not_shown_with_a_success_message(): void
    {
        $this->actingAs($this->admin());

        $this->withSession(['status' => 'Assurance enregistrée.'])->get('/reglages/assurance?envoi=incomplet')
            ->assertSee('Assurance enregistrée.')->assertDontSee("L'envoi n'est pas arrivé en entier", false);
    }

    /** Tout champ « fichier » envoyé avec un formulaire passe par ce chemin (et jamais par « submit() », qui l'éviterait). */
    public function test_every_file_field_goes_through_the_safe_path(): void
    {
        foreach (File::allFiles(resource_path('views')) as $view) {
            $html = $view->getContents();
            if (preg_match('/<input[^>]*type="file"[^>]*\sname="/', $html) && str_contains($html, '<form')) {
                $this->assertStringContainsString('enctype="multipart/form-data"', $html, $view->getRelativePathname());
            }
        }
        $this->assertStringNotContainsString('input.form.submit()', file_get_contents(public_path('js/app.js')));
        $this->assertStringContainsString("indexOf('multipart/form-data') === 0) { return; }", file_get_contents(public_path('sw.js')));
    }
}
