<?php

namespace Goldnead\Invoices\Tests\Feature;

use Goldnead\Invoices\Console\Commands\PendingInvoices;
use Goldnead\Invoices\InvoiceWriter;
use Goldnead\Invoices\Models\Invoice;
use Goldnead\Invoices\Tests\TestCase;
use Goldnead\StatamicPayments\Models\Payment;
use Illuminate\Contracts\Console\Kernel;
use PHPUnit\Framework\Attributes\Test;

/**
 * A payment that went to somebody else's account, through this site.
 *
 * A choir sells its own concert tickets and the money lands with the choir. An
 * invoice in this site's name would owe the VAT for a sale it never made
 * (§ 14c UStG).
 */
class SoldBySomebodyElseTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // A rate is known, so that nothing but the seller stops the invoice.
        $app['config']->set('invoices.tax', [
            'merchant_country' => 'DE',
            'prices_include_tax' => true,
            'default_product_class' => 'standard',
            'product_classes' => ['kurs' => 'standard'],
            'zones' => [['countries' => ['DE'], 'rates' => ['standard' => 1900]]],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->app[Kernel::class]->registerCommand($this->app->make(PendingInvoices::class));
    }

    private function payment(array $values = []): Payment
    {
        return Payment::create($values + [
            'provider' => 'fake',
            'provider_id' => 'tr_'.bin2hex(random_bytes(4)),
            'product' => 'kurs',
            'amount_cent' => 11900,
            'currency' => 'EUR',
            'status' => Payment::STATUS_PAID,
            'email' => 'wer@example.com',
            'name' => 'Bärbel Öztürk-Weiß',
            'country' => 'DE',
            'paid_at' => now(),
        ]);
    }

    #[Test]
    public function no_invoice_is_written_in_this_sites_name(): void
    {
        $theirs = $this->payment(['meta' => ['sold_by' => 'Chor Klangfarben e. V.']]);

        $this->assertNull(app(InvoiceWriter::class)->forPayment($theirs));
        $this->assertSame(0, Invoice::count());
    }

    #[Test]
    public function it_is_not_reported_as_missing_either(): void
    {
        $this->payment(['meta' => ['sold_by' => 'Chor Klangfarben e. V.']]);
        $this->payment(['meta' => ['sold_by' => 'Chor Klangfarben e. V.'], 'refunded_cent' => 11900]);

        $this->artisan('invoices:pending', ['--write' => true])
            ->expectsOutputToContain('Jede bezahlte Zahlung hat ihre Rechnung.')
            ->assertSuccessful();

        $this->assertSame(0, Invoice::count());
    }

    #[Test]
    public function a_payment_with_other_notes_is_still_this_sites(): void
    {
        $this->payment(['meta' => ['ticket_order' => 'abc']]);

        $this->artisan('invoices:pending')->expectsOutputToContain('Zahlungen ohne Rechnung');
    }
}
