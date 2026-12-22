<?php

namespace Tests\Feature;

use App\Models\CatalogCategory;
use App\Models\CatalogItem;
use App\Models\Client;
use App\Models\DocumentLine;
use App\Models\Invoice;
use App\Models\MaintenanceReminder;
use App\Models\Measurement;
use App\Models\Quote;
use App\Models\User;
use App\Models\WixArchive;
use App\Services\CatalogDuplicates;
use App\Services\CatalogHarvest;
use App\Services\Settings;
use App\Support\MaterialLibrary;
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
            'items' => [$tiles['key'] => ['category_id' => (string) $category->id], $byName['Nettoyage des chéneaux']['key'] => ['category_id' => '']],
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

    /** Bibliothèque de l'essai seulement (celle installée avec l'application est retirée). */
    private function library(array $names): array
    {
        CatalogItem::query()->delete();
        CatalogCategory::query()->delete();

        return array_map(fn ($name) => CatalogItem::query()->create(['name' => $name, 'unit' => 'ml', 'unit_price' => 3000, 'is_active' => true, 'position' => 1]), $names);
    }

    public function test_a_service_written_several_ways_is_proposed_once(): void
    {
        $this->actingAs($this->admin());
        $this->library(['Démoussage de la toiture', 'Nettoyage des chéneaux']);
        $this->quote('2026-09-01', [['Pose de gouttières', 3000, 'ml', null, null]]);
        $this->quote('2026-10-01', [['Pose de gouttières', 3000, 'ml', null, null], ['Pose de faîtage', 3500, 'ml', null, null], ['Velux 78 x 98', 45000, 'u', null, null]]);
        $this->quote('2026-11-01', [['Pose des gouttieres', 3000, 'ml', null, null], ['Dépose de faîtage', 2000, 'ml', null, null], ['Velux 78 x 118', 52000, 'u', null, null]]);
        $this->quote('2026-12-01', [['POSE DE GOUTTIÈRES', 3200, 'ml', null, null], ['Démoussage toiture', 1200, 'm²', null, null], ['Nettoyage des chenaux', 1500, 'ml', null, null]]);

        $result = app(CatalogHarvest::class)->suggestions();
        // Articles, pluriels, accents, majuscules, petite faute : une seule ligne. « Pose » et « Dépose », deux tailles
        // de Velux : deux prestations.
        $this->assertSame(['Pose de gouttières', 'Dépose de faîtage', 'Pose de faîtage', 'Velux 78 x 118', 'Velux 78 x 98'], array_column($result['suggestions'], 'name'));
        $gutter = $result['suggestions'][0];
        // (Seules les majuscules ou les accents changent : pas une autre façon de l'écrire.)
        $this->assertSame([4, 3000, ['Pose des gouttieres']], [$gutter['count'], $gutter['unit_price'], $gutter['variants']]);
        // Déjà dans la bibliothèque sous un nom proche : pas proposées, montrées à part.
        $this->assertSame([
            ['name' => 'Démoussage toiture', 'library' => 'Démoussage de la toiture', 'count' => 1],
            ['name' => 'Nettoyage des chenaux', 'library' => 'Nettoyage des chéneaux', 'count' => 1],
        ], $result['near']);

        $this->get(route('catalog.harvest'))->assertOk()
            ->assertSee('Aussi écrit : « Pose des gouttieres »', false)
            ->assertSee('Déjà dans la bibliothèque sous un autre nom')
            ->assertSee('→ déjà : « Nettoyage des chéneaux »', false);
    }

    public function test_ticked_services_can_be_changed_before_they_are_saved(): void
    {
        $this->actingAs($this->admin());
        $this->library(['Nettoyage des chéneaux']);
        $zinc = CatalogCategory::query()->create(['name' => 'Zinguerie', 'position' => 1]);
        $this->quote('2026-10-01', [['Pose de gouttières', 3000, 'ml', 'Gouttière demi-ronde', null], ['Pose de faîtage', 3500, 'ml', null, null], ['Velux 78 x 98', 45000, 'u', null, null]]);
        $found = collect(app(CatalogHarvest::class)->suggestions()['suggestions'])->keyBy('name');
        [$gutter, $ridge, $velux] = [$found['Pose de gouttières']['key'], $found['Pose de faîtage']['key'], $found['Velux 78 x 98']['key']];

        // Les champs ne sont envoyés que pour les lignes cochées (et seulement s'ils sont changés).
        $this->get(route('catalog.harvest'))->assertOk()
            ->assertSee('name="items['.$gutter.'][name]"', false)->assertSee('data-reveal="harvest-edit-', false)
            ->assertSee('Taux par défaut')->assertSee('Retirer de la liste');

        // Nom vidé : refusé.
        $this->post(route('catalog.harvest.store'), ['take' => [$gutter], 'items' => [$gutter => ['name' => '']]])
            ->assertSessionHasErrors('items.'.$gutter.'.name');

        $this->post(route('catalog.harvest.store'), [
            'take' => [$gutter, $ridge, $velux],
            'items' => [
                $gutter => ['name' => 'Pose de gouttières en zinc', 'description' => "Dépose de l'ancienne gouttière\nPose de la nouvelle", 'category_id' => (string) $zinc->id, 'vat_rate' => '550'],
                // Renommée comme une prestation déjà enregistrée (à une lettre près) : pas ajoutée deux fois.
                $velux => ['name' => 'Nettoyage des chéneau'],
            ],
        ])->assertRedirect(route('catalog.index'))
            ->assertSessionHas('status', '2 prestations ajoutées à la bibliothèque. 1 autre était déjà dans la bibliothèque (même nom ou nom proche).');

        // Nom, description, catégorie et TVA changés ; prix et unité ceux proposés.
        $added = CatalogItem::query()->where('name', 'Pose de gouttières en zinc')->firstOrFail();
        $this->assertSame([$zinc->id, "Dépose de l'ancienne gouttière\nPose de la nouvelle", 550, 'ml', 3000], [$added->category_id, $added->description, $added->vat_rate, $added->unit, $added->unit_price]);
        // Rien de changé : la proposition telle quelle.
        $kept = CatalogItem::query()->where('name', 'Pose de faîtage')->firstOrFail();
        $this->assertSame([null, null, 1000, 'ml', 3500], [$kept->category_id, $kept->description, $kept->vat_rate, $kept->unit, $kept->unit_price]);
        $this->assertSame(3, CatalogItem::query()->count());
        $this->assertFalse(CatalogItem::query()->where('name', 'like', 'Velux%')->exists());

        // Ajoutée sous un autre nom, ou reconnue comme une prestation déjà enregistrée : plus proposée.
        $result = app(CatalogHarvest::class)->suggestions();
        $this->assertSame([], $result['suggestions']);
        $this->assertSame([['Pose de gouttières', 'Pose de gouttières en zinc'], ['Velux 78 x 98', 'Nettoyage des chéneaux']], array_map(fn ($n) => [$n['name'], $n['library']], $result['near']));
        // Supprimée ensuite de la bibliothèque : de nouveau proposée.
        $added->delete();
        $this->assertSame(['Pose de gouttières'], array_column(app(CatalogHarvest::class)->suggestions()['suggestions'], 'name'));
    }

    public function test_a_service_removed_from_the_list_is_not_proposed_again_until_put_back(): void
    {
        $this->actingAs($this->admin());
        $this->library([]);
        $this->quote('2026-08-01', [['Dépose du faitage', 2100, 'ml', null, null]]);
        $this->quote('2026-11-01', [['Dépose de faîtage', 2000, 'ml', null, null], ['Pose de faîtage', 3500, 'ml', null, null]]);
        $found = collect(app(CatalogHarvest::class)->suggestions()['suggestions'])->keyBy('name');
        $removed = $found['Dépose de faîtage']['key'];
        $other = $found['Pose de faîtage']['key'];

        // Les cases cochées et les changements des autres lignes restent.
        $this->post(route('catalog.harvest.dismiss'), ['dismiss' => $removed, 'take' => [$other], 'items' => [$other => ['name' => 'Pose du faîtage scellé']]])
            ->assertRedirect(route('catalog.harvest'))
            ->assertSessionHas('status', '« Dépose de faîtage » est retirée de la liste : elle ne sera plus proposée.')
            ->assertSessionHasInput('take', [$other])->assertSessionHasInput('items.'.$other.'.name', 'Pose du faîtage scellé');

        // Plus proposée, même écrite autrement dans un nouveau devis.
        $this->quote('2026-07-01', [['Dépose des faîtages', 2000, 'ml', null, null]]);
        $result = app(CatalogHarvest::class)->suggestions();
        $this->assertSame(['Pose de faîtage'], array_column($result['suggestions'], 'name'));
        $this->assertSame([['Dépose de faîtage', 3]], array_map(fn ($s) => [$s['name'], $s['count']], $result['dismissed']));
        $this->get(route('catalog.harvest'))->assertOk()->assertSee('Voir les prestations retirées')->assertSee('Remettre dans la liste')
            ->assertSee('value="Pose du faîtage scellé"', false);
        $this->assertSame(0, CatalogItem::query()->count());

        $this->post(route('catalog.harvest.restore'), ['restore' => $removed])
            ->assertRedirect(route('catalog.harvest'))->assertSessionHas('status', '« Dépose de faîtage » est de nouveau proposée.');
        $result = app(CatalogHarvest::class)->suggestions();
        $this->assertSame(['Dépose de faîtage', 'Pose de faîtage'], array_column($result['suggestions'], 'name'));
        $this->assertSame([], $result['dismissed']);
    }

    public function test_library_duplicates_are_replaced_by_the_one_kept(): void
    {
        $this->actingAs($admin = $this->admin());
        [$a, $b, $c, $d, $e, $f] = $this->library(['Pose de gouttières', 'Pose des gouttieres', 'POSE GOUTTIERE', 'Dépose de gouttières', 'Démoussage de toiture', 'Démoussage toiture']);
        // « Pose des gouttieres » est la plus utilisée : gardée d'avance.
        $q1 = $this->quote('2026-10-01', [['Pose des gouttieres', 3000, 'ml', null, null]]);
        $q2 = $this->quote('2026-11-01', [['Pose des gouttieres', 3000, 'ml', null, null], ['Pose de gouttières', 3000, 'ml', 'Texte du devis', null]]);
        $q1->lines()->update(['catalog_item_id' => $b->id]);
        $q2->lines()->where('title', 'Pose des gouttieres')->update(['catalog_item_id' => $b->id]);
        $q2->lines()->where('title', 'Pose de gouttières')->update(['catalog_item_id' => $a->id]);
        // Rappels d'entretien : un pour C (repris par B) ; pour A, la facture a déjà celui de B (A garde le sien, sans lien).
        $client = Client::factory()->create();
        $invoice = Invoice::query()->forceCreate(['client_id' => $client->id, 'kind' => 'standard', 'status' => 'draft']);
        $reminder = fn ($item, $invoiceId) => MaintenanceReminder::query()->create(['client_id' => $client->id, 'invoice_id' => $invoiceId, 'catalog_item_id' => $item->id, 'label' => $item->name, 'done_on' => '2026-01-01', 'due_on' => '2029-01-01']);
        $fromC = $reminder($c, null);
        $fromB = $reminder($b, $invoice->id);
        $fromA = $reminder($a, $invoice->id);
        // Matériaux du métré et métré enregistré reliés à A et C.
        app(Settings::class)->set([
            'metre.materials' => ['gouttiere_zinc' => ['name' => 'Gouttière zinc', 'catalog_item_id' => $c->id]],
            MaterialLibrary::CUSTOM_SETTING => ['perso_1' => ['name' => 'Crochet', 'catalog_item_id' => $a->id]],
        ]);
        $measurement = Measurement::query()->create(['client_id' => $client->id, 'title' => 'Métré', 'data' => ['services' => [['catalog_item_id' => (string) $a->id, 'basis' => 'length:all', 'qty' => '', 'hours' => '', 'option' => '']]]]);
        $measurement->forceFill(['updated_at' => '2026-05-05 10:00:00'])->saveQuietly();
        $linesBefore = DocumentLine::query()->orderBy('id')->get(['title', 'description', 'unit_price'])->toArray();

        $groups = app(CatalogDuplicates::class)->groups();
        $this->assertSame([[$b->id, $a->id, $c->id], [$e->id, $f->id]], array_map(fn ($g) => $g['items']->pluck('id')->all(), $groups));
        $this->get(route('catalog.index'))->assertSee('Doublons (2)');
        $page = $this->get(route('catalog.duplicates'))->assertOk()->assertSee('« Pose des gouttieres »', false)
            ->assertSee('utilisée dans 2 lignes de devis ou factures')->assertSee('jamais utilisée dans un devis')
            ->assertSee('Ce ne sont pas des doublons')->assertDontSee('Dépose de gouttières');
        $page->assertSee('name="keep['.$groups[0]['key'].']" value="'.$b->id.'" checked', false);

        $this->post(route('catalog.duplicates.merge'), ['keep' => [$groups[0]['key'] => (string) $b->id, $groups[1]['key'] => 'distinct']])
            ->assertRedirect(route('catalog.index'))
            ->assertSessionHas('status', '2 doublons supprimés : vos devis et factures ne changent pas. 1 groupe gardé tel quel (pas des doublons).');

        $this->assertSame([$b->id, $d->id, $e->id, $f->id], CatalogItem::query()->orderBy('id')->pluck('id')->all());
        // Tout ce qui utilisait A et C passe à B ; le texte des devis ne change pas.
        $this->assertSame([$b->id, $b->id, $b->id], DocumentLine::query()->orderBy('id')->pluck('catalog_item_id')->all());
        $this->assertSame($linesBefore, DocumentLine::query()->orderBy('id')->get(['title', 'description', 'unit_price'])->toArray());
        $this->assertSame([$b->id, $b->id, null], [$fromC->fresh()->catalog_item_id, $fromB->fresh()->catalog_item_id, $fromA->fresh()->catalog_item_id]);
        $settings = app(Settings::class);
        $this->assertSame($b->id, $settings->get('metre.materials')['gouttiere_zinc']['catalog_item_id']);
        $this->assertSame($b->id, $settings->get(MaterialLibrary::CUSTOM_SETTING)['perso_1']['catalog_item_id']);
        $measurement = $measurement->fresh();
        $this->assertSame((string) $b->id, $measurement->data['services'][0]['catalog_item_id']);
        $this->assertSame('2026-05-05 10:00:00', $measurement->updated_at->format('Y-m-d H:i:s'));

        // « Pas des doublons » : plus proposé, sauf si une prestation proche s'y ajoute.
        $this->get(route('catalog.index'))->assertDontSee('Doublons (');
        $this->get(route('catalog.duplicates'))->assertOk()->assertSee('Aucun doublon');
        CatalogItem::query()->create(['name' => 'Démoussage de la toiture', 'unit' => 'm²', 'unit_price' => 1200, 'is_active' => true, 'position' => 9]);
        $this->assertSame(1, app(CatalogDuplicates::class)->count());
    }

    public function test_only_the_manager_adds_services_from_the_quotes(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'commercial']));
        $this->get(route('catalog.harvest'))->assertForbidden();
        $this->post(route('catalog.harvest.store'), ['take' => ['x']])->assertForbidden();
        $this->post(route('catalog.harvest.dismiss'), ['dismiss' => 'x'])->assertForbidden();
        $this->post(route('catalog.harvest.restore'), ['restore' => 'x'])->assertForbidden();
        $this->get(route('catalog.duplicates'))->assertForbidden();
        $this->post(route('catalog.duplicates.merge'), ['keep' => ['1-2' => '1']])->assertForbidden();
        $this->get(route('catalog.index'))->assertOk()->assertDontSee('Ajouter depuis mes devis')->assertDontSee('Doublons (');
    }
}
