<?php

namespace Tests\Feature;

use App\Models\CatalogCategory;
use App\Models\CatalogItem;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** « Garder dans ma bibliothèque » : une ligne libre d'un devis ou d'une facture ajoutée à la bibliothèque. */
class CatalogKeepTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private CatalogCategory $zinc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = Client::factory()->create();
        // Bibliothèque de l'essai seulement (celle installée avec l'application est retirée).
        CatalogItem::query()->delete();
        CatalogCategory::query()->delete();
        $this->zinc = CatalogCategory::query()->create(['name' => 'Zinguerie', 'position' => 1]);
        CatalogItem::query()->create(['category_id' => $this->zinc->id, 'name' => 'Remplacement de descente zinc', 'unit' => 'ml', 'unit_price' => 4000, 'is_active' => true, 'position' => 1]);
        CatalogItem::query()->create(['name' => 'Démoussage de la toiture', 'unit' => 'm²', 'unit_price' => 1200, 'is_active' => true, 'position' => 2]);
    }

    private function line(string $title, array $extra = []): array
    {
        return $extra + ['type' => 'item', 'title' => $title, 'quantity' => '1', 'unit' => 'forfait', 'unit_price' => '100', 'vat_rate' => 1000];
    }

    public function test_a_ticked_free_line_is_kept_in_the_library_when_the_quote_is_saved(): void
    {
        $this->actingAs($this->admin());
        $this->get(route('quotes.create', ['client' => $this->client->id]))->assertOk()->assertSee('Garder dans ma bibliothèque');

        $this->post(route('quotes.store'), [
            'client_id' => $this->client->id, 'title' => 'Zinguerie', 'validity_days' => 30, 'vat_regime' => 'assujetti',
            'lines' => [
                ['type' => 'section', 'title' => 'Zinguerie', 'keep_in_catalog' => '1'],
                $this->line('Pose de chéneau zinc', ['description' => "Dépose de l'ancien chéneau\nPose du chéneau neuf", 'quantity' => '12', 'unit' => 'ml', 'unit_price' => '45,50', 'keep_in_catalog' => '1', 'discount_percent' => '10', 'is_optional' => '1']),
                // Déjà dans la bibliothèque sous un nom proche : reliée, pas ajoutée deux fois.
                $this->line('Démoussage toiture', ['quantity' => '80', 'unit' => 'm²', 'unit_price' => '11', 'keep_in_catalog' => '1']),
                // Deux fois la même dans le devis : une seule prestation.
                $this->line('Pose de chéneaux zinc', ['quantity' => '3', 'unit' => 'ml', 'unit_price' => '45,50', 'keep_in_catalog' => '1']),
                // Pas cochée : rien.
                $this->line('Nettoyage des gouttières'),
            ],
        ])->assertSessionHasNoErrors()->assertSessionHas('status', 'Brouillon enregistré. « Pose de chéneau zinc » gardée dans la bibliothèque. « Démoussage toiture » était déjà dans la bibliothèque (« Démoussage de la toiture ») : pas ajoutée deux fois.');

        // Désignation, description, unité, prix HT et TVA de la ligne ; catégorie devinée. Pas la quantité ni la remise.
        $kept = CatalogItem::query()->where('name', 'Pose de chéneau zinc')->firstOrFail();
        $this->assertSame([$this->zinc->id, "Dépose de l'ancien chéneau\nPose du chéneau neuf", 'ml', 4550, 1000, true], [$kept->category_id, $kept->description, $kept->unit, $kept->unit_price, $kept->vat_rate, $kept->is_active]);
        $this->assertSame(3, CatalogItem::query()->count());
        $this->assertFalse(CatalogItem::query()->where('name', 'Nettoyage des gouttières')->exists());

        // Les lignes sont reliées à la bibliothèque ; leur texte et leurs montants ne changent pas.
        $quote = Quote::query()->latest('id')->firstOrFail();
        $lines = $quote->lines()->orderBy('position')->get();
        $existing = CatalogItem::query()->where('name', 'Démoussage de la toiture')->value('id');
        $this->assertSame([null, $kept->id, $existing, $kept->id, null], $lines->pluck('catalog_item_id')->all());
        $this->assertSame(['Zinguerie', 'Pose de chéneau zinc', 'Démoussage toiture', 'Pose de chéneaux zinc', 'Nettoyage des gouttières'], $lines->pluck('title')->all());
        $this->assertSame([12000, 4550, 1100], [$lines[1]->quantity, $lines[1]->unit_price, $lines[2]->unit_price]);
        $this->assertTrue($lines[1]->is_optional);

        // Rouverte : la case n'apparaît plus sur les lignes reliées à la bibliothèque (visible : la ligne non cochée
        // et le modèle des nouvelles lignes).
        $page = $this->get(route('quotes.edit', $quote))->assertOk()->getContent();
        $this->assertSame(2, preg_match_all('/<label class="check small" data-line-keep\s*>/', $page));
        $this->assertSame(3, preg_match_all('/<label class="check small" data-line-keep\s+hidden\s*>/', $page));

        // Enregistrée de nouveau : rien de plus dans la bibliothèque.
        $this->put(route('quotes.update', $quote), [
            'client_id' => $this->client->id, 'title' => 'Zinguerie', 'validity_days' => 30,
            'lines' => [$this->line('Pose de chéneau zinc', ['catalog_item_id' => (string) $kept->id, 'keep_in_catalog' => '1'])],
        ])->assertSessionHasNoErrors()->assertSessionHas('status', 'Brouillon enregistré.');
        $this->assertSame(3, CatalogItem::query()->count());
    }

    public function test_a_line_kept_from_an_invoice_without_vat_takes_the_default_rate(): void
    {
        $this->actingAs($this->admin());
        $this->post(route('invoices.store'), [
            'client_id' => $this->client->id, 'title' => 'Réparation', 'due_days' => 30, 'vat_regime' => 'franchise',
            'lines' => [$this->line('Recherche de fuite', ['quantity' => '2', 'unit' => 'h', 'unit_price' => '55', 'keep_in_catalog' => '1'])],
        ])->assertSessionHasNoErrors()->assertSessionHas('status', 'Brouillon enregistré. « Recherche de fuite » gardée dans la bibliothèque.');

        $kept = CatalogItem::query()->where('name', 'Recherche de fuite')->firstOrFail();
        $this->assertSame(['h', 5500, null, null], [$kept->unit, $kept->unit_price, $kept->vat_rate, $kept->category_id]);
        $this->assertSame($kept->id, Invoice::query()->latest('id')->firstOrFail()->lines()->value('catalog_item_id'));
    }

    public function test_the_tick_stays_when_the_form_comes_back_with_an_error(): void
    {
        $this->actingAs($this->admin());
        $this->from(route('quotes.create'))->post(route('quotes.store'), [
            'client_id' => '', 'title' => 'Zinguerie', 'validity_days' => 30,
            'lines' => [$this->line('Pose de chatières', ['keep_in_catalog' => '1'])],
        ])->assertSessionHasErrors('client_id');
        $this->assertSame(2, CatalogItem::query()->count());

        $page = $this->get(route('quotes.create'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/name="lines\[0\]\[keep_in_catalog\]" value="1"\s+checked/', $page);
    }

    public function test_the_salesman_cannot_add_to_the_library_from_a_quote(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'commercial']));
        $this->get(route('quotes.create', ['client' => $this->client->id]))->assertOk()->assertDontSee('Garder dans ma bibliothèque');

        $this->post(route('quotes.store'), [
            'client_id' => $this->client->id, 'title' => 'Zinguerie', 'validity_days' => 30,
            'lines' => [$this->line('Pose de chatières', ['keep_in_catalog' => '1'])],
        ])->assertSessionHasNoErrors()->assertSessionHas('status', 'Brouillon enregistré.');
        $this->assertSame(2, CatalogItem::query()->count());
        $this->assertNull(Quote::query()->latest('id')->firstOrFail()->lines()->value('catalog_item_id'));
    }
}
