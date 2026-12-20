<?php

namespace Goldnead\Invoices\Tests\Feature;

use Goldnead\Invoices\Console\Commands\PendingInvoices;
use Goldnead\Invoices\Export\Period;
use Goldnead\Invoices\Export\TaxReport;
use Goldnead\Invoices\InvoiceWriter;
use Goldnead\Invoices\Listeners\WriteCreditNoteOnRefund;
use Goldnead\Invoices\Listeners\WriteInvoiceOnRefundReversal;
use Goldnead\Invoices\Models\Invoice;
use Goldnead\Invoices\Support\Renderer;
use Goldnead\Invoices\Tests\TestCase;
use Goldnead\StatamicPayments\Events\PaymentRefunded;
use Goldnead\StatamicPayments\Events\RefundReversed;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\RefundLines;
use Goldnead\StatamicPayments\Support\Refunds;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;

class GoodsRefundTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Event::listen(RefundReversed::class, WriteInvoiceOnRefundReversal::class);
        Event::listen(PaymentRefunded::class, WriteCreditNoteOnRefund::class);
        $this->app[Kernel::class]->registerCommand($this->app->make(PendingInvoices::class));
    }

    private function allocated(Payment $payment, int $amount, string $reference, array $lines): PaymentRefunded
    {
        app(Refunds::class)->record($payment, $amount, $reference, $lines);
        $payment->refresh();
        $id = DB::table('payment_refunds')->where('payment_id', $payment->id)->where('reference', $reference)->value('id');
        $full = $payment->refunded_cent >= $payment->amount_cent;

        return new PaymentRefunded($payment, $amount, $full, $lines, $id);
    }

    private function order(array $prices): Payment
    {
        config([
            'invoices.auto_issue' => true,
            'statamic-payments.products.shirt' => ['type' => 'physical', 'digital' => false, 'amount_cent' => 1190],
            'invoices.tax' => [
                'merchant_country' => 'DE', 'prices_include_tax' => true,
                'default_product_class' => 'standard',
                'zones' => [['countries' => ['DE'], 'rates' => ['standard' => 1900, 'reduced' => 700]]],
            ],
        ]);
        $payment = Payment::create([
            'provider' => 'fake', 'provider_id' => uniqid(), 'product' => 'basket',
            'amount_cent' => array_sum($prices), 'currency' => 'EUR', 'status' => Payment::STATUS_PAID,
            'email' => 'wer@example.com', 'name' => 'Test', 'country' => 'DE', 'paid_at' => now(),
        ]);
        foreach ($prices as $handle => $price) {
            $payment->items()->create([
                'product' => $handle, 'name' => $handle === 'shipping:post' ? 'Versand' : $handle,
                'kind' => $handle === 'shipping:post' ? 'shipping' : 'primary',
                'amount_cent' => $price, 'quantity' => 1,
            ]);
        }

        return $payment;
    }

    #[Test]
    public function a_full_booking_reverses_an_invoice_without_historical_item_links(): void
    {
        $payment = $this->order(['shirt' => 1190]);
        $invoice = app(InvoiceWriter::class)->forPayment($payment);
        DB::table('invoice_items')->where('invoice_id', $invoice->id)->update(['payment_item_id' => null]);
        $lines = [['payment_item_id' => $payment->items->sole()->id, 'quantity' => 1, 'amount_cent' => 1190]];
        $this->allocated($payment, 1190, 'old', $lines);
        $credit = Invoice::where('reverses_invoice_id', $invoice->id)->sole();
        $this->assertSame(1190, $credit->gross_cent);
        $this->assertSame(190, $credit->tax_cent);
    }

    #[Test]
    public function shipping_follows_each_single_rate_and_the_full_refund(): void
    {
        foreach (['shirt' => 1900, 'noten' => 700] as $handle => $rate) {
            $payment = $this->order(['shipping:post' => 501, $handle => 1000]);
            $original = app(InvoiceWriter::class)->forPayment($payment);
            $this->assertSame([$rate, $rate], $original->items->pluck('tax_rate_bp')->all());
            $this->assertSame(1501, $original->gross_cent);
            app(Refunds::class)->record($payment, 1501, 'full');
            $credit = Invoice::where('reverses_invoice_id', $original->id)->sole();
            $this->assertSame($original->tax_cent, $credit->tax_cent);
            $this->assertStringContainsString('Storniert die Rechnung '.$original->number, app(Renderer::class)->html($credit));
            $this->assertSame([1000, 501], $credit->items->pluck('gross_cent')->all());
        }
    }

    #[Test]
    public function mixed_shipping_and_two_allocated_refunds_cancel_in_the_report(): void
    {
        $payment = $this->order(['shirt' => 2380, 'noten' => 1070, 'shipping:post' => 502]);
        $original = app(InvoiceWriter::class)->forPayment($payment);
        $this->assertEquals(['shirt' => 2380, 'noten' => 1070, 'Versand 19 %' => 335, 'Versand 7 %' => 167], $original->items->pluck('gross_cent', 'name')->all());
        config(['invoices.tax.zones' => []]);
        ['shirt' => $shirt, 'noten' => $notes, 'shipping:post' => $shipping] = $payment->items->pluck('id', 'product')->all();
        foreach ([[$notes], [$shirt, $shipping]] as $i => $ids) {
            $lines = app(RefundLines::class)->quote($payment->refresh(), array_map(fn ($id) => ['payment_item_id' => $id, 'quantity' => 1], $ids));
            $amount = array_sum(array_column($lines, 'amount_cent'));
            $event = $this->allocated($payment, $amount, 'r'.$i, $lines);
            event($event);
            $this->assertSame($i + 2, Invoice::count());
        }
        $credits = Invoice::where('kind', Invoice::KIND_CREDIT_NOTE)->orderBy('id')->get();
        $this->assertSame(DB::table('payment_refunds')->orderBy('id')->pluck('id')->all(), $credits->pluck('payment_refund_id')->all());
        $this->assertSame([700], $credits[0]->items->pluck('tax_rate_bp')->all());
        $this->assertEqualsCanonicalizing([1900, 1900, 700], $credits[1]->items->pluck('tax_rate_bp')->all());
        $this->assertSame($original->gross_cent, $credits->sum('gross_cent'));
        $this->assertNull(app(InvoiceWriter::class)->creditNoteFor($payment));
        $report = TaxReport::for(Period::year(now()->format('Y')));
        $this->assertSame(2, $report->creditNotes);
        $this->assertSame(['net' => 0, 'tax' => 0, 'gross' => 0], $report->totals);
    }

    #[Test]
    public function identical_unit_returns_consume_rounding_once(): void
    {
        $payment = $this->order(['shirt' => 2000]);
        $payment->items()->update(['quantity' => 2, 'amount_cent' => 1001, 'discount_cent' => 2]);
        $invoice = app(InvoiceWriter::class)->forPayment($payment);
        $lines = [['payment_item_id' => $payment->items->first()->id, 'quantity' => 1, 'amount_cent' => 1000]];
        foreach (['a', 'b'] as $reference) {
            $this->allocated($payment, 1000, $reference, $lines);
        }
        $credits = Invoice::where('kind', Invoice::KIND_CREDIT_NOTE)->get();
        $this->assertCount(2, $credits);
        $this->assertSame($invoice->tax_cent, $credits->sum('tax_cent'));
        $this->assertSame([1, 1], $credits->map(fn ($doc) => $doc->items->sole()->quantity)->all());
    }

    #[Test]
    public function unallocated_refunds_stay_pending_until_the_final_booking(): void
    {
        $payment = $this->order(['kurs' => 1000]);
        app(InvoiceWriter::class)->forPayment($payment);
        app(Refunds::class)->record($payment, 400, 'r1');
        $this->assertSame(1, Artisan::call('invoices:pending', ['--write' => true]));
        $this->assertStringContainsString('400', Artisan::output());
        $this->assertSame(1, Invoice::count());
        app(Refunds::class)->record($payment, 600, 'r2');
        $credit = Invoice::where('kind', 'credit_note')->sole();
        $this->assertSame(1000, $credit->gross_cent);
        $this->assertSame(DB::table('payment_refunds')->where('reference', 'r2')->value('id'), $credit->payment_refund_id);
        $this->assertSame(0, Artisan::call('invoices:pending', ['--write' => true]));
    }

    #[Test]
    public function unallocated_final_booking_credits_only_remaining_units(): void
    {
        $payment = $this->order(['kurs' => 2000]);
        $payment->items()->update(['quantity' => 2, 'amount_cent' => 1000]);
        $original = app(InvoiceWriter::class)->forPayment($payment);
        $this->allocated($payment, 1000, 'a', [
            ['payment_item_id' => $payment->items->sole()->id, 'quantity' => 1, 'amount_cent' => 1000],
        ]);
        app(Refunds::class)->record($payment, 1000, 'b');
        $credits = Invoice::where('kind', 'credit_note')->get();
        $this->assertCount(2, $credits);
        $this->assertSame(1, $credits->last()->items->sole()->quantity);
        $this->assertSame(2000, $credits->sum('gross_cent'));
        $this->assertSame($original->tax_cent, $credits->sum('tax_cent'));
    }

    #[Test]
    public function allocated_full_refund_includes_free_download(): void
    {
        config(['statamic-payments.products.bonus' => ['digital' => true, 'amount_cent' => 0]]);
        $payment = $this->order(['kurs' => 1000, 'bonus' => 0]);
        $original = app(InvoiceWriter::class)->forPayment($payment);
        $this->allocated($payment, 1000, 'full', [
            ['payment_item_id' => $payment->items->firstWhere('product', 'kurs')->id, 'quantity' => 1, 'amount_cent' => 1000],
        ]);
        $credit = Invoice::where('reverses_invoice_id', $original->id)->sole();
        $this->assertEquals(['kurs' => 1000, 'bonus' => 0], $credit->items->pluck('gross_cent', 'product')->all());
    }

    #[Test]
    public function sheet_music_without_type_uses_austrian_oss_for_goods_and_shipping(): void
    {
        $payment = $this->order(['noten' => 1100, 'kurs' => 1190, 'shipping:post' => 110]);
        config(['invoices.tax.oss' => ['destination_taxation' => true, 'shipped_rates' => true]]);
        $payment->meta = ['shipping_address' => ['country' => 'AT']];
        $invoice = app(InvoiceWriter::class)->forPayment($payment);
        $this->assertNull(config('statamic-payments.products.noten.type'));
        $this->assertEquals(['noten' => 1000, 'kurs' => 1900, 'Versand' => 1000], $invoice->items->pluck('tax_rate_bp', 'name')->all());
    }

    #[Test]
    public function goods_and_shipping_use_destination_but_downloads_keep_buyer_country(): void
    {
        $payment = $this->order(['shirt' => 1200, 'noten' => 1100, 'kurs' => 1190, 'shipping:post' => 230]);
        config(['invoices.tax.oss' => ['destination_taxation' => true, 'shipped_rates' => true]]);
        $payment->meta = ['shipping_address' => ['country' => 'AT']];
        $invoice = app(InvoiceWriter::class)->forPayment($payment);
        $this->assertSame('DE', $invoice->buyer_country);
        $this->assertEquals(['shirt' => 2000, 'noten' => 1000, 'kurs' => 1900, 'Versand 10 %' => 1000, 'Versand 20 %' => 2000], $invoice->items->pluck('tax_rate_bp', 'name')->all());
        $this->assertEqualsCanonicalizing(['DE', 'AT', 'AT', 'AT', 'AT'], $invoice->items->pluck('place_of_supply')->all());
    }

    #[Test]
    public function only_goods_contribute_to_shipping_unless_there_are_none(): void
    {
        $payment = $this->order(['noten' => 1070, 'kurs' => 11900, 'shipping:post' => 550]);
        $invoice = app(InvoiceWriter::class)->forPayment($payment);
        $this->assertSame([700], $invoice->items->where('name', 'Versand')->pluck('tax_rate_bp')->all());
        $other = $this->order(['kurs' => 1190, 'shipping:post' => 550]);
        $this->assertSame([1900, 1900], app(InvoiceWriter::class)->forPayment($other)->items->pluck('tax_rate_bp')->all());
    }

    #[Test]
    public function replay_by_id_never_consumes_the_next_identical_booking(): void
    {
        $payment = $this->order(['shirt' => 2000]);
        $payment->items()->update(['quantity' => 2, 'amount_cent' => 1000]);
        app(InvoiceWriter::class)->forPayment($payment);
        $lines = [['payment_item_id' => $payment->items->sole()->id, 'quantity' => 1, 'amount_cent' => 1000]];
        $first = $this->allocated($payment, 1000, 'a', $lines);
        config(['invoices.auto_issue' => false]);
        $second = $this->allocated($payment, 1000, 'b', $lines);
        config(['invoices.auto_issue' => true]);
        $listener = app(WriteCreditNoteOnRefund::class);
        $listener->handle($first);
        $this->assertSame(2, Invoice::count());
        $this->assertSame(1, Artisan::call('invoices:pending', ['--write' => true]));
        $listener->handle($second);
        $this->assertSame(3, Invoice::count());
    }

    #[Test]
    public function identified_notes_do_not_wait_for_an_unresolved_shirt(): void
    {
        $payment = $this->order(['shirt' => 1190, 'noten' => 1070]);
        app(InvoiceWriter::class)->forPayment($payment);
        config(['invoices.auto_issue' => false]);
        foreach (['shirt' => 1190, 'noten' => 1070] as $handle => $amount) {
            $lines = [['payment_item_id' => $payment->items->firstWhere('product', $handle)->id, 'quantity' => 1, 'amount_cent' => $amount]];
            $event = $this->allocated($payment, $amount, $handle, $lines);
        }
        config(['invoices.auto_issue' => true]);
        app(WriteCreditNoteOnRefund::class)->handle($event);
        $this->assertSame('noten', Invoice::where('kind', 'credit_note')->sole()->items->sole()->product);
        $this->assertSame(1, Artisan::call('invoices:pending', ['--write' => true]));
        $this->assertStringContainsString('1190', Artisan::output());
    }

    #[Test]
    public function reversing_a_credit_restores_tax_and_units_once(): void
    {
        $payment = $this->order(['shirt' => 1190, 'noten' => 1070]);
        $original = app(InvoiceWriter::class)->forPayment($payment);
        $lines = [['payment_item_id' => $payment->items->firstWhere('product', 'shirt')->id, 'quantity' => 1, 'amount_cent' => 1190]];
        $refunds = app(Refunds::class);
        $this->allocated($payment, 1190, 'a', $lines);
        $credit = Invoice::where('kind', 'credit_note')->sole();
        $refunds->releaseFailed($payment, ['id' => 'a', 'amount' => 1190]);
        RefundReversed::dispatch($payment, 'a', 1190, $lines, $credit->payment_refund_id);
        $this->assertSame(3, Invoice::count());
        $counter = Invoice::latest('id')->first();
        $this->assertSame('invoice', $counter->kind);
        $this->assertSame($credit->id, $counter->meta['credit_note_id']);
        $this->assertSame($original->id, $counter->meta['original_invoice_id']);
        $this->assertSame(3, Invoice::distinct()->count('number'));
        $this->assertSame(190, $counter->items->sole()->tax_cent);
        $html = app(Renderer::class)->html($counter);
        foreach ([$original, $credit] as $document) {
            $this->assertStringContainsString($document->number, $html);
        }
        $this->assertSame($original->tax_cent, TaxReport::for(Period::year(now()->format('Y')))->totals['tax']);
        $this->assertSame(0, Artisan::call('invoices:pending', ['--write' => true]));
        $this->allocated($payment->refresh(), 1190, 'b', $lines);
        $this->assertSame(4, Invoice::count());
        $this->assertSame(70, TaxReport::for(Period::year(now()->format('Y')))->totals['tax']);
        $this->assertSame(0, Artisan::call('invoices:pending', ['--write' => true]));
    }

    #[Test]
    public function a_missing_counter_invoice_cannot_mask_another_refund(): void
    {
        $payment = $this->order(['shirt' => 1190]);
        app(InvoiceWriter::class)->forPayment($payment);
        $refunds = app(Refunds::class);
        $refunds->record($payment, 1190, 'a');
        config(['invoices.auto_issue' => false]);
        $refunds->releaseFailed($payment, ['id' => 'a', 'amount' => 1190]);
        $refunds->record($payment->refresh(), 1190, 'b');
        $this->assertSame(1, Artisan::call('invoices:pending', ['--write' => true]));
        $output = Artisan::output();
        $this->assertStringContainsString('1190', $output);
        $this->assertSame(3, Invoice::count());
    }

    #[Test]
    public function reversed_booking_cannot_cancel_a_later_reference_free_credit(): void
    {
        $payment = $this->order(['shirt' => 1190]);
        app(InvoiceWriter::class)->forPayment($payment);
        $refunds = app(Refunds::class);
        config(['invoices.auto_issue' => false]);
        $refunds->record($payment, 1190, 'a');
        $refunds->releaseFailed($payment, ['id' => 'a', 'amount' => 1190]);
        config(['invoices.auto_issue' => true]);
        $refunds->record($payment->refresh(), 1190);
        RefundReversed::dispatch($payment, 'a', 1190, refundId: DB::table('payment_refunds')->value('id'));
        $this->assertSame(1, Artisan::call('invoices:pending', ['--write' => true]));
        $this->assertSame(2, Invoice::count());
        $this->assertSame(0, Invoice::where('kind', 'credit_note')->sole()->payment_refund_id);
    }

    #[Test]
    public function replay_of_reversed_full_refund_cannot_credit_another_booking(): void
    {
        $payment = $this->order(['shirt' => 1190]);
        app(InvoiceWriter::class)->forPayment($payment);
        config(['invoices.auto_issue' => false]);
        $refunds = app(Refunds::class);
        $refunds->record($payment, 1190, 'a');
        $id = DB::table('payment_refunds')->value('id');
        $refunds->releaseFailed($payment, ['id' => 'a', 'amount' => 1190]);
        $refunds->record($payment->refresh(), 1190, 'b');
        config(['invoices.auto_issue' => true]);
        PaymentRefunded::dispatch($payment, 1190, true, refundId: $id);
        $this->assertSame(1, Artisan::call('invoices:pending', ['--write' => true]));
        $this->assertSame(1, Invoice::count());
    }

    #[Test]
    public function partial_refund_without_reference_stays_pending(): void
    {
        $payment = $this->order(['shirt' => 1190]);
        app(InvoiceWriter::class)->forPayment($payment);
        app(Refunds::class)->record($payment, 400);
        $this->assertSame(1, Artisan::call('invoices:pending', ['--write' => true]));
        $this->assertStringContainsString('400', Artisan::output());
        $this->assertSame(1, Invoice::count());
    }

    #[Test]
    public function partial_credits_print_only_the_selected_explanations(): void
    {
        $payment = $this->order(['kurs' => 1190, 'shirt' => 1190]);
        $payment->country = 'US';
        $payment->meta = ['shipping_address' => ['country' => 'DE']];
        $original = app(InvoiceWriter::class)->forPayment($payment);
        $this->assertNotNull($original->tax_note);
        $this->assertNotEmpty($original->meta['tax_notes']);
        $lines = [['payment_item_id' => $payment->items->firstWhere('product', 'shirt')->id, 'quantity' => 1, 'amount_cent' => 1190]];
        $this->allocated($payment, 1190, 'a', $lines);
        $credit = Invoice::where('kind', 'credit_note')->sole();
        $this->assertSame($original->items->firstWhere('product', 'shirt')->tax_reason, $credit->tax_reason);
        $this->assertNull($credit->tax_note);
        $this->assertArrayNotHasKey('tax_notes', $credit->meta);
        foreach (['de' => 'Gutschrift zur Rechnung ', 'en' => 'Credit note for invoice '] as $locale => $prefix) {
            app()->setLocale($locale);
            $html = app(Renderer::class)->html($credit);
            $this->assertStringContainsString($prefix.$original->number, $html);
            $this->assertStringNotContainsString('Storniert die Rechnung', $html);
        }
    }

    #[Test]
    public function thirty_three_unit_returns_match_one_booking(): void
    {
        foreach ([1, 33] as $size) {
            $payment = $this->order(['shirt' => 100000]);
            $payment->meta = ['address' => 'Testweg 1, Berlin'];
            $payment->items()->update(['quantity' => 100, 'amount_cent' => 1000]);
            $original = app(InvoiceWriter::class)->forPayment($payment);
            $lines = [['payment_item_id' => $payment->items->sole()->id, 'quantity' => $size, 'amount_cent' => 1000 * $size]];
            for ($i = 0; $i < 33; $i += $size) {
                $this->allocated($payment, 1000 * $size, 'r'.$i, $lines);
            }
            $credits = Invoice::where('reverses_invoice_id', $original->id)->get();
            $this->assertCount(intdiv(33, $size), $credits);
            $this->assertSame(5269, $credits->sum('tax_cent'));
        }
    }

    #[Test]
    public function rollback_checks_for_multiple_credits_before_any_ddl(): void
    {
        $default = DB::getDefaultConnection();
        config(['database.connections.rollback' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        DB::setDefaultConnection('rollback');
        try {
            DB::statement('CREATE TABLE invoices (payment_id INTEGER, kind TEXT, payment_refund_id INTEGER)');
            DB::statement('CREATE UNIQUE INDEX invoices_per_refund ON invoices(payment_id,kind,payment_refund_id)');
            DB::statement("INSERT INTO invoices VALUES (1,'credit_note',1),(1,'credit_note',2)");
            $this->assertSame(0, DB::transactionLevel());
            $migration = require __DIR__.'/../../database/migrations/2026_12_20_120000_link_invoice_lines_and_refunds.php';
            try {
                $migration->down();
                $this->fail('Expected rollback to stop');
            } catch (\RuntimeException $e) {
                $this->assertSame(__('invoices::messages.rollback_refunds'), $e->getMessage());
            }
            $this->assertSame([1, 2], DB::table('invoices')->pluck('payment_refund_id')->all());
            $this->assertSame('invoices_per_refund', DB::selectOne('PRAGMA index_list(invoices)')->name);
        } finally {
            DB::setDefaultConnection($default);
            DB::purge('rollback');
        }
    }

    #[Test]
    public function reversed_zero_tax_units_never_create_negative_tax(): void
    {
        $payment = $this->order(['shirt' => 30]);
        $payment->items()->update(['quantity' => 10, 'amount_cent' => 3]);
        $this->assertSame(5, app(InvoiceWriter::class)->forPayment($payment)->tax_cent);
        $lines = [['payment_item_id' => $payment->items->sole()->id, 'quantity' => 1, 'amount_cent' => 3]];
        foreach (range(1, 6) as $i) {
            $this->allocated($payment, 3, 'r'.$i, $lines);
        }
        $this->assertSame([1, 0, 1, 0, 1, 0], Invoice::where('kind', 'credit_note')->orderBy('id')->pluck('tax_cent')->all());
        foreach ([2, 4, 6] as $i) {
            app(Refunds::class)->releaseFailed($payment, ['id' => 'r'.$i, 'amount' => 3]);
        }
        $this->allocated($payment, 3, 'r7', $lines);
        $last = Invoice::latest('id')->first();
        $this->assertSame('credit_note', $last->kind);
        $this->assertSame(0, $last->tax_cent);
        $this->assertSame(3, $last->net_cent);
    }

    #[Test]
    public function full_refund_without_reference_reverses_the_course(): void
    {
        $payment = $this->order(['kurs' => 4900]);
        $original = app(InvoiceWriter::class)->forPayment($payment);
        app(Refunds::class)->record($payment, 4900);
        $this->assertSame(0, DB::table('payment_refunds')->count());
        $this->assertSame(4900, Invoice::where('reverses_invoice_id', $original->id)->sole()->gross_cent);
        $this->assertSame(0, Artisan::call('invoices:pending', ['--write' => true]));
    }

    #[Test]
    public function a_taken_number_does_not_roll_back_the_refund_dispatch(): void
    {
        $payment = $this->order(['shirt' => 1190]);
        app(InvoiceWriter::class)->forPayment($payment);
        DB::table('invoice_counters')->update(['last_number' => 0]);
        $level = DB::transactionLevel();
        Event::listen(TransactionRolledBack::class, fn () => $this->fail('Unexpected savepoint rollback'));

        app(Refunds::class)->record($payment, 1190, 'collision');

        $this->assertSame($level, DB::transactionLevel());
        $this->assertSame(1190, $payment->refresh()->refunded_cent);
        $this->assertSame(0, DB::table('invoice_counters')->value('last_number'));
        $this->assertSame(1, Invoice::count());
        $this->assertSame(1, Artisan::call('invoices:pending', ['--write' => true]));
    }

    #[Test]
    public function pending_retries_a_number_collision_once_before_the_next_full_refund(): void
    {
        $payment = $this->order(['shirt' => 1190]);
        app(InvoiceWriter::class)->forPayment($payment);
        $refunds = app(Refunds::class);
        $refunds->record($payment, 1190, 'a');
        DB::table('invoice_counters')->update(['last_number' => 1]);
        $level = DB::transactionLevel();
        Event::listen(TransactionRolledBack::class, fn () => $this->fail('Unexpected savepoint rollback'));
        $refunds->releaseFailed($payment, ['id' => 'a', 'amount' => 1190]);
        $this->assertSame($level, DB::transactionLevel());
        $this->assertSame(0, $payment->refresh()->refunded_cent);
        $this->assertNotNull(DB::table('payment_refunds')->where('reference', 'a')->value('reversed_at'));
        $this->assertSame(1, DB::table('invoice_counters')->value('last_number'));
        $this->assertSame(2, Invoice::count());
        $this->assertSame(1, Artisan::call('invoices:pending', ['--write' => true]));
        $this->assertStringContainsString(__('invoices::messages.review_refund', ['id' => $payment->id]), Artisan::output());
        DB::table('invoice_counters')->update(['last_number' => 2]);
        foreach ([1, 2] as $run) {
            $this->assertSame(0, Artisan::call('invoices:pending', ['--write' => true]));
            $this->assertSame(3, Invoice::count());
        }
        $refunds->record($payment->refresh(), 1190, 'b');
        $this->assertSame(2, Invoice::where('kind', 'credit_note')->count());
    }

    #[Test]
    public function reversal_without_matching_credit_stays_pending_even_with_a_later_legacy_credit(): void
    {
        $payment = $this->order(['shirt' => 1190]);
        $writer = app(InvoiceWriter::class);
        $writer->forPayment($payment);
        config(['invoices.auto_issue' => false]);
        $refunds = app(Refunds::class);
        $refunds->record($payment, 1190, 'a');
        $refunds->releaseFailed($payment, ['id' => 'a', 'amount' => 1190]);
        $this->assertSame(1, Artisan::call('invoices:pending', ['--write' => true]));
        $refunds->record($payment->refresh(), 1190, 'b');
        $writer->creditNoteFor($payment->refresh());
        config(['invoices.auto_issue' => true]);
        $id = DB::table('payment_refunds')->where('reference', 'a')->value('id');
        RefundReversed::dispatch($payment, 'a', 1190, refundId: $id);
        $this->assertSame(1, Artisan::call('invoices:pending', ['--write' => true]));
        $this->assertStringContainsString(__('invoices::messages.review_refund', ['id' => $payment->id]), Artisan::output());
        $this->assertSame(2, Invoice::count());
    }

    #[Test]
    public function austrian_vat_id_survives_delivery_to_germany(): void
    {
        $payment = $this->order(['shirt' => 1190]);
        $payment->country = 'AT';
        $payment->meta = ['vat_id' => 'ATU12345678', 'shipping_address' => ['country' => 'DE']];
        $invoice = app(InvoiceWriter::class)->forPayment($payment);
        $this->assertSame('AT', $invoice->buyer_country);
        $this->assertSame('ATU12345678', $invoice->buyer_vat_id);
        $this->assertSame('DE', $invoice->items->sole()->place_of_supply);
        $this->assertSame(1900, $invoice->items->sole()->tax_rate_bp);
    }

    #[Test]
    public function rollback_preserves_even_one_allocated_credit(): void
    {
        $payment = $this->order(['shirt' => 1190, 'noten' => 1070]);
        app(InvoiceWriter::class)->forPayment($payment);
        $this->allocated($payment, 1190, 'a', [['payment_item_id' => $payment->items->firstWhere('product', 'shirt')->id, 'quantity' => 1, 'amount_cent' => 1190]]);
        $migration = require __DIR__.'/../../database/migrations/2026_12_20_120000_link_invoice_lines_and_refunds.php';
        try {
            $migration->down();
            $this->fail('Expected rollback to stop');
        } catch (\RuntimeException $e) {
            $this->assertSame(__('invoices::messages.rollback_refunds'), $e->getMessage());
        }
        $this->assertSame(3, DB::table('invoice_items')->whereNotNull('payment_item_id')->count());
        $this->assertSame(1, Invoice::where('payment_refund_id', '>', 0)->count());
    }
}
