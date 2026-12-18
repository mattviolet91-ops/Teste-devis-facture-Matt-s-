<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Tri des listes de devis et de factures : pastilles, ordre inversé d'une seconde touche, tri gardé. */
class DocumentSortTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-18 10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Devis « Toiture <nom> » du client <nom>, avec les valeurs voulues (montant, dates, statut). */
    private function quote(string $name, array $values): Quote
    {
        $client = Client::factory()->create(['last_name' => $name, 'first_name' => 'Jean']);
        $this->post(route('quotes.store'), ['client_id' => $client->id, 'title' => 'Toiture '.$name, 'validity_days' => 30,
            'lines' => [['type' => 'item', 'title' => 'Couverture', 'quantity' => '1', 'unit_price' => '100']]])->assertSessionHasNoErrors();
        $quote = Quote::query()->latest('id')->firstOrFail();
        $quote->forceFill($values)->save();

        return $quote;
    }

    /** Facture « Facture <nom> » du client <nom>, avec les valeurs voulues. */
    private function invoice(string $name, array $values): Invoice
    {
        $client = Client::factory()->create(['last_name' => $name, 'first_name' => 'Jean']);
        $this->post(route('invoices.store'), ['client_id' => $client->id, 'title' => 'Facture '.$name, 'due_days' => 30,
            'lines' => [['type' => 'item', 'title' => 'Couverture', 'quantity' => '1', 'unit_price' => '100']]])->assertSessionHasNoErrors();
        $invoice = Invoice::query()->latest('id')->firstOrFail();
        $invoice->forceFill($values)->save();

        return $invoice;
    }

    public function test_quotes_are_sorted_both_ways_and_the_choice_is_kept(): void
    {
        $this->actingAs($this->admin());
        $this->quote('Durand', ['status' => 'sent', 'number' => 'DEV-2026-0001', 'total_ttc' => 300000, 'issue_date' => '2026-12-01', 'valid_until' => '2027-01-07', 'updated_at' => '2026-12-17 09:00']);
        $this->quote('Bernard', ['status' => 'sent', 'number' => 'DEV-2026-0002', 'total_ttc' => 100000, 'issue_date' => '2026-12-10', 'valid_until' => '2026-12-23', 'updated_at' => '2026-12-15 09:00']);
        $this->quote('Martin', ['total_ttc' => 200000, 'updated_at' => '2026-12-18 09:00']);   // brouillon, sans date ni fin de validité

        // Par défaut, comme avant : derniers modifiés d'abord.
        $this->get(route('quotes.index'))->assertOk()->assertSeeInOrder(['Toiture Martin', 'Toiture Durand', 'Toiture Bernard'])
            ->assertSee('Trié : derniers modifiés d&#039;abord', false);

        // Montant : du plus élevé au plus faible, puis l'inverse d'une seconde touche.
        $page = $this->get(route('quotes.index', ['tri' => 'montant']))->assertOk()->assertSeeInOrder(['Toiture Durand', 'Toiture Martin', 'Toiture Bernard'])
            ->assertSee('Montant ↓')->assertSee('du plus élevé au plus faible');
        $page->assertSee(route('quotes.index', ['status' => 'all', 'tri' => 'montant', 'sens' => 'asc']));
        $this->get(route('quotes.index', ['tri' => 'montant', 'sens' => 'asc']))->assertSeeInOrder(['Toiture Bernard', 'Toiture Martin', 'Toiture Durand'])->assertSee('Montant ↑');

        // Le tri est gardé en revenant sur la liste, et suit les statuts et la recherche.
        $this->get(route('quotes.index'))->assertSeeInOrder(['Toiture Bernard', 'Toiture Martin', 'Toiture Durand'])
            ->assertSee('<input type="hidden" name="tri" value="montant">', false)->assertSee('<input type="hidden" name="sens" value="asc">', false)
            ->assertSee(route('quotes.index', ['status' => 'sent', 'tri' => 'montant', 'sens' => 'asc']));
        $this->get(route('quotes.index', ['status' => 'sent']))->assertSeeInOrder(['Toiture Bernard', 'Toiture Durand'])->assertDontSee('Toiture Martin');

        // Client de A à Z (puis de Z à A) ; date du devis (brouillon : sa date de modification).
        $this->get(route('quotes.index', ['tri' => 'client']))->assertSeeInOrder(['Toiture Bernard', 'Toiture Durand', 'Toiture Martin'])->assertSee('Client A → Z');
        $this->get(route('quotes.index', ['tri' => 'client', 'sens' => 'desc']))->assertSeeInOrder(['Toiture Martin', 'Toiture Durand', 'Toiture Bernard'])->assertSee('Client Z → A');
        $this->get(route('quotes.index', ['tri' => 'date']))->assertSeeInOrder(['Toiture Martin', 'Toiture Bernard', 'Toiture Durand']);

        // Fin de validité : la plus proche d'abord, sans date en dernier ; la date est affichée sur la ligne.
        $this->get(route('quotes.index', ['tri' => 'validite']))->assertSeeInOrder(['Toiture Bernard', 'Toiture Durand', 'Toiture Martin'])
            ->assertSee("Valable jusqu'au 23/12/2026", false)->assertSee("Valable jusqu'au 07/01/2027", false);

        // Tri inconnu (vieux lien) : la liste s'affiche avec le tri gardé.
        $this->get(route('quotes.index', ['tri' => 'inconnu']))->assertOk()->assertSeeInOrder(['Toiture Bernard', 'Toiture Durand', 'Toiture Martin']);
    }

    public function test_invoices_are_sorted_by_due_date_balance_and_amount(): void
    {
        $this->actingAs($this->admin());
        $this->invoice('Alpha', ['status' => 'sent', 'number' => 'FAC-2026-0001', 'total_ttc' => 100000, 'amount_paid' => 0, 'issue_date' => '2026-12-01', 'due_date' => '2026-12-28']);
        $this->invoice('Brun', ['status' => 'partial', 'number' => 'FAC-2026-0002', 'total_ttc' => 300000, 'amount_paid' => 250000, 'issue_date' => '2026-12-02', 'due_date' => '2026-12-21']);
        $this->invoice('Colin', ['status' => 'paid', 'number' => 'FAC-2026-0003', 'total_ttc' => 200000, 'amount_paid' => 200000, 'issue_date' => '2026-11-15', 'due_date' => '2026-12-13']);
        $this->invoice('Dumont', ['total_ttc' => 150000, 'due_date' => null]);   // brouillon

        // Échéance : la plus proche d'abord, sans échéance en dernier ; affichée sur la ligne.
        $this->get(route('invoices.index', ['tri' => 'echeance']))->assertOk()->assertSeeInOrder(['Facture Colin', 'Facture Brun', 'Facture Alpha', 'Facture Dumont'])
            ->assertSee('Échéance le 21/12/2026')->assertSee('Échéance ↑');

        // Reste à payer : le plus à encaisser d'abord (payées et brouillons comptent pour 0) ; affiché sur la ligne.
        $page = $this->get(route('invoices.index', ['tri' => 'reste']))->assertSeeInOrder(['Facture Alpha', 'Facture Brun']);
        $this->assertStringContainsString('Reste 500,00', html_entity_decode(strip_tags($page->getContent())));
        $this->get(route('invoices.index', ['status' => 'unpaid', 'tri' => 'reste']))->assertSeeInOrder(['Facture Alpha', 'Facture Brun'])
            ->assertDontSee('Facture Colin')->assertDontSee('Facture Dumont');

        // Montant, puis client de Z à A.
        $this->get(route('invoices.index', ['tri' => 'montant']))->assertSeeInOrder(['Facture Brun', 'Facture Colin', 'Facture Dumont', 'Facture Alpha']);
        $this->get(route('invoices.index', ['tri' => 'client', 'sens' => 'desc']))->assertSeeInOrder(['Facture Dumont', 'Facture Colin', 'Facture Brun', 'Facture Alpha']);

        // Chaque liste garde son propre tri.
        $this->get(route('invoices.index'))->assertSee('Client Z → A');
        $this->get(route('quotes.index'))->assertSee('Récents ↓');
    }

    public function test_a_salesperson_sorts_only_their_own_documents(): void
    {
        $this->actingAs($this->admin());
        $this->quote('Gérant', ['total_ttc' => 900000]);
        $this->actingAs(User::factory()->create(['role' => 'commercial']));
        $this->quote('Zola', ['total_ttc' => 50000]);
        $this->quote('Abel', ['total_ttc' => 70000]);

        $this->get(route('quotes.index', ['tri' => 'client']))->assertOk()->assertSeeInOrder(['Toiture Abel', 'Toiture Zola'])->assertDontSee('Toiture Gérant');
        $this->get(route('quotes.index', ['tri' => 'montant']))->assertSeeInOrder(['Toiture Abel', 'Toiture Zola']);
    }
}
