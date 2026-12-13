<?php

namespace Tests\Feature;

use App\Models\CatalogItem;
use App\Models\Client;
use App\Models\Measurement;
use App\Models\Photo;
use App\Models\Quote;
use App\Models\User;
use App\Services\PdfService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Vue aérienne (image des tracés gardée avec le métré) et comparaison de deux variantes. */
class MeasurementVariantsTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private CatalogItem $treatment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->admin());
        $this->client = Client::factory()->create(['last_name' => 'Bernard']);
        $this->treatment = CatalogItem::query()->create(['name' => 'Traitement de toiture', 'unit' => 'm²', 'unit_price' => 800, 'vat_rate' => 1000, 'is_active' => true]);
    }

    private function form(array $overrides = []): array
    {
        return array_replace([
            'title' => 'Toiture Bernard (tuiles)',
            'client_id' => $this->client->id,
            'margin' => '10',
            'surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '10', 'h' => '5', 'count' => '2']],
            'services' => [['catalog_item_id' => (string) $this->treatment->id, 'basis' => 'surface:roof']],
            'materials' => ['demoussant' => ['key' => 'demoussant', 'on' => '1']],
        ], $overrides);
    }

    private function jpeg(): string
    {
        $image = imagecreatetruecolor(800, 600);
        imagefill($image, 0, 0, imagecolorallocate($image, 96, 128, 72));
        ob_start();
        imagejpeg($image, null, 80);

        return 'data:image/jpeg;base64,'.base64_encode((string) ob_get_clean());
    }

    public function test_aerial_image_is_kept_with_the_measurement_and_printed_with_the_quote(): void
    {
        $this->get(route('measurements.create'))->assertOk()
            ->assertSee('data-aerial-mode', false)->assertSee('Ajouter la longueur')->assertSee('Garder l\'image du tracé', false)
            ->assertSee('data-aerial-images', false);

        $this->post(route('measurements.store'), $this->form(['aerial_images' => [
            ['data' => $this->jpeg(), 'caption' => 'Toiture (vue aérienne) 117 m²'],
            ['data' => 'data:image/png;base64,iVBORw0KGgo=', 'caption' => 'refusée'],
            ['data' => 'pas une image', 'caption' => 'refusée'],
        ]]))->assertSessionHasNoErrors()->assertSessionHas('status', fn ($s) => str_contains($s, 'Image de la vue aérienne gardée'));

        $measurement = Measurement::query()->sole();
        $photo = Photo::query()->sole();
        $this->assertSame([$photo->id], $measurement->data['aerial_photos']);
        $this->assertSame('Vue aérienne (IGN) — Toiture (vue aérienne) 117 m²', $photo->caption);
        $this->assertSame([$this->client->id, 'autre'], [$photo->client_id, $photo->category]);
        $this->assertCount(1, $measurement->photos);
        $this->get(route('measurements.show', $measurement))->assertSee(route('photos.file', [$photo, 'mini']), false);

        // Modifier le métré garde l'image.
        $this->put(route('measurements.update', $measurement), $this->form())->assertSessionHasNoErrors();
        $this->assertSame([$photo->id], $measurement->fresh()->data['aerial_photos']);

        // Devis : l'image est imprimée dans l'annexe « Métré des surfaces ».
        $this->post(route('measurements.quote', $measurement))->assertRedirect();
        $quote = Quote::query()->sole();
        $view = (new \ReflectionMethod(PdfService::class, 'viewData'))->invoke(app(PdfService::class), $quote->fresh());
        $this->assertCount(1, $view['measurementAnnex']['aerial']);
        $this->assertStringContainsString('Vue aérienne (vue du dessus)', view('pdf.document', $view)->render());
        $this->assertStringStartsWith('%PDF-', app(PdfService::class)->render($quote->fresh()));

        // Photo supprimée ensuite : plus imprimée.
        $this->delete(route('photos.destroy', $photo));
        $view = (new \ReflectionMethod(PdfService::class, 'viewData'))->invoke(app(PdfService::class), $quote->fresh());
        $this->assertCount(0, $view['measurementAnnex']['aerial']);
    }

    public function test_aerial_image_needs_a_client(): void
    {
        $this->post(route('measurements.store'), $this->form(['client_id' => '', 'aerial_images' => [['data' => $this->jpeg(), 'caption' => 'Toiture']]]))
            ->assertSessionHas('status', fn ($s) => str_contains($s, 'non gardée'));
        $this->assertSame(0, Photo::query()->count());
    }

    public function test_two_variants_are_compared_and_quoted_together(): void
    {
        $this->post(route('measurements.store'), $this->form())->assertSessionHasNoErrors();
        $tiles = Measurement::query()->sole();
        $this->get(route('measurements.show', $tiles))->assertSee('Comparer');
        $this->get(route('measurements.compare', $tiles))->assertOk()->assertSee('Aucun autre métré')->assertSee('Dupliquer ce métré')->assertDontSee('Prix estimé HT');

        // Variante : copie modifiée (bac acier, traitement en plus sur les murs).
        $this->post(route('measurements.duplicate', $tiles))->assertRedirect();
        $steel = Measurement::query()->latest('id')->firstOrFail();
        $this->assertSame($tiles->id, $steel->data['copied_from']);
        $this->put(route('measurements.update', $steel), $this->form([
            'title' => 'Toiture Bernard (bac acier)',
            'surfaces' => [['type' => 'roof', 'shape' => 'rect', 'a' => '10', 'h' => '5', 'count' => '2'], ['type' => 'wall', 'shape' => 'rect', 'a' => '10', 'h' => '3']],
            'services' => [['catalog_item_id' => (string) $this->treatment->id, 'basis' => 'surface:all']],
            'materials' => ['bac_acier' => ['key' => 'bac_acier', 'on' => '1']],
        ]))->assertSessionHasNoErrors();
        $this->assertSame($tiles->id, $steel->fresh()->data['copied_from'], 'Le lien vers l\'original reste après modification.');
        $this->get(route('measurements.show', $steel))->assertSee('Comparer avec l\'original')
            ->assertSee(route('measurements.compare', [$steel, 'avec' => $tiles->id]), false);

        $this->get(route('measurements.compare', [$tiles, 'avec' => $steel->id]))->assertOk()
            ->assertSee('Prix estimé TTC')->assertSee('Toiture Bernard (tuiles)')->assertSee('Toiture Bernard (bac acier)')
            ->assertSee('Démoussant')->assertSee('Bac acier (plaques sur mesure)')
            ->assertSee(Money::format(80000), false)->assertSee(Money::format(104000), false)->assertSee('B coûte plus cher')->assertSee('+ '.Money::format(24000), false)
            ->assertSee('Faire les propositions au client');

        // Deux propositions pour le même travail, chacune complète, envoyées ensemble.
        $this->post(route('measurements.quote.variants', $tiles), ['other' => $steel->id])->assertRedirect();
        $quotes = Quote::query()->orderBy('id')->get();
        $this->assertCount(2, $quotes);
        [$a, $b] = $quotes;
        $this->assertNotNull($a->proposal_group);
        $this->assertSame($a->proposal_group, $b->proposal_group);
        $this->assertSame(['Toiture Bernard (tuiles)', 'Toiture Bernard (bac acier)'], [$a->proposal_label, $b->proposal_label]);
        $this->assertSame([$this->client->id, $this->client->id], [$a->client_id, $b->client_id]);
        $this->assertSame(['Travaux', 'Traitement de toiture', 'Fournitures', 'Démoussant'], $a->lines->pluck('title')->all());
        $this->assertSame(['Travaux', 'Traitement de toiture', 'Fournitures', 'Bac acier (plaques sur mesure)'], $b->lines->pluck('title')->all());
        $this->assertSame([80000, 104000], [$a->total_ht, $b->total_ht]);
        $this->assertSame([$tiles->id, $steel->id], [$a->measurement_id, $b->measurement_id]);
        $this->assertFalse($b->lines->contains('is_optional', true), 'Plus de variante en options : une vraie proposition.');
        $this->get(route('quotes.show', $a))->assertSee('Propositions pour ce travail')->assertSee('Toiture Bernard (bac acier)');
    }

    public function test_variants_must_be_of_the_same_client_and_visible(): void
    {
        $this->post(route('measurements.store'), $this->form())->assertSessionHasNoErrors();
        $mine = Measurement::query()->sole();
        $this->post(route('measurements.store'), $this->form(['title' => 'Autre client', 'client_id' => Client::factory()->create()->id]));
        $other = Measurement::query()->latest('id')->firstOrFail();

        $this->post(route('measurements.quote.variants', $mine), ['other' => $other->id])->assertSessionHasErrors('other');
        $this->post(route('measurements.quote.variants', $mine), ['other' => $mine->id])->assertSessionHasErrors('other');
        $this->assertSame(0, Quote::query()->count());

        // Le commercial ne voit pas les métrés du gérant, même par l'adresse de comparaison.
        $commercial = User::factory()->create(['role' => 'commercial']);
        $this->actingAs($commercial)->post(route('measurements.store'), $this->form(['title' => 'Le mien']));
        $his = Measurement::query()->latest('id')->firstOrFail();
        $this->get(route('measurements.compare', [$his, 'avec' => $mine->id]))->assertOk()->assertDontSee('Toiture Bernard (tuiles)')->assertDontSee('Prix estimé TTC');
        $this->post(route('measurements.quote.variants', $his), ['other' => $mine->id])->assertSessionHasErrors('other');
        $this->get(route('measurements.compare', [$mine, 'avec' => $his->id]))->assertForbidden();
    }
}
