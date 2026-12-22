<?php

namespace Tests\Feature;

use App\Models\CatalogCategory;
use App\Models\CatalogItem;
use App\Models\Client;
use App\Models\DocumentLine;
use App\Models\Quote;
use App\Models\User;
use App\Models\WixArchive;
use App\Services\CatalogHarvest;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mpdf\Mpdf;
use Tests\TestCase;

/** « Ajouter depuis mes devis » : prestations des devis (application et PDF Wix) absentes de la bibliothèque. */
class CatalogHarvestTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    /** Devis de l'application avec ses lignes [titre, prix en centimes, unité, description, type]. */
    private function quote(string $date, array $lines, bool $trashed = false): Quote
    {
        $quote = new Quote(['client_id' => Client::factory()->create()->id, 'title' => 'Devis '.$date]);
        $quote->forceFill(['number' => 'DEV-'.(++$this->n), 'issue_date' => $date, 'status' => 'sent'])->save();
        foreach ($lines as $i => [$title, $price, $unit, $description, $type]) {
            $quote->lines()->create(['position' => $i, 'type' => $type ?? 'item', 'title' => $title, 'description' => $description, 'quantity' => 1000, 'unit' => $unit, 'unit_price' => $price, 'vat_rate' => 1000]);
        }
        if ($trashed) {
            $quote->delete();
        }

        return $quote;
    }

    /** Ancien devis Wix archivé : un PDF au format Wix (données fictives). */
    private function wix(string $number, array $body): WixArchive
    {
        $mpdf = new Mpdf(['tempDir' => storage_path('framework/cache/mpdf')]);
        $mpdf->WriteHTML(implode('<br>', array_merge([
            "Matt's Couverture", '1 rue de l\'Essai', '91000, Ville', '12345678900011',
            'Devis toiture', 'Client Fictif', 'client@example.org', '1 rue du Test', 'Massy, 91300',
            'Expiré', "Devis N° $number", 'Émis le : 12 mars 2026', 'Expire le : 11 avr. 2026',
        ], $body, ['Prix total : 1 000,00 €'])));
        $path = "archives-wix/devis-$number.pdf";
        Storage::disk('local')->put($path, $mpdf->Output('', 'S'));

        return WixArchive::query()->create(['kind' => 'devis', 'number' => $number, 'issue_date' => '2026-03-12', 'total' => 100000, 'path' => $path]);
    }

    public function test_services_of_the_quotes_are_proposed_then_added_when_ticked(): void
    {
        $this->actingAs($this->admin());
        // Bibliothèque de départ (installée avec l'application) retirée : seulement celle de l'essai.
        CatalogItem::query()->delete();
        CatalogCategory::query()->delete();
        $category = CatalogCategory::query()->create(['name' => 'Réparations de couverture', 'position' => 1]);
        CatalogItem::query()->create(['category_id' => $category->id, 'name' => 'Traitement de la toiture', 'unit' => 'm²', 'unit_price' => 800, 'is_active' => true, 'position' => 1]);
        CatalogItem::query()->create(['category_id' => $category->id, 'name' => 'Remplacement de faîtières', 'unit' => 'ml', 'unit_price' => 5000, 'is_active' => true, 'position' => 2]);

        $this->quote('2026-10-01', [
            ['Remplacement de tuiles', 4500, 'u', "Dépose des tuiles cassées\nPose de tuiles neuves", null],
            ['Traitement de la toiture', 900, 'm²', null, null],
            ['Pose de faîtage', 3500, 'ml', 'Ancienne description', null],
            ['Toiture', 0, null, null, 'section'],
        ]);
        $this->quote('2026-11-01', [['Remplacement  de TUILES', 4500, 'u', null, null], ['Pose de faîtage', 4000, 'ml', 'Faîtage scellé au mortier', null]]);
        $this->quote('2026-12-01', [['Remplacement de tuiles', 5000, 'u', null, null]]);
        $this->quote('2026-12-05', [['Prestation d\'un devis supprimé', 1000, 'u', null, null]], trashed: true);
        $this->wix('0002301', [
            'Nettoyage des chéneaux 12 15,00 € 180,00 €', 'Mise en place d\'une échelle', 'Nettoyage manuel des chéneaux',
            'Remplacement de tuiles 3 45,00 € 135,00 €',
            'Démoussage manuel', 'Grattage des mousses', '1 1 250,00 € 1 250,00 €',
        ]);
        $linesBefore = DocumentLine::query()->count();

        $page = $this->get(route('catalog.harvest'))->assertOk();
        $page->assertSee('Lus :', false)->assertSee('3</strong> devis de l\'application', false)->assertSee('1</strong> ancien devis Wix sur 1', false);
        // Déjà dans la bibliothèque, section, devis supprimé : pas proposés.
        $page->assertDontSee('Traitement de la toiture')->assertDontSee('devis supprimé');
        $found = app(CatalogHarvest::class)->suggestions()['suggestions'];
        $byName = collect($found)->keyBy('name');
        $this->assertSame(['Remplacement de tuiles', 'Pose de faîtage', 'Démoussage manuel', 'Nettoyage des chéneaux'], array_column($found, 'name'));

        // Le prix le plus fréquent (45 € dans 3 devis sur 4, dont le devis Wix) ; à égalité, le plus récent.
        $tiles = $byName['Remplacement de tuiles'];
        $this->assertSame([4500, 4, 3, 1, 'u'], [$tiles['unit_price'], $tiles['count'], $tiles['from_app'], $tiles['from_wix'], $tiles['unit']]);
        $this->assertSame("Dépose des tuiles cassées\nPose de tuiles neuves", $tiles['description']);
        $this->assertSame($category->id, $tiles['category_id']);
        $ridge = $byName['Pose de faîtage'];
        $this->assertSame([4000, 'ml', 'Faîtage scellé au mortier'], [$ridge['unit_price'], $ridge['unit'], $ridge['description']]);
        // Lus dans le PDF Wix : description sous la ligne, ou nom et description au-dessus des montants ; unité devinée.
        $this->assertSame([1500, 'u', "Mise en place d'une échelle\nNettoyage manuel des chéneaux"], [$byName['Nettoyage des chéneaux']['unit_price'], $byName['Nettoyage des chéneaux']['unit'], $byName['Nettoyage des chéneaux']['description']]);
        $this->assertSame([125000, 'forfait', 'Grattage des mousses'], [$byName['Démoussage manuel']['unit_price'], $byName['Démoussage manuel']['unit'], $byName['Démoussage manuel']['description']]);
        $page->assertSee('Remplacement de tuiles')->assertSee(Money::format(4500))->assertSee('de '.Money::format(4500).' à '.Money::format(5000));

        // Rien de coché : rien d'ajouté.
        $this->post(route('catalog.harvest.store'), [])->assertSessionHasErrors('take');

        $this->post(route('catalog.harvest.store'), [
            'take' => [$tiles['key'], $byName['Nettoyage des chéneaux']['key']],
            'category' => [$tiles['key'] => (string) $category->id, $byName['Nettoyage des chéneaux']['key'] => ''],
        ])->assertRedirect(route('catalog.index'))->assertSessionHas('status', '2 prestations ajoutées à la bibliothèque.');

        $added = CatalogItem::query()->where('name', 'Remplacement de tuiles')->firstOrFail();
        $this->assertSame([$category->id, 'u', 4500, true], [$added->category_id, $added->unit, $added->unit_price, $added->is_active]);
        $this->assertNull(CatalogItem::query()->where('name', 'Nettoyage des chéneaux')->firstOrFail()->category_id);
        $this->assertSame(4, CatalogItem::query()->count());
        // Les devis ne changent pas.
        $this->assertSame($linesBefore, DocumentLine::query()->count());

        // Plus proposées ensuite ; les renvoyer n'en crée pas d'autres.
        $this->get(route('catalog.harvest'))->assertOk()->assertDontSee('Nettoyage des chéneaux');
        $this->post(route('catalog.harvest.store'), ['take' => [$tiles['key']]])->assertSessionHas('status', 'Aucune prestation ajoutée (déjà dans la bibliothèque).');
        $this->assertSame(4, CatalogItem::query()->count());
        $this->get(route('catalog.index'))->assertSee('Ajouter depuis mes devis');
    }

    public function test_wix_lines_are_read_with_thousands_vat_and_numbers_in_the_name(): void
    {
        $harvest = app(CatalogHarvest::class);
        $text = implode("\n", [
            "Matt's Couverture", 'Devis N° 0002400', 'Émis le : 1 avr. 2026', 'Expire le : 1 mai 2026',
            'Produit ou service', 'Quantité', 'Prix', 'Total',
            'Réfection de toiture 1 2 450,00 € 2 450,00 €', 'Dépose de l\'existant',
            'Remplacement Velux 78 x 98 2 450,00 € 10 % 900,00 €',
            "Matt's Couverture", 'Devis N° 0002400', 'Page 2',
            'Zinguerie 7,5 30,00 € 225,00 €', 'Gouttière demi-ronde',
            'Sous-total : 3 575,00 €', 'Prix total : 3 575,00 €', 'Bon pour accord',
        ]);
        $items = $harvest->wixItems($text);
        $this->assertSame([
            ['Réfection de toiture', 245000, 1000, "Dépose de l'existant"],
            ['Remplacement Velux 78 x 98', 45000, 2000, ''],
            ['Zinguerie', 3000, 7500, 'Gouttière demi-ronde'],
        ], array_map(fn ($i) => [$i['title'], $i['unit_price'], $i['quantity'], $i['description']], $items));
        // Un PDF qui n'a pas de lignes de ce format : rien.
        $this->assertSame([], $harvest->wixItems("Devis N° 1\nUn simple courrier\nTotal : 10 €"));
    }

    public function test_only_the_manager_adds_services_from_the_quotes(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'commercial']));
        $this->get(route('catalog.harvest'))->assertForbidden();
        $this->post(route('catalog.harvest.store'), ['take' => ['x']])->assertForbidden();
        $this->get(route('catalog.index'))->assertOk()->assertDontSee('Ajouter depuis mes devis');
    }
}
