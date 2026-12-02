<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\DocumentLine;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\Worksite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Facturer un devis accepté d'un montant libre (en € TTC) et remises de ligne en € ou en %. */
class FreeAmountQuoteInvoiceTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-09-26 10:00');
        $this->client = Client::factory()->create(['last_name' => 'Cheron']);
        $this->actingAs($this->admin());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function acceptedQuote(array $lines, string $regime = 'assujetti'): Quote
    {
        $this->post(route('quotes.store'), [
            'client_id' => $this->client->id,
            'worksite_id' => Worksite::factory()->for($this->client)->create()->id,
            'title' => 'Réfection de toiture',
            'validity_days' => 30,
            'vat_regime' => $regime,
            'lines' => $lines,
        ])->assertSessionHasNoErrors();

        $quote = Quote::query()->latest('id')->firstOrFail();
        $this->post(route('quotes.send', $quote));
        $this->post(route('quotes.accept', $quote));

        return $quote->fresh();
    }

    private function invoiceAmount(Quote $quote, string $kind, string $amount): Invoice
    {
        $this->post(route('quotes.invoice', $quote), ['kind' => $kind, 'mode' => 'amount', 'amount' => $amount])
            ->assertSessionHasNoErrors()->assertRedirect();

        return Invoice::query()->latest('id')->firstOrFail();
    }

    public function test_deposit_of_a_free_amount_on_one_vat_rate(): void
    {
        $quote = $this->acceptedQuote([
            ['type' => 'item', 'title' => 'Couverture', 'quantity' => '1', 'unit_price' => '4000', 'vat_rate' => 1000],
        ]);

        $invoice = $this->invoiceAmount($quote, 'deposit', '1 500');

        $this->assertSame('deposit', $invoice->kind);
        $this->assertNull($invoice->percent);
        $this->assertSame(150000, $invoice->total_ttc);
        $this->assertCount(1, $invoice->lines);
        $this->assertMatchesRegularExpression('/^Acompte : 1\s500,00\s€ TTC du devis/u', $invoice->lines[0]->title);
        $this->assertStringContainsString('TTC du devis', $invoice->lines[0]->title);
    }

    public function test_free_amount_is_spread_over_vat_rates_and_lands_on_the_amount(): void
    {
        $quote = $this->acceptedQuote([
            ['type' => 'item', 'title' => 'Couverture', 'quantity' => '1', 'unit_price' => '1000', 'vat_rate' => 1000],
            ['type' => 'item', 'title' => 'Isolation', 'quantity' => '1', 'unit_price' => '500', 'vat_rate' => 550],
            ['type' => 'item', 'title' => 'Peinture', 'quantity' => '1', 'unit_price' => '333,33', 'vat_rate' => 2000],
        ]);

        foreach (['777,77', '1000', '123,45', '999,99'] as $i => $amount) {
            $invoice = $this->invoiceAmount($quote, 'progress', $amount);
            $this->assertCount(3, $invoice->lines);
            $wanted = (int) round((float) str_replace(',', '.', $amount) * 100);
            $this->assertLessThanOrEqual($wanted, $invoice->total_ttc, "Montant $amount");
            $this->assertGreaterThanOrEqual($wanted - 1, $invoice->total_ttc, "Montant $amount");
            $this->assertEqualsCanonicalizing([1000, 550, 2000], $invoice->lines->pluck('vat_rate')->all());
            $invoice->delete();
        }
    }

    public function test_free_amount_works_under_vat_franchise(): void
    {
        $quote = $this->acceptedQuote([
            ['type' => 'item', 'title' => 'Couverture', 'quantity' => '1', 'unit_price' => '2000', 'vat_rate' => 1000],
        ], 'franchise');

        $this->assertSame(123456, $this->invoiceAmount($quote, 'deposit', '1234,56')->total_ttc);
    }

    public function test_free_amount_cannot_exceed_what_is_left_to_invoice(): void
    {
        $quote = $this->acceptedQuote([
            ['type' => 'item', 'title' => 'Couverture', 'quantity' => '1', 'unit_price' => '1000', 'vat_rate' => 1000],
        ]);

        $this->post(route('quotes.invoice', $quote), ['kind' => 'deposit', 'mode' => 'amount', 'amount' => '1100,01'])->assertSessionHasErrors('percent');
        $this->post(route('quotes.invoice', $quote), ['kind' => 'deposit', 'mode' => 'amount', 'amount' => ''])->assertSessionHasErrors('amount');
        $this->post(route('quotes.invoice', $quote), ['kind' => 'deposit', 'mode' => 'amount', 'amount' => 'abc'])->assertSessionHasErrors('percent');
        $this->assertSame(0, Invoice::query()->count());

        $first = $this->invoiceAmount($quote, 'deposit', '600');
        $this->post(route('invoices.send', $first))->assertSessionHasNoErrors();
        $this->post(route('quotes.invoice', $quote), ['kind' => 'progress', 'mode' => 'amount', 'amount' => '500,01'])->assertSessionHasErrors('percent');
        // 500 € TTC à 10 % ne tombe pas juste (454,55 € HT donne 500,01 €) : la facture reste à 499,99 €, jamais au-dessus.
        $total = $this->invoiceAmount($quote, 'progress', '500')->total_ttc + $first->fresh()->total_ttc;
        $this->assertTrue($total <= 110000 && $total >= 109999, "Total $total");
    }

    public function test_final_invoice_deducts_a_free_amount_deposit(): void
    {
        $quote = $this->acceptedQuote([
            ['type' => 'item', 'title' => 'Couverture', 'quantity' => '1', 'unit_price' => '1000', 'vat_rate' => 1000],
            ['type' => 'item', 'title' => 'Isolation', 'quantity' => '1', 'unit_price' => '500', 'vat_rate' => 550],
        ]);
        $deposit = $this->invoiceAmount($quote, 'deposit', '700');
        $this->post(route('invoices.send', $deposit))->assertSessionHasNoErrors();

        $this->post(route('quotes.invoice', $quote), ['kind' => 'final'])->assertSessionHasNoErrors();
        $final = Invoice::query()->latest('id')->firstOrFail();

        $this->assertEqualsWithDelta($quote->total_ttc - $deposit->fresh()->total_ttc, $final->total_ttc, 1);
    }

    public function test_percent_mode_still_works(): void
    {
        $quote = $this->acceptedQuote([
            ['type' => 'item', 'title' => 'Couverture', 'quantity' => '1', 'unit_price' => '1000', 'vat_rate' => 1000],
        ]);
        $this->post(route('quotes.invoice', $quote), ['kind' => 'deposit', 'mode' => 'percent', 'percent' => '30'])->assertSessionHasNoErrors();
        $invoice = Invoice::query()->latest('id')->firstOrFail();
        $this->assertSame(3000, $invoice->percent);
        $this->assertSame(33000, $invoice->total_ttc);
    }

    public function test_invoice_dialog_offers_percent_or_euros(): void
    {
        $quote = $this->acceptedQuote([
            ['type' => 'item', 'title' => 'Couverture', 'quantity' => '1', 'unit_price' => '1000', 'vat_rate' => 1000],
        ]);

        $this->get(route('quotes.show', $quote))->assertOk()
            ->assertSee('En € TTC')->assertSee('name="amount"', false)
            ->assertSee('Reste à facturer sur ce devis');
    }

    public function test_line_discount_in_euros(): void
    {
        $quote = $this->acceptedQuote([
            ['type' => 'item', 'title' => 'Couverture', 'quantity' => '2', 'unit_price' => '500', 'vat_rate' => 1000, 'discount_percent' => '150', 'discount_mode' => 'amount'],
            ['type' => 'item', 'title' => 'Zinguerie', 'quantity' => '1', 'unit_price' => '200', 'vat_rate' => 1000, 'discount_percent' => '10'],
        ]);

        $lines = $quote->lines->values();
        $this->assertSame(15000, $lines[0]->discount_amount);
        $this->assertSame(0, $lines[0]->discount_percent);
        $this->assertSame(85000, $lines[0]->total_ht);
        $this->assertSame(1000, $lines[1]->discount_percent);
        $this->assertSame(18000, $lines[1]->total_ht);
        $this->assertSame(103000, $quote->total_ht);

        $this->get(route('quotes.show', $quote))->assertSee('remise 150,00');
        $this->get(route('quotes.pdf', $quote))->assertOk();

        // Facture complète : la remise en € suit la ligne.
        $this->post(route('quotes.invoice', $quote), ['kind' => 'standard'])->assertSessionHasNoErrors();
        $this->assertSame(15000, DocumentLine::query()->where('document_type', (new Invoice)->getMorphClass())->where('title', 'Couverture')->value('discount_amount'));
    }

    public function test_editor_shows_the_line_discount_mode(): void
    {
        $this->post(route('quotes.store'), [
            'client_id' => $this->client->id,
            'title' => 'Brouillon',
            'validity_days' => 30,
            'lines' => [['type' => 'item', 'title' => 'A', 'quantity' => '1', 'unit_price' => '100', 'vat_rate' => 1000, 'discount_percent' => '12,5', 'discount_mode' => 'amount']],
        ])->assertSessionHasNoErrors();
        $quote = Quote::query()->latest('id')->firstOrFail();

        $this->get(route('quotes.edit', $quote))->assertOk()
            ->assertSee('<option value="amount" selected>€ HT</option>', false)
            ->assertSee('value="12,50"', false);
    }

    public function test_line_discount_in_euros_never_exceeds_the_line(): void
    {
        $quote = $this->acceptedQuote([
            ['type' => 'item', 'title' => 'Couverture', 'quantity' => '1', 'unit_price' => '100', 'vat_rate' => 1000, 'discount_percent' => '500', 'discount_mode' => 'amount'],
            ['type' => 'item', 'title' => 'Zinguerie', 'quantity' => '1', 'unit_price' => '200', 'vat_rate' => 1000],
        ]);

        $this->assertSame(0, $quote->lines->first()->total_ht);
        $this->assertSame(20000, $quote->total_ht);
    }

    public function test_invalid_line_discount_is_refused(): void
    {
        $this->post(route('quotes.store'), [
            'client_id' => $this->client->id,
            'title' => 'Test',
            'validity_days' => 30,
            'lines' => [
                ['type' => 'item', 'title' => 'A', 'quantity' => '1', 'unit_price' => '100', 'vat_rate' => 1000, 'discount_percent' => '-5', 'discount_mode' => 'amount'],
                ['type' => 'item', 'title' => 'B', 'quantity' => '1', 'unit_price' => '100', 'vat_rate' => 1000, 'discount_percent' => '120'],
            ],
        ])->assertSessionHasErrors(['lines.0.discount_percent', 'lines.1.discount_percent']);
    }
}
