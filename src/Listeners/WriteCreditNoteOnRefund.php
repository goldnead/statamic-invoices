<?php

namespace Goldnead\Invoices\Listeners;

use Goldnead\Invoices\Exceptions\InvoiceNotWritten;
use Goldnead\Invoices\InvoiceWriter;
use Goldnead\StatamicPayments\Events\PaymentRefunded;
use Illuminate\Support\Facades\Log;

/**
 * A refund is a second document, never a correction.
 */
class WriteCreditNoteOnRefund
{
    public function __construct(protected InvoiceWriter $writer) {}

    public function handle(PaymentRefunded $event): void
    {
        if (! config('invoices.auto_issue', true)) {
            return;
        }

        if (! $event->isFull && ! $event->lines) {
            // Which lines came back is a person's decision; the log is how that person hears of it.
            Log::info('invoices: partial refund, no credit note written', [
                'payment_id' => $event->payment->getKey(),
                'refunded_cent' => $event->amountCent,
                'currency' => $event->payment->currency,
            ]);

            return;
        }

        try {
            $this->writer->creditNoteFor($event->payment, $event);
        } catch (InvoiceNotWritten $e) {
            // Wie beim Ausstellen: die Erstattung ist passiert, das Papier
            // fehlt. Eine Ausnahme bis nach oben wuerde den Widerruf des
            // Zugangs mitreissen, der bereits richtig gelaufen ist.
            Log::warning($e->getMessage(), ['payment_id' => $event->payment->getKey()]);
        }
    }
}
