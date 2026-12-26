<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\Log;

/**
 * One payment pays exactly one order.
 *
 * Call these inside the transaction that holds the row lock of the order.
 * The unique index on orders.transaction_id is the last line of defence when
 * two different orders claim the same payment at the same moment.
 */
class OrderPaymentClaim
{
    /** Keys in payment_details that hold an id of the payment that paid the order. */
    private const ID_KEYS = [
        'stripe_payment_intent_id', 'stripe_session_id',
        'zsi_pay_tracking_id', 'zsi_pay_track_id', 'zsi_pay_session_id',
    ];

    /** Another order that already uses one of these payment ids. */
    public static function usedByOther(Order $order, array $paymentIds): ?Order
    {
        $ids = self::clean($paymentIds);

        return $ids === [] ? null : Order::whereIn('transaction_id', $ids)->whereKeyNot($order->getKey())->first();
    }

    /**
     * True only when it is certain that a paid order was paid by a different payment.
     * Gateways send several ids for one payment, so ids are compared by kind:
     * two ids of different kinds say nothing.
     */
    public static function isDifferentPayment(Order $order, array $paymentIds): bool
    {
        $known = self::knownIds($order);
        $new = self::clean($paymentIds);
        if ($known === [] || $new === [] || array_intersect($known, $new) !== []) {
            return false;
        }

        return array_intersect(array_map([self::class, 'kind'], $known), array_map([self::class, 'kind'], $new)) !== [];
    }

    /**
     * A payment arrived for an order that is already paid. The same payment again is ignored,
     * a second one goes on the refund list, and one that cannot be compared (for example
     * paid by ZSI Pay, now a Stripe number, or marked paid by hand) leaves a note, so that a
     * person can check it.
     */
    public static function handlePaymentForPaidOrder(Order $order, array $paymentIds, float $amount, ?string $currency, string $source): void
    {
        $new = self::clean($paymentIds);
        $known = self::knownIds($order);
        if ($new === [] || array_intersect($known, $new) !== []) {
            return;
        }
        $context = ['order_id' => $order->id, 'order_number' => $order->order_number, 'transaction_id' => $new[0], 'source' => $source];

        if (self::isDifferentPayment($order, $new)) {
            if (self::flagExtraPayment($order, $new[0], $amount, $currency, $source)) {
                Log::error('Second payment received for a paid order: refund needed', $context);
            }

            return;
        }

        $details = is_array($order->payment_details) ? $order->payment_details : [];
        $toCheck = (array) ($details['payments_to_check'] ?? []);
        if (array_intersect($toCheck, $new) !== []) {
            return;
        }
        $details['payments_to_check'] = [...$toCheck, $new[0]];
        $order->update(['payment_details' => $details]);
        $order->statusHistories()->create([
            'status' => $order->delivery_status ?: $order->status,
            'description' => "Another payment number ({$new[0]}) arrived for this paid order. Check if the customer paid twice.",
        ]);
        Log::error('Unclear second payment for a paid order: check by hand', $context);
    }

    /**
     * One more payment for a cancelled order that already has money on the refund list.
     * Ids of different kinds can be the same payment, so only a certain second one is added.
     */
    public static function flagAnotherLatePayment(Order $order, array $paymentIds, float $amount, ?string $currency, string $source): void
    {
        $new = self::clean($paymentIds);
        $details = is_array($order->payment_details) ? $order->payment_details : [];
        $needed = (array) ($details['refund_needed'] ?? []);
        $entries = [...(isset($needed['amount']) ? [$needed] : array_values($needed)), ...($details['refund_done'] ?? [])];
        $known = self::clean(array_column($entries, 'transaction_id'));

        if ($new !== [] && array_intersect($known, $new) === []
            && array_intersect(array_map([self::class, 'kind'], $known), array_map([self::class, 'kind'], $new)) !== []) {
            self::flagExtraPayment($order, $new[0], $amount, $currency, $source);
        }
    }

    /**
     * Why this Stripe payment may not pay this order, or null when it may.
     * The payment must have been made for this order in this store, cover the total and not be sent back.
     */
    public static function stripeProblem(object $intent, Order $order): ?string
    {
        $meta = $intent->metadata ?? null;
        $meta = is_object($meta) && method_exists($meta, 'toArray') ? $meta->toArray() : (array) $meta;
        $store = (string) ($meta['tenant_db'] ?? '');
        if ((string) ($meta['order_id'] ?? '') !== (string) $order->id
            || (string) ($meta['order_number'] ?? '') !== (string) $order->order_number
            || ($store !== '' && $store !== TenantDatabaseManager::currentDatabase())) {
            return 'Payment does not belong to this order';
        }

        $expected = max(0, (int) round(((float) $order->total) * 100) - 1);
        $paid = $intent->status === 'succeeded' ? ($intent->amount_received ?? $intent->amount ?? 0) : ($intent->amount ?? 0);
        if ((int) $paid < $expected || strtolower((string) ($intent->currency ?? 'usd')) !== 'usd') {
            return 'Paid amount does not match the order total';
        }

        $charge = $intent->latest_charge ?? null;
        if (is_object($charge) && (!empty($charge->refunded) || (int) ($charge->amount_refunded ?? 0) > 0)) {
            return 'This payment was already sent back';
        }

        return null;
    }

    /** Cancelled, returned or refunded: the customer needs a new order to buy these items. */
    public static function isClosed(Order $order): bool
    {
        $states = [strtolower((string) $order->delivery_status), strtolower((string) $order->status)];

        return array_intersect($states, ['cancelled', 'canceled', 'returned', 'refunded']) !== [];
    }

    /** Tells the shop why an order cannot be paid (contract C17). */
    public static function closedCode(Order $order): string
    {
        return match ($order->payment_status) {
            'paid' => 'already_paid',
            'processing' => 'payment_processing',
            default => 'not_payable',
        };
    }

    /**
     * Put a second payment for an already paid order on the list of money to send back.
     * Returns false when this payment is on the list already or was sent back before.
     */
    public static function flagExtraPayment(Order $order, string $paymentId, float $amount, ?string $currency, string $source): bool
    {
        $details = is_array($order->payment_details) ? $order->payment_details : [];
        $list = $details['refund_needed'] ?? [];
        $list = !is_array($list) || $list === [] ? [] : (isset($list['amount']) ? [$list] : $list);

        if (collect($list)->contains('transaction_id', $paymentId) || OrderRefundService::isSettled($details, $paymentId)) {
            return false;
        }

        $list['extra-' . $paymentId] = [
            'amount' => round($amount, 2),
            'currency' => strtoupper((string) ($currency ?: 'usd')),
            'transaction_id' => $paymentId,
            'reason' => 'second_payment_for_paid_order',
            'source' => $source,
            'flagged_at' => now()->toIso8601String(),
        ];
        $details['refund_needed'] = $list;
        $order->update(['payment_details' => $details]);
        $order->statusHistories()->create([
            'status' => $order->delivery_status ?: $order->status,
            'description' => 'The customer paid a second time ($' . number_format($amount, 2) . '). Send this payment back.',
        ]);

        return true;
    }

    private static function knownIds(Order $order): array
    {
        $details = is_array($order->payment_details) ? $order->payment_details : [];

        return self::clean([$order->transaction_id, ...array_map(fn ($key) => $details[$key] ?? null, self::ID_KEYS)]);
    }

    private static function clean(array $ids): array
    {
        return array_values(array_unique(array_filter(
            array_map(fn ($id) => is_scalar($id) ? trim((string) $id) : '', $ids),
            fn ($id) => $id !== ''
        )));
    }

    /** "pi_123" and "pi_456" are of the same kind; an id without a prefix has no kind that can be compared. */
    private static function kind(string $id): string
    {
        if (preg_match('/^\d{10,}$/', $id)) {
            return 'number'; // ZSI Pay tracking numbers
        }

        return preg_match('/^([a-z]{2,8})_/i', $id, $m) ? strtolower($m[1]) : 'unknown:' . $id;
    }
}
