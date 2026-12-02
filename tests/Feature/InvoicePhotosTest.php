<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\Photo;
use App\Models\User;
use App\Models\Worksite;
use App\Services\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Photos en annexe d'une facture : depuis la page Modifier, et après l'envoi. */
class InvoicePhotosTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private Worksite $worksite;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow('2026-09-29 10:00');
        $this->client = Client::factory()->create();
        $this->worksite = Worksite::factory()->for($this->client)->create();
        $this->actingAs($this->admin());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function invoice(bool $sent): Invoice
    {
        $service = app(InvoiceService::class);
        $invoice = $service->saveDraft($service->blank($this->client->id, $this->worksite->id), [], [
            ['type' => 'item', 'title' => 'Réparation', 'quantity' => 1000, 'unit' => 'forfait', 'unit_price' => 35000, 'vat_rate' => 1000],
        ]);

        return $sent ? $service->send($invoice) : $invoice;
    }

    private function photo(): array
    {
        return ['photos' => [UploadedFile::fake()->image('toit.jpg', 800, 600)], 'category' => 'apres'];
    }

    public function test_edit_page_offers_photos(): void
    {
        $invoice = $this->invoice(false);

        $this->get(route('invoices.edit', $invoice))->assertOk()
            ->assertSee('Photos dans le PDF')->assertSee('data-editor-photos', false)
            ->assertSee(route('invoices.photos.upload', $invoice));
        $this->get(route('invoices.create'))->assertOk()->assertSee('enregistrez d\'abord le brouillon', false);
    }

    public function test_photos_can_be_added_to_a_sent_invoice_without_touching_amounts(): void
    {
        $invoice = $this->invoice(true);
        $total = $invoice->total_ttc;
        $versions = $invoice->snapshots()->count();

        $this->get(route('invoices.show', $invoice))->assertOk()->assertSee('Prendre ou ajouter des photos')->assertSee('reste archivée');
        $this->post(route('invoices.photos.upload', $invoice), $this->photo())->assertSessionHasNoErrors();

        $invoice->refresh();
        $this->assertCount(1, $invoice->photos);
        $this->assertSame($total, $invoice->total_ttc);
        $this->assertSame('sent', $invoice->status);
        $this->assertSame($versions + 1, $invoice->snapshots()->count(), 'Nouvelle version du PDF, l\'ancienne gardée.');

        // Retirer la photo : nouvelle sélection vide.
        $this->post(route('invoices.photos', $invoice), ['photos' => []])->assertSessionHasNoErrors();
        $this->assertCount(0, $invoice->fresh()->photos);

        // Le client la voit sur son lien quand elle est cochée.
        $photo = Photo::query()->firstOrFail();
        $this->post(route('invoices.photos', $invoice), ['photos' => [$photo->id]]);
        $this->get('/f/'.$invoice->public_token)->assertOk()->assertSee('/photos/'.$photo->id.'/', false);
    }

    public function test_cancelled_invoices_and_credit_notes_stay_locked(): void
    {
        $invoice = $this->invoice(true);
        $invoice->forceFill(['status' => 'cancelled'])->save();
        $this->post(route('invoices.photos.upload', $invoice), $this->photo())->assertForbidden();

        $credit = $this->invoice(false);
        $credit->forceFill(['kind' => 'credit', 'status' => 'sent'])->save();
        $this->post(route('invoices.photos.upload', $credit), $this->photo())->assertForbidden();
    }

    public function test_commercial_cannot_add_photos_to_someone_elses_invoice(): void
    {
        $invoice = $this->invoice(true);
        $this->actingAs(User::factory()->create(['role' => 'commercial']));

        $this->post(route('invoices.photos.upload', $invoice), $this->photo())->assertForbidden();
        $this->assertCount(0, $invoice->fresh()->photos);
    }
}
