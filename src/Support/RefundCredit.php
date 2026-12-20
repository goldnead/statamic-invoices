<?php

namespace Goldnead\Invoices\Support;

use Goldnead\Invoices\Models\Invoice;
use Goldnead\Invoices\Models\InvoiceItem;
use Goldnead\StatamicPayments\Events\PaymentRefunded;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class RefundCredit
{
    public static function effectiveCredits(Invoice $original): Collection
    {
        $restored = Invoice::query()->where('payment_id', $original->payment_id)
            ->where('kind', Invoice::KIND_INVOICE)->where('payment_refund_id', '>', 0)
            ->get(['meta'])->pluck('meta.credit_note_id')->filter();

        return Invoice::query()->where('reverses_invoice_id', $original->getKey())
            ->whereNotIn('id', $restored)->get()->toBase();
    }

    /** Outstanding credits keyed by reversed booking ID. */
    public static function reversals(Invoice $original, Collection $effective): Collection
    {
        $ids = DB::table('payment_refunds')->where('payment_id', $original->payment_id)
            ->whereNotNull('reversed_at')->pluck('id');

        return $effective->keyBy('payment_refund_id')->only($ids);
    }

    /** @return array{id:int, lines:array}|null */
    public static function for(Invoice $original, ?PaymentRefunded $event): ?array
    {
        $credits = self::effectiveCredits($original);
        $amount = $event->amountCent ?? $original->gross_cent;
        if ($amount < 0 || $credits->sum('gross_cent') + $amount > $original->gross_cent) {
            return null;
        }

        $id = $event?->refundId;
        if ($id !== null) {
            if ($credits->contains('payment_refund_id', $id)
                || ! DB::table('payment_refunds')->where('payment_id', $original->payment_id)
                    ->where('id', $id)->whereNull('reversed_at')->where('event_pending', false)
                    ->lockForUpdate()->first()) {
                return null;
            }
        } elseif ($event !== null) {
            if (! $event->isFull) {
                return null;
            }
            if ((int) $event->payment->fresh()?->refunded_cent !== $original->gross_cent) {
                DB::table('invoice_refund_reviews')->insertOrIgnore(['payment_id' => $original->payment_id]);

                return null;
            }
        }

        $prior = InvoiceItem::query()->whereIn('invoice_id', $credits->pluck('id'))->get();
        if ($id === null || ! $event->lines || $original->items->whereNotNull('payment_item_id')->isEmpty()) {
            if ($event && ! $event->isFull) {
                return null;
            }

            if ($id !== null && (int) $event->payment->fresh()?->refunded_cent !== $original->gross_cent) {
                return null;
            }

            // The final movement may settle several unallocated partial refunds.
            $lines = self::remaining($original, $prior);
            if (! $lines || array_sum(array_column($lines, 'gross_cent')) + $credits->sum('gross_cent') !== $original->gross_cent) {
                return null;
            }

            return ['id' => $id ?? 0, 'lines' => $lines];
        }

        $result = [];
        $seen = [];
        foreach ($event->lines as $selection) {
            $key = $selection['payment_item_id'];
            $items = $original->items->where('payment_item_id', $key);
            if (isset($seen[$key]) || $items->isEmpty()) {
                return null;
            }
            $seen[$key] = true;
            $used = $prior->where('payment_item_id', $key);
            if ($items->count() > 1) {
                // One shipping unit may have several tax components.
                if ($used->isNotEmpty() || $selection['quantity'] !== 1 || $items->sum('gross_cent') !== $selection['amount_cent']) {
                    return null;
                }
                foreach ($items as $item) {
                    $result[] = self::snapshot($item);
                }

                continue;
            }

            $line = self::portion(self::snapshot($items->first()), $used, $selection['quantity'], $selection['amount_cent']);
            if ($line === null) {
                return null;
            }
            $result[] = $line;
        }

        // Payments omits free items from the allocation.
        if ($event->isFull) {
            foreach ($original->items->where('gross_cent', 0) as $item) {
                if (! isset($seen[$item->payment_item_id]) && ! $prior->contains('payment_item_id', $item->payment_item_id)) {
                    $result[] = self::snapshot($item);
                }
            }
        }

        return array_sum(array_column($result, 'gross_cent')) === $amount ? ['id' => $id, 'lines' => $result] : null;
    }

    private static function remaining(Invoice $original, Collection $prior): ?array
    {
        $lines = [];
        foreach ($original->items as $item) {
            $used = $prior->where('payment_item_id', $item->payment_item_id);
            if ($used->isEmpty()) {
                $lines[] = self::snapshot($item);

                continue;
            }

            // Split shipping components are always credited together.
            $quantity = $item->quantity - $used->sum('quantity');
            if ($quantity <= 0) {
                continue;
            }

            $line = self::portion(self::snapshot($item), $used, $quantity, $item->gross_cent - $used->sum('gross_cent'));
            if ($line === null) {
                return null;
            }
            $lines[] = $line;
        }

        return $lines;
    }

    private static function snapshot(InvoiceItem $item): array
    {
        return $item->only([
            'tax_reason', 'tax_notes', 'payment_item_id', 'product', 'name', 'quantity', 'unit_net_cent', 'discount_cent',
            'net_cent', 'tax_rate_bp', 'tax_mechanism', 'place_of_supply', 'tax_cent', 'gross_cent',
        ]);
    }

    private static function portion(array $line, Collection $used, int $quantity, int $gross): ?array
    {
        $remaining = $line['gross_cent'] - $used->sum('gross_cent');
        $units = $line['quantity'] - $used->sum('quantity');
        if ($quantity < 1 || $quantity > $units || $gross <= 0 || $gross > $remaining
            || ($quantity === $units) !== ($gross === $remaining)) {
            return null;
        }

        $cumulative = $used->sum('quantity') + $quantity;
        $target = (int) round($line['tax_cent'] * $cumulative / $line['quantity']);
        $tax = max(0, min($gross, $target - $used->sum('tax_cent')));
        $net = $gross - $tax;
        $unit = max($line['unit_net_cent'], (int) ceil($net / $quantity));

        return array_replace($line, [
            'quantity' => $quantity, 'unit_net_cent' => $unit, 'discount_cent' => $unit * $quantity - $net,
            'gross_cent' => $gross, 'tax_cent' => $tax, 'net_cent' => $net,
        ]);
    }
}
