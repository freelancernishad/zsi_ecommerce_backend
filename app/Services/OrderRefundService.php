<?php
namespace App\Services;
use App\Models\Order;
class OrderRefundService {
    /** True once the parcel is on its way, delivered or returned: a refund alone must not cancel or restock it. */
    public static function goodsHaveLeft(Order $order): bool {
        return in_array(strtolower((string) ($order->delivery_status ?: $order->status)),
            ['shipped', 'out_for_delivery', 'delivered', 'completed', 'return_requested', 'returned'], true);
    }
    /** Refund remaining paid amount on cancel. Returns [refundId|null, amount, manualFlag bool]. Throws on Stripe failure. */
    public static function refundRemainingOnCancel(Order $order): array {
        $isPaid = in_array(strtolower((string) $order->payment_status), ['paid','partially_refunded'], true);
        if (!$isPaid) return [null, 0.0, false];
        $already = (float) ($order->payment_details['refund_amount'] ?? 0);
        $amount = round(max(0.0, (float) $order->total - $already), 2);
        if ($amount <= 0) return [null, 0.0, false];
        if ($order->payment_gateway === 'stripe' && str_starts_with((string) $order->transaction_id, 'pi_')) {
            $secret = \App\Models\SiteSetting::where('key','stripe_secret_key')->value('value') ?: config('services.stripe.secret') ?: config('services.stripe.env_secret');
            if (!$secret) throw new \DomainException('Stripe secret key is not configured; cannot cancel a paid order without refunding.');
            \Stripe\Stripe::setApiKey($secret);
            $refund = \Stripe\Refund::create(['payment_intent' => (string) $order->transaction_id, 'amount' => (int) round($amount*100)],
                ['idempotency_key' => 'order-cancel-' . $order->id]);
            return [$refund->id, $amount, false];
        }
        return [null, $amount, true]; // manual payout flag
    }
    public static function applyCancelRefund(Order $order, ?string $refundId, float $amount, bool $manual): void {
        if ($amount <= 0) return;
        $details = is_array($order->payment_details) ? $order->payment_details : [];
        if ($refundId) {
            $details['refund_id'] = $refundId;
            $details['refund_amount'] = round((float) ($details['refund_amount'] ?? 0) + $amount, 2);
            $details['refunded_at'] = now()->toIso8601String();
            $order->payment_status = 'refunded';
        } elseif ($manual) {
            $list = $details['refund_needed'] ?? [];
            if (!is_array($list) || isset($list['amount'])) $list = $list ? [$list] : [];
            $list['cancel-' . $order->id] = ['amount'=>$amount,'currency'=>'USD','transaction_id'=>$order->transaction_id,'reason'=>'order_cancelled','flagged_at'=>now()->toIso8601String()];
            $details['refund_needed'] = $list;
            // Count the flagged manual payout as refunded so later
            // refund/return caps cannot pay the same money twice.
            $details['refund_amount'] = round((float) ($details['refund_amount'] ?? 0) + $amount, 2);
        }
        $order->payment_details = $details;
        $order->save();
    }
    /** Move the refund_needed flags to refund_done. Returns false when nothing was flagged. */
    public static function settleManualRefund(Order $order, ?int $adminId): bool {
        $details = is_array($order->payment_details) ? $order->payment_details : [];
        $needed = $details['refund_needed'] ?? null;
        if (!is_array($needed) || !$needed) return false;
        $entries = array_values(isset($needed['amount']) ? [$needed] : $needed);
        $settled = array_map(fn ($e) => $e + ['done_by_admin_id' => $adminId, 'done_at' => now()->toIso8601String()], $entries);
        $details['refund_done'] = array_merge($details['refund_done'] ?? [], $settled);
        unset($details['refund_needed']);
        $order->payment_details = $details;
        // Cancel/return flags are already counted in refund_amount. Money that arrived
        // for an already cancelled order is not, so it leaves payment_status alone.
        $counted = collect($entries)->contains(fn ($e) => in_array($e['reason'] ?? '', ['order_cancelled', 'return_completed'], true));
        if ($counted && in_array(strtolower((string) $order->payment_status), ['paid', 'partially_refunded'], true)) {
            $order->payment_status = (float) ($details['refund_amount'] ?? 0) >= (float) $order->total - 0.01 ? 'refunded' : 'partially_refunded';
        }
        $order->save();
        $order->statusHistories()->create([
            'status' => $order->delivery_status ?: $order->status,
            'description' => 'Refund of $' . number_format((float) collect($entries)->sum('amount'), 2) . ' completed.',
        ]);
        return true;
    }
    /** True when this payment was already sent back by hand, so a repeated webhook must not flag it again. */
    public static function isSettled(array $details, ?string $transactionId): bool {
        return $transactionId && collect($details['refund_done'] ?? [])->contains('transaction_id', $transactionId);
    }
    public static function releaseCouponUsage(Order $order): void {
        try { \App\Models\Coupon\CouponUsage::where('order_id', $order->id)->delete(); } catch (\Throwable $e) {}
    }
}
