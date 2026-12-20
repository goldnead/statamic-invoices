<?php

namespace Goldnead\Invoices\Listeners;

use Goldnead\Invoices\Exceptions\InvoiceNotWritten;
use Goldnead\Invoices\InvoiceWriter;
use Goldnead\StatamicPayments\Events\RefundReversed;
use Illuminate\Support\Facades\Log;

class WriteInvoiceOnRefundReversal
{
    public function __construct(private InvoiceWriter $writer) {}

    public function handle(RefundReversed $event): void
    {
        if (! config('invoices.auto_issue', true)) {
            return;
        }

        try {
            $this->writer->reverseCredit($event);
        } catch (InvoiceNotWritten $e) {
            Log::warning($e->getMessage(), ['payment_id' => $event->payment->getKey()]);
        }
    }
}
