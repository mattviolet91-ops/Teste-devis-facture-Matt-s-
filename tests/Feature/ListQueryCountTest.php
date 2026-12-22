<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\Quote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Listes de factures et de paiements : le nombre de lectures de la base ne grandit pas avec le nombre de factures. */
class ListQueryCountTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    /** Factures envoyées, en retard, chacune avec son devis (client particulier : règle des 7 jours vérifiée). */
    private function overdueInvoices(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $client = Client::factory()->create(['type' => 'particulier']);
            $quote = new Quote(['client_id' => $client->id, 'title' => 'Toiture']);
            $quote->forceFill(['number' => 'DEV-'.(++$this->n), 'status' => 'accepted', 'issue_date' => '2026-09-01', 'valid_until' => '2026-10-01'])->save();
            $invoice = new Invoice(['client_id' => $client->id, 'title' => 'Toiture']);
            $invoice->forceFill(['kind' => 'standard', 'quote_id' => $quote->id, 'number' => 'FAC-'.$this->n, 'status' => 'sent', 'issue_date' => '2026-10-01', 'due_date' => '2026-10-31', 'total_ttc' => 10000])->save();
        }
    }

    private function queries(string $url): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($url)->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    public function test_invoice_and_payment_lists_read_the_database_a_fixed_number_of_times(): void
    {
        $this->actingAs($this->admin());
        $this->overdueInvoices(2);
        // Première visite : les réglages sont lus puis gardés ; on compte ensuite.
        $this->get(route('invoices.index'));
        $few = [$this->queries(route('invoices.index')), $this->queries(route('payments.index'))];
        $this->overdueInvoices(8);
        $many = [$this->queries(route('invoices.index')), $this->queries(route('payments.index'))];

        $this->assertSame($few, $many);
        $this->get(route('payments.index'))->assertSee('En retard');
    }
}
