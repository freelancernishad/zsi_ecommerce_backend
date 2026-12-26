<?php

namespace App\Http\Controllers\Admin\Orders;

use App\Http\Controllers\Controller;
use App\Models\OrderReturn;
use Illuminate\Http\Request;

class AdminReturnController extends Controller
{
    public function index(Request $request)
    {
        $query = OrderReturn::with([
            'order:id,order_number,status,total,subtotal,discount,tax,payment_status,payment_gateway,transaction_id,payment_details',
            'orderItem.product:id,name,slug',
            'user:id,name,email',
        ])->latest();

        if ($request->filled('status') && $request->status !== 'all') {
            $query->where('status', $request->status);
        }

        $returns = $query->paginate(min(max((int) $request->get('per_page', 20), 1), 100));
        $returns->getCollection()->each(function (OrderReturn $return) {
            $order = $return->order;
            $item = $return->orderItem;
            $paid = $order && $item
                && in_array(strtolower((string) $order->payment_status), ['paid', 'partially_refunded'], true);
            $remaining = $paid
                ? max(0.0, round((float) $order->total - (float) ($order->payment_details['refund_amount'] ?? 0), 2))
                : 0.0;
            $return->setAttribute('refund_amount', $paid ? min($this->suggestedRefund($order, $item), $remaining) : 0.0);
            $return->setAttribute('refund_is_automatic', $paid
                && $order->payment_gateway === 'stripe'
                && str_starts_with((string) $order->transaction_id, 'pi_'));
            $order?->makeHidden(['payment_details', 'transaction_id']);
        });

        return response()->json(['status' => 'success', 'data' => $returns]);
    }

    /** What the customer paid for this line: coupon prorated, plus its share of tax. */
    private function suggestedRefund($order, $item): float
    {
        $lineTotal = (float) $item->price * (int) $item->quantity;
        $subtotal = max(0.0, (float) ($order->subtotal ?? 0));
        $discount = max(0.0, (float) ($order->discount ?? 0));
        $linePaid = $subtotal > 0 ? $lineTotal - ($discount * $lineTotal / $subtotal) : $lineTotal;
        $taxableBase = max(0.0, $subtotal - $discount);
        $tax = (float) ($order->tax ?? 0);
        $taxShare = ($taxableBase > 0 && $tax > 0) ? $tax * ($linePaid / $taxableBase) : 0.0;

        return round(max(0.0, $linePaid + $taxShare), 2);
    }

    public function updateStatus(Request $request, $id)
    {
        $validated = $request->validate([
            'status' => 'required|in:pending,approved,rejected,completed',
            'admin_note' => 'nullable|string|max:2000',
            'refund_amount' => 'nullable|numeric|min:0',
        ]);

        $transitions = [
            'pending' => ['approved', 'rejected'],
            'approved' => ['completed', 'rejected'],
            'rejected' => [],
            'completed' => [],
        ];

        $return = OrderReturn::with(['order', 'orderItem'])->findOrFail($id);
        // Serialize return completion per order (refund cap race).
        return \Illuminate\Support\Facades\Cache::lock('order-refund-' . \App\Services\TenantDatabaseManager::currentDatabase() . '-' . (int) $return->order_id, 30)
            ->block(10, fn () => $this->updateStatusLocked($request, $id, $validated));
    }

    private function updateStatusLocked(Request $request, $id, array $validated)
    {
        $transitions = [
            'pending' => ['approved', 'rejected'],
            'approved' => ['completed', 'rejected'],
            'rejected' => [],
            'completed' => [],
        ];
        $return = OrderReturn::with(['order', 'orderItem'])->findOrFail($id);
        $from = strtolower((string) $return->status);
        $to = $validated['status'];
        if ($to !== $from && !in_array($to, $transitions[$from] ?? [], true)) {
            return response()->json([
                'status' => 'error',
                'message' => "Return status cannot move from '{$from}' to '{$to}'.",
            ], 422);
        }

        if ($to === 'completed' && $from !== 'completed') {
            $order = $return->order;
            $item = $return->orderItem;
            $refundAmount = $this->suggestedRefund($order, $item);
            if (isset($validated['refund_amount'])) $refundAmount = round((float) $validated['refund_amount'], 2);
            $alreadyRefunded = (float) ($order->payment_details['refund_amount'] ?? 0);
            $refundAmount = min($refundAmount, max(0.0, round((float) $order->total - $alreadyRefunded, 2)));
            $isPaid = in_array(strtolower((string) $order->payment_status), ['paid', 'partially_refunded'], true);

            // Stripe: real partial refund BEFORE marking completed, with an
            // idempotency key so a retry can never refund twice.
            $stripeRefundId = null;
            if ($isPaid && $refundAmount > 0
                && $order->payment_gateway === 'stripe'
                && str_starts_with((string) $order->transaction_id, 'pi_')) {
                $stripeSecret = \App\Models\SiteSetting::where('key', 'stripe_secret_key')->value('value')
                    ?: config('services.stripe.secret')
                    ?: config('services.stripe.env_secret');
                if (!$stripeSecret) {
                    return response()->json(['status' => 'error', 'message' => 'Stripe secret key is not configured.'], 422);
                }
                try {
                    \Stripe\Stripe::setApiKey($stripeSecret);
                    $refund = \Stripe\Refund::create([
                        'payment_intent' => (string) $order->transaction_id,
                        'amount' => (int) round($refundAmount * 100),
                    ], ['idempotency_key' => 'order-return-' . $return->id]);
                    $stripeRefundId = $refund->id;
                } catch (\Throwable $e) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Stripe refund failed: ' . $e->getMessage(),
                    ], 422);
                }
            }

            \Illuminate\Support\Facades\DB::transaction(function () use ($return, $validated, $refundAmount, $alreadyRefunded, $isPaid, $stripeRefundId) {
                $lockedReturn = OrderReturn::whereKey($return->id)->lockForUpdate()->firstOrFail();
                if (strtolower((string) $lockedReturn->status) === 'completed') {
                    return; // concurrent complete already applied everything
                }
                $order = \App\Models\Order::whereKey($lockedReturn->order_id)->lockForUpdate()->firstOrFail();
                $item = $lockedReturn->orderItem;

                // Restock the returned item exactly once (this transition),
                // only if the order's stock was deducted and not yet restocked.
                if ($order->stock_deducted && $item) {
                    $toRestock = max(0, (int) $item->quantity - (int) ($item->restocked_qty ?? 0));
                    if ($toRestock > 0) {
                        if ($item->variant_id) {
                            \App\Models\ProductVariant::whereKey($item->variant_id)->increment('available_quantity', $toRestock);
                            \App\Models\Product::refreshStockTotals([$item->product_id]);
                        } else {
                            \App\Models\Product::whereKey($item->product_id)->increment('stock_quantity', $toRestock);
                        }
                        $item->update(['restocked_qty' => (int) $item->quantity]);
                    }
                }

                $details = is_array($order->payment_details) ? $order->payment_details : [];
                $orderUpdate = [];
                if ($isPaid && $refundAmount > 0) {
                    if ($stripeRefundId) {
                        $totalRefunded = round($alreadyRefunded + $refundAmount, 2);
                        $details['refund_id'] = $stripeRefundId;
                        $details['refund_amount'] = $totalRefunded;
                        $details['refunded_at'] = now()->toIso8601String();
                        $orderUpdate['payment_status'] = $totalRefunded >= (float) $order->total - 0.01
                            ? 'refunded' : 'partially_refunded';
                    } else {
                        // COD/ZSI/manual: money must go back outside the system;
                        // flag it, never fake a refunded status.
                        $list = $details['refund_needed'] ?? [];
                        if (!is_array($list) || isset($list['amount'])) $list = $list ? [$list] : [];
                        $list[(string) $lockedReturn->id] = [
                            'amount' => $refundAmount, 'currency' => 'USD',
                            'transaction_id' => $order->transaction_id,
                            'reason' => 'return_completed', 'return_id' => $lockedReturn->id,
                            'flagged_at' => now()->toIso8601String(),
                        ];
                        $details['refund_needed'] = $list;
                        $details['refund_amount'] = round($alreadyRefunded + $refundAmount, 2);
                    }
                    $orderUpdate['payment_details'] = $details;
                }

                $lockedReturn->update(collect($validated)->except('refund_amount')->all());

                // All items returned -> order is returned.
                $totalItems = $order->items()->count();
                $completedReturns = OrderReturn::where('order_id', $order->id)
                    ->where('status', 'completed')->count();
                if ($totalItems > 0 && $completedReturns >= $totalItems) {
                    $orderUpdate['status'] = 'returned';
                    $orderUpdate['delivery_status'] = 'returned';
                    $orderUpdate['fulfillment_status'] = 'returned';
                }
                if (!empty($orderUpdate)) {
                    $order->update($orderUpdate);
                }

                $order->statusHistories()->create([
                    'status' => $orderUpdate['delivery_status'] ?? $order->delivery_status,
                    'description' => "Return #{$lockedReturn->id} completed."
                        . ($stripeRefundId ? " Refund {$stripeRefundId} issued." : '')
                        . ((!$stripeRefundId && $isPaid && $refundAmount > 0) ? " Refund of {$refundAmount} flagged for manual payout." : ''),
                ]);
            });
        } else {
            $return->update(collect($validated)->except('refund_amount')->all());
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Return request updated.',
            'data' => $return->fresh()->load(['order:id,order_number', 'user:id,name,email']),
        ]);
    }
}
