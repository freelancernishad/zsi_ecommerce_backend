<?php

namespace App\Http\Controllers\Admin\Orders;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Utils\LogAction;

class OrderController extends Controller
{
    public function index(Request $request)
    {
        $query = Order::with(['user', 'items.product.images', 'shippingAddress'])
            ->withCount('items');

        // Filter by user_id
        if ($request->has('user_id')) {
            $query->where('user_id', $request->user_id);
        }

        // Filter by Order Type / Sales Channel (e.g. 'pos', 'online')
        if ($request->has('order_type') && $request->order_type !== 'all') {
            $type = $request->order_type;
            if ($type === 'pos') {
                $query->where('order_type', 'pos');
            } elseif ($type === 'online') {
                $query->where(function($q) {
                    $q->whereNull('order_type')
                      ->orWhere('order_type', '!=', 'pos');
                });
            } else {
                $query->where('order_type', $type);
            }
        }

        // Filter by Status (Combined mapping for delivery_status or general status)
        if ($request->has('status') && $request->status !== 'all') {
            $status = $request->status;
            // Map the tab labels to actual column values
            if (in_array($status, ['pending', 'processing', 'shipped', 'delivered', 'cancelled', 'returned', 'draft'])) {
                if ($status === 'draft') {
                    $query->where('status', 'draft');
                } else {
                    $query->where('delivery_status', $status);
                }
            } elseif ($status === 'in_progress') {
                $query->whereIn('delivery_status', ['pending', 'processing']);
            }
        }

        // Search by Order Number, POS Receipt Number, or Customer Name
        if ($request->has('search')) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                  ->orWhere('pos_receipt_number', 'like', "%{$search}%")
                  ->orWhere('shipping_first_name', 'like', "%{$search}%")
                  ->orWhereHas('user', function($uq) use ($search) {
                      $uq->where('name', 'like', "%{$search}%");
                  });
            });
        }

        // Sorting
        $sortBy = $request->get('sort_by', 'created_at');
        $sortOrder = $request->get('sort_order', 'desc');
        $query->orderBy($sortBy, $sortOrder);

        $rawPerPage = $request->get('per_page', 8);
        $perPage = is_numeric($rawPerPage) ? max(1, min(100, (int) $rawPerPage)) : 8;
        $orders = $query->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $orders
        ]);
    }

    public function stats()
    {
        $stats = [
            'items_ordered' => DB::table('order_items')->sum('quantity'),
            'fulfilled' => Order::where('fulfillment_status', 'fulfilled')->count(),
            'cancelled' => Order::where('delivery_status', 'cancelled')->count(),
            'completed' => Order::where('delivery_status', 'delivered')->count(),
            'returns_loss' => Order::where('delivery_status', 'returned')->sum('total'),
        ];

        return response()->json([
            'status' => 'success',
            'data' => $stats
        ]);
    }

    public function show($id)
    {
        $order = Order::with(['user', 'items.product.images', 'items.variant', 'shippingAddress', 'statusHistories'])->findOrFail($id);
        return response()->json(['status' => 'success', 'data' => $order]);
    }

    public function update(Request $request, $id)
    {
        $request->validate([
            'items' => 'required|array',
            'items.*.id' => 'required|exists:order_items,id',
            'items.*.quantity' => 'required|integer|min:1|max:' . (int) config('cart.max_quantity', 1000),
            'items.*.price' => 'required|numeric|min:0',
            'items.*.regular_price' => 'nullable|numeric|min:0',
            'items.*.discount_price' => 'nullable|numeric|min:0',
            'shipping_cost' => 'nullable|numeric|min:0',
            'discount' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:2000',
        ]);

        try {
            $order = DB::transaction(function () use ($request, $id) {
                $order = Order::with('items')->whereKey($id)->lockForUpdate()->firstOrFail();

                $state = strtolower((string) ($order->delivery_status ?: $order->status));
                if (in_array($state, ['cancelled', 'refunded'], true)
                    || strtolower((string) $order->payment_status) === 'refunded') {
                    throw new \DomainException('A cancelled or refunded order cannot be edited.');
                }

                // M10: net stock delta per variant/product, applied only when
                // this order's stock was actually deducted and not restocked.
                $adjustStock = $order->stock_deducted && !$order->restocked_at;
                $deltas = []; // key "v:{variant_id}" or "p:{product_id}" => [variantId, productId, delta]
                $addDelta = function ($item, int $delta) use (&$deltas) {
                    if ($delta === 0) {
                        return;
                    }
                    $key = $item->variant_id ? 'v:' . $item->variant_id : 'p:' . $item->product_id;
                    if (!isset($deltas[$key])) {
                        $deltas[$key] = [$item->variant_id ? (int) $item->variant_id : null, (int) $item->product_id, 0];
                    }
                    $deltas[$key][2] += $delta;
                };

                $keptItemIds = [];
                foreach ($request->items as $itemData) {
                    $item = $order->items->firstWhere('id', (int) $itemData['id']);
                    if (!$item) {
                        throw new \DomainException('One or more items do not belong to this order.');
                    }
                    $addDelta($item, (int) $itemData['quantity'] - (int) $item->quantity);

                    $reg = $itemData['regular_price'] ?? $item->regular_price ?? $itemData['price'];
                    $disc = $itemData['discount_price'] ?? $item->discount_price ?? 0;
                    $sellingPrice = max(0, $reg - $disc);

                    $item->update([
                        'quantity' => $itemData['quantity'],
                        'price' => $sellingPrice,
                        'regular_price' => $reg,
                        'discount_price' => $disc,
                    ]);
                    $keptItemIds[] = $item->id;
                }

                // Removed items give their full quantity back.
                foreach ($order->items as $existingItem) {
                    if (!in_array($existingItem->id, $keptItemIds, true)) {
                        $addDelta($existingItem, -(int) $existingItem->quantity);
                    }
                }
                $order->items()->whereNotIn('id', $keptItemIds)->delete();

                if ($adjustStock) {
                    $stock = app(\App\Services\OrderStockService::class);
                    foreach ($deltas as [$variantId, $productId, $delta]) {
                        $stock->applyDelta($variantId, $productId, $delta);
                    }
                }

                // Recalculate Subtotal based on the updated items
                $subtotal = $order->items()->sum(DB::raw('quantity * price'));

                $taxRate = 0;
                if ($order->shipping_state && $order->shipping_country) {
                    $taxRecord = DB::table('taxes')
                        ->where('country', $order->shipping_country)
                        ->where('state', $order->shipping_state)
                        ->first();
                    if ($taxRecord) {
                        $taxRate = $taxRecord->tax_rate;
                    }
                }

                $shippingCost = (float) $request->get('shipping_cost', $order->shipping_cost);
                $discount = min((float) $request->get('discount', $order->discount), $subtotal + $shippingCost);
                $taxAmount = round((max(0, $subtotal - min($discount, $subtotal)) * $taxRate) / 100, 2);
                $total = max(0, round($subtotal + $taxAmount + $shippingCost - $discount, 2));

                $updatePayload = [
                    'subtotal' => $subtotal,
                    'tax' => $taxAmount,
                    'shipping_cost' => $shippingCost,
                    'discount' => $discount,
                    'total' => $total,
                ];
                if ($request->exists('notes')) {
                    $updatePayload['notes'] = $request->get('notes');
                }
                $order->update($updatePayload);

                return $order;
            });

            return response()->json([
                'status' => 'success',
                'message' => 'Order updated and recalculated successfully',
                'data' => $order->load('items')
            ]);
        } catch (\DomainException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage()
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update order: ' . $e->getMessage()
            ], 500);
        }
    }

    public function updateStatus(Request $request, $id)
    {
        $validated = $request->validate([
            'payment_status' => 'nullable|string|in:unpaid,pending,processing,paid,failed,cancelled,refunded,partially_refunded',
            'fulfillment_status' => 'nullable|string|in:unfulfilled,partial,fulfilled,returned,cancelled',
            'delivery_status' => 'nullable|string|in:pending,processing,confirmed,shipped,out_for_delivery,delivered,completed,cancelled,return_requested,returned,refunded',
            'status' => 'nullable|string|in:pending,processing,confirmed,shipped,out_for_delivery,delivered,completed,cancelled,return_requested,returned,refunded',
            'courier_name' => 'nullable|string',
            'tracking_number' => 'nullable|string',
            'tracking_url' => 'nullable|string',
            'shipped_at' => 'nullable|date',
            'manual_payment_note' => 'nullable|string|max:500',
        ]);

        // M22: manually marking an order paid/refunded needs admin or super_admin.
        if ($request->filled('payment_status')
            && in_array(strtolower((string) $request->payment_status), ['paid', 'refunded', 'partially_refunded'], true)
            && !in_array(optional(\Illuminate\Support\Facades\Auth::guard('admin')->user())->role ?? 'super_admin', ['admin', 'super_admin'], true)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Your role does not allow changing payment status.',
            ], 403);
        }

        // M8: allowed delivery/status transitions. Cancelled/refunded are
        // terminal — a cancelled order can never come back (kills H4 loop).
        $deliveryTransitions = [
            'pending' => ['processing', 'confirmed', 'cancelled'],
            'processing' => ['confirmed', 'shipped', 'cancelled'],
            'confirmed' => ['processing', 'shipped', 'cancelled'],
            'shipped' => ['out_for_delivery', 'delivered', 'returned'],
            'out_for_delivery' => ['delivered', 'shipped', 'returned'],
            'delivered' => ['completed', 'return_requested', 'returned'],
            'completed' => ['return_requested', 'returned'],
            'return_requested' => ['returned', 'delivered'],
            'returned' => ['refunded'],
            'cancelled' => [],
            'refunded' => [],
            'draft' => ['pending', 'cancelled'],
        ];
        $paymentTransitions = [
            'unpaid' => ['pending', 'processing', 'paid', 'failed', 'cancelled'],
            'pending' => ['processing', 'paid', 'failed', 'cancelled'],
            'processing' => ['paid', 'failed'],
            'paid' => [], // refund only via refund endpoint
            'failed' => ['pending', 'paid'],
            'cancelled' => [],
            'partially_refunded' => [],
            'refunded' => [],
        ];
        $fulfillmentTransitions = [
            'unfulfilled' => ['partial', 'fulfilled', 'cancelled'],
            'partial' => ['fulfilled', 'returned', 'cancelled'],
            'fulfilled' => ['returned'],
            'returned' => [],
            'cancelled' => [],
        ];

        try {
            $order = DB::transaction(function () use ($request, $validated, $id, $deliveryTransitions, $paymentTransitions, $fulfillmentTransitions) {
                $order = Order::whereKey($id)->lockForUpdate()->firstOrFail();

                $updateData = $request->only([
                    'payment_status', 'fulfillment_status', 'delivery_status', 'status',
                    'courier_name', 'tracking_number', 'tracking_url', 'shipped_at'
                ]);
                if ($request->has('status') && !$request->has('delivery_status')) {
                    $updateData['delivery_status'] = $request->status;
                } elseif ($request->has('delivery_status') && !$request->has('status')) {
                    $updateData['status'] = $request->delivery_status;
                }

                $previousStatus = strtolower((string) ($order->delivery_status ?: $order->status ?: 'pending'));
                $newStatus = strtolower((string) ($updateData['delivery_status'] ?? $previousStatus));
                $previousPayment = strtolower((string) ($order->payment_status ?: 'pending'));
                $newPayment = strtolower((string) ($updateData['payment_status'] ?? $previousPayment));
                $previousFulfillment = strtolower((string) ($order->fulfillment_status ?: 'unfulfilled'));
                $newFulfillment = strtolower((string) ($updateData['fulfillment_status'] ?? $previousFulfillment));
                $isCod = in_array(strtolower((string) $order->payment_method), ['cod', 'cash_on_delivery', 'cash'], true);

                if ($newStatus !== $previousStatus
                    && !in_array($newStatus, $deliveryTransitions[$previousStatus] ?? [], true)) {
                    throw new \DomainException("Order status cannot move from '{$previousStatus}' to '{$newStatus}'.");
                }
                if ($newPayment !== $previousPayment) {
                    if (in_array($newPayment, ['refunded', 'partially_refunded'], true)) {
                        throw new \DomainException('Use the refund action to refund an order; payment status cannot be set to refunded directly.');
                    }
                    if (!in_array($newPayment, $paymentTransitions[$previousPayment] ?? [], true)) {
                        throw new \DomainException("Payment status cannot move from '{$previousPayment}' to '{$newPayment}'.");
                    }
                }
                // Cancelling forces fulfillment cancelled regardless of payload.
                if ($newStatus === 'cancelled' && $previousStatus !== 'cancelled') {
                    $updateData['fulfillment_status'] = 'cancelled';
                    $newFulfillment = 'cancelled';
                } elseif ($newFulfillment !== $previousFulfillment
                    && !in_array($newFulfillment, $fulfillmentTransitions[$previousFulfillment] ?? [], true)) {
                    throw new \DomainException("Fulfillment status cannot move from '{$previousFulfillment}' to '{$newFulfillment}'.");
                }

                // Unpaid gateway orders cannot ship/deliver. COD and
                // manual-paid (same request) are exempt.
                if (in_array($newStatus, ['shipped', 'out_for_delivery', 'delivered', 'completed'], true)
                    && $newStatus !== $previousStatus
                    && !$isCod
                    && !in_array($newPayment, ['paid', 'partially_refunded'], true)) {
                    throw new \DomainException('This order is not paid yet. Mark it paid (with a note) before shipping or delivering.');
                }

                if ($newStatus === 'shipped' && !$order->shipped_at) {
                    $updateData['shipped_at'] = now();
                }

                // M8/H4: manual paid deducts stock exactly once (conditional);
                // COD orders were already deducted at checkout, flag stops double.
                $manualPaid = $newPayment === 'paid' && $previousPayment !== 'paid';
                if ($manualPaid) {
                    $details = is_array($order->payment_details) ? $order->payment_details : [];
                    $details['manual_paid'] = [
                        'by_user_id' => optional(auth('admin')->user())->id,
                        'by_name' => optional(auth('admin')->user())->name,
                        'note' => $validated['manual_payment_note'] ?? null,
                        'previous_payment_status' => $previousPayment,
                        'payment_method' => $order->payment_method,
                        'marked_at' => now()->toIso8601String(),
                    ];
                    $updateData['payment_details'] = $details;
                }

                $order->update($updateData);

                if ($manualPaid) {
                    app(\App\Services\OrderStockService::class)->deductOnce($order, conditional: true);
                }

                // H4: cancel restocks exactly once, only if deducted.
                if ($newStatus === 'cancelled' && $previousStatus !== 'cancelled') {
                    app(\App\Services\OrderStockService::class)->restockOnce($order);
                }

                if ($manualPaid || $newStatus !== $previousStatus) {
                    $order->statusHistories()->create([
                        'status' => $newStatus,
                        'description' => $manualPaid
                            ? 'Marked as paid manually by admin' . (!empty($validated['manual_payment_note']) ? ': ' . $validated['manual_payment_note'] : '.')
                            : "Order status updated to {$newStatus} by admin.",
                    ]);
                }

                return $order;
            });
        } catch (\DomainException $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
        }

        if ($request->has('delivery_status') || $request->has('status') || $request->has('payment_status')) {
            LogAction::record($order->user_id, 'order_status_updated', "Order #{$order->order_number} status updated", [
                'order_id' => $order->id,
                'status' => $order->status,
                'delivery_status' => $order->delivery_status,
                'payment_status' => $order->payment_status,
                'manual_payment_note' => $validated['manual_payment_note'] ?? null,
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => "Order status/tracking updated successfully",
            'data' => $order->fresh()
        ]);
    }

    /**
     * Issue a full or partial Stripe refund for an order (#12).
     */
    public function refund(Request $request, $id)
    {
        $order = Order::with('items')->findOrFail($id);
        $validated = $request->validate([
            'amount' => 'nullable|numeric|min:0.01',
            'reason' => 'nullable|string|max:255',
        ]);

        if (!in_array(strtolower((string) $order->payment_status), ['paid', 'partially_refunded'], true)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only paid orders can be refunded.',
            ], 422);
        }

        $alreadyRefunded = (float) ($order->payment_details['refund_amount'] ?? 0);
        $maxRefundable = round((float) $order->total - $alreadyRefunded, 2);
        $refundAmount = isset($validated['amount']) ? (float) $validated['amount'] : $maxRefundable;

        if ($refundAmount > $maxRefundable + 0.01) {
            return response()->json([
                'status' => 'error',
                'message' => "Refund exceeds refundable amount ({$maxRefundable}).",
            ], 422);
        }

        $txId = (string) ($order->transaction_id ?? '');

        if ($order->payment_gateway === 'stripe' && str_starts_with($txId, 'pi_')) {
            $stripeSecret = \App\Models\SiteSetting::where('key', 'stripe_secret_key')->value('value')
                ?: config('services.stripe.secret')
                ?: env('STRIPE_SECRET');

            if (!$stripeSecret) {
                return response()->json(['status' => 'error', 'message' => 'Stripe secret key is not configured.'], 422);
            }

            \Stripe\Stripe::setApiKey($stripeSecret);
            $refund = \Stripe\Refund::create([
                'payment_intent' => $txId,
                'amount' => (int) round($refundAmount * 100),
            ]);
            $refundId = $refund->id;
        } else {
            return response()->json([
                'status' => 'error',
                'message' => 'Automatic refund is only available for Stripe orders. Refund manually via the gateway, then update the order.',
            ], 422);
        }

        $totalRefunded = round($alreadyRefunded + $refundAmount, 2);
        $isFullRefund = $totalRefunded >= (float) $order->total - 0.01;
        $order->update([
            'payment_status' => $isFullRefund ? 'refunded' : 'partially_refunded',
            'status' => $isFullRefund ? 'cancelled' : $order->status,
            'delivery_status' => $isFullRefund ? 'cancelled' : $order->delivery_status,
            'payment_details' => array_merge(is_array($order->payment_details) ? $order->payment_details : [], [
                'refund_id' => $refundId,
                'refund_amount' => $totalRefunded,
                'refund_reason' => $validated['reason'] ?? 'Admin refund',
                'refunded_at' => now()->toIso8601String(),
            ]),
        ]);

        if ($isFullRefund) {
            // H4: restock exactly once, only if stock was deducted.
            app(\App\Services\OrderStockService::class)->restockOnce($order);
        }

        $order->statusHistories()->create([
            'status' => $isFullRefund ? 'cancelled' : $order->status,
            'description' => "Refund of \${$refundAmount} issued ({$refundId}).",
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Refund processed successfully.',
            'data' => $order->fresh(),
        ]);
    }

    public function addStatusHistory(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|string',
            'location' => 'nullable|string',
            'description' => 'nullable|string',
        ]);

        $order = Order::findOrFail($id);

        $history = $order->statusHistories()->create([
            'status' => $request->status,
            'location' => $request->location,
            'description' => $request->description,
        ]);

        // M9: exact timeline-label mapping. Free text never advances status
        // by substring ("undelivered" must not become "delivered").
        $label = trim(preg_replace('/[^a-z ]+/', ' ', strtolower((string) $request->status)));
        $label = trim(preg_replace('/\s+/', ' ', $label));

        $timelineMap = [
            'confirmed' => 'processing',
            'order processed' => 'processing',
            'processing' => 'processing',
            'packaging' => 'processing',
            'packed' => 'processing',
            'quality check' => 'processing',
            'ready for dispatch' => 'processing',
            'dispatched' => 'shipped',
            'handed over' => 'shipped',
            'sorting center' => 'shipped',
            'in transit' => 'shipped',
            'delivery hub' => 'shipped',
            'shipped' => 'shipped',
            'out for delivery' => 'out_for_delivery',
            'successfully delivered' => 'delivered',
            'delivered' => 'delivered',
            'returned to origin' => 'returned',
            'returned' => 'returned',
            'cancelled' => 'cancelled',
            'canceled' => 'cancelled',
            'cancelled by customer' => 'cancelled',
            'canceled by customer' => 'cancelled',
        ];
        // Negative / informational labels: log only, never advance.
        $logOnly = ['undelivered', 'not delivered', 'delivery failed', 'failed attempt', 'delayed', 'attempt failed'];

        $mapped = in_array($label, $logOnly, true) ? null : ($timelineMap[$label] ?? null);
        $statusApplied = false;

        if ($mapped !== null) {
            $deliveryTransitions = [
                'pending' => ['processing', 'confirmed', 'cancelled'],
                'processing' => ['confirmed', 'shipped', 'cancelled'],
                'confirmed' => ['processing', 'shipped', 'cancelled'],
                'shipped' => ['out_for_delivery', 'delivered', 'returned'],
                'out_for_delivery' => ['delivered', 'shipped', 'returned'],
                'delivered' => ['completed', 'return_requested', 'returned'],
                'completed' => ['return_requested', 'returned'],
                'return_requested' => ['returned', 'delivered'],
                'returned' => ['refunded'],
                'cancelled' => [],
                'refunded' => [],
                'draft' => ['pending', 'cancelled'],
            ];
            $previousStatus = strtolower((string) ($order->delivery_status ?: $order->status ?: 'pending'));
            if ($mapped === $previousStatus || in_array($mapped, $deliveryTransitions[$previousStatus] ?? [], true)) {
                $orderUpdates = ['status' => $mapped, 'delivery_status' => $mapped];
                if ($mapped === 'delivered') {
                    $orderUpdates['fulfillment_status'] = 'fulfilled';
                }
                if ($mapped === 'shipped' && !$order->shipped_at) {
                    $orderUpdates['shipped_at'] = now();
                }
                if ($mapped === 'cancelled') {
                    $orderUpdates['fulfillment_status'] = 'cancelled';
                }
                $order->update($orderUpdates);
                if ($mapped === 'cancelled' && $previousStatus !== 'cancelled') {
                    app(\App\Services\OrderStockService::class)->restockOnce($order);
                }
                $statusApplied = true;
            }
        }

        LogAction::record($order->user_id, 'order_history_added', "New tracking log added for Order #{$order->order_number}: {$request->status}", ['order_id' => $order->id, 'status' => $request->status]);

        return response()->json([
            'status' => 'success',
            'message' => "Order tracking log added successfully",
            'data' => $history,
            'status_applied' => $statusApplied,
            'order_status' => $order->fresh()->delivery_status,
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'items'                   => 'required|array|min:1|max:100',
            'items.*.product_id'      => 'required|exists:products,id',
            'items.*.variant_id'      => 'nullable|exists:product_variants,id',
            'items.*.quantity'        => 'required|integer|min:1|max:' . (int) config('cart.max_quantity', 1000),
            // Accepted for backward compatibility with the admin UI, but
            // ignored: unit price always comes from the server. Use the
            // order-level 'discount' field for a special admin discount.
            'items.*.price'           => 'nullable|numeric|min:0',
            'shipping_first_name'     => 'required|string',
            'shipping_last_name'      => 'required|string',
            'shipping_email'          => 'required|email',
            'shipping_phone'          => 'nullable|string',
            'shipping_street_address' => 'required|string',
            'shipping_city'           => 'required|string',
            'shipping_state'          => 'nullable|string',
            'shipping_zip_code'       => 'nullable|string',
            'shipping_country'        => 'required|string',
            'payment_method'          => 'nullable|string',
            'payment_method_name'     => 'nullable|string',
            'shipping_cost'           => 'nullable|numeric|min:0',
            'discount'                => 'nullable|numeric|min:0',
            'notes'                   => 'nullable|string|max:2000',
        ]);

        DB::beginTransaction();
        try {
            // Resolve server prices, validate variants and deduct stock.
            // Duplicate lines are aggregated first so stock and the
            // quantity cap (L5) are checked against the total, not
            // line by line.
            $aggregated = [];
            foreach ($request->items as $item) {
                $key = (int) $item['product_id'] . '|' . (isset($item['variant_id']) && $item['variant_id'] !== null ? (int) $item['variant_id'] : '');
                if (!isset($aggregated[$key])) {
                    $aggregated[$key] = [
                        'product_id' => (int) $item['product_id'],
                        'variant_id' => isset($item['variant_id']) && $item['variant_id'] !== null ? (int) $item['variant_id'] : null,
                        'quantity' => 0,
                    ];
                }
                $aggregated[$key]['quantity'] += (int) $item['quantity'];
            }

            $maxQuantity = (int) config('cart.max_quantity', 1000);
            $resolvedItems = [];
            $subtotal = 0.0;
            foreach ($aggregated as $line) {
                if ($line['quantity'] > $maxQuantity) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'items' => ["Quantity per item cannot exceed {$maxQuantity}."],
                    ]);
                }

                $product = \App\Models\Product::lockForUpdate()->findOrFail($line['product_id']);
                $variant = null;

                if ($line['variant_id'] !== null) {
                    $variant = \App\Models\ProductVariant::lockForUpdate()->find($line['variant_id']);
                    if (!$variant || (int) $variant->product_id !== (int) $product->id) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'items' => ['Selected variant does not belong to this product.'],
                        ]);
                    }
                }

                if ($variant) {
                    $regularPrice = (float) ($variant->price ?? 0);
                    $unitPrice = (float) ($variant->discount_price ?? 0) > 0
                        ? (float) $variant->discount_price
                        : $regularPrice;
                } else {
                    $regularPrice = (float) ($product->price ?? 0);
                    $unitPrice = (float) ($product->sale_price ?? 0) > 0
                        ? (float) $product->sale_price
                        : $regularPrice;
                }

                // Deduct exactly like checkout / OrderStockService: conditional
                // when stock is finite, unconditional for continue-selling.
                // stock_deducted=true below and restockOnce() restocks every
                // line, so skipping the decrement here would inflate stock
                // on cancel.
                if ($variant) {
                    if ($product->continue_selling) {
                        \App\Models\ProductVariant::where('id', $variant->id)
                            ->decrement('available_quantity', $line['quantity']);
                    } else {
                        $updated = \App\Models\ProductVariant::where('id', $variant->id)
                            ->where('available_quantity', '>=', $line['quantity'])
                            ->decrement('available_quantity', $line['quantity']);
                        if (!$updated) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'items' => ["Insufficient stock for product '{$product->name}'."],
                            ]);
                        }
                    }
                } else {
                    if ($product->continue_selling) {
                        \App\Models\Product::where('id', $product->id)
                            ->decrement('stock_quantity', $line['quantity']);
                    } else {
                        $updated = \App\Models\Product::where('id', $product->id)
                            ->where('stock_quantity', '>=', $line['quantity'])
                            ->decrement('stock_quantity', $line['quantity']);
                        if (!$updated) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'items' => ["Insufficient stock for product '{$product->name}'."],
                            ]);
                        }
                    }
                }

                $subtotal += $unitPrice * $line['quantity'];
                $resolvedItems[] = [
                    'product_id' => $product->id,
                    'variant_id' => $variant?->id,
                    'quantity' => $line['quantity'],
                    'price' => $unitPrice,
                    'regular_price' => $regularPrice > 0 ? $regularPrice : $unitPrice,
                    'discount_price' => $unitPrice < $regularPrice ? $unitPrice : 0,
                ];
            }

            $subtotal = round($subtotal, 2);
            if (!is_finite($subtotal) || $subtotal > (float) config('cart.max_total', 100000000)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'items' => ['Order total exceeds the maximum allowed amount.'],
                ]);
            }

            // Generate unique order number
            do {
                $orderNumber = 'ORD-' . strtoupper(substr(md5(uniqid()), 0, 7));
            } while (Order::where('order_number', $orderNumber)->exists());

            // Auto-calculate tax if state & country provided
            $taxRate = 0;
            if ($request->shipping_state && $request->shipping_country) {
                $taxRecord = DB::table('taxes')
                    ->where('country', $request->shipping_country)
                    ->where('state', $request->shipping_state)
                    ->first();
                if ($taxRecord) $taxRate = $taxRecord->tax_rate;
            }

            $shippingCost = (float) $request->get('shipping_cost', 0);
            $discount     = min((float) $request->get('discount', 0), $subtotal + $shippingCost);
            $taxAmount    = round((max(0, $subtotal - min($discount, $subtotal)) * $taxRate) / 100, 2);
            $total        = max(0, round($subtotal + $taxAmount + $shippingCost - $discount, 2));

            $order = Order::create([
                'order_number'            => $orderNumber,
                'user_id'                 => $request->get('user_id'),
                'subtotal'                => $subtotal,
                'tax'                     => $taxAmount,
                'shipping_cost'           => $shippingCost,
                'discount'                => $discount,
                'total'                   => $total,
                // Stock was deducted above; restock logic keys off these
                // flags so cancel/refund restocks exactly once.
                'stock_deducted'          => true,
                'restocked_at'            => null,
                'notes'                   => $request->get('notes'),
                'status'                  => 'pending',
                'delivery_status'         => 'pending',
                'fulfillment_status'      => 'unfulfilled',
                'payment_status'          => 'pending',
                'payment_method'          => $request->get('payment_method', 'manual'),
                'payment_method_name'     => $request->get('payment_method_name', 'Manual'),
                'shipping_first_name'     => $request->shipping_first_name,
                'shipping_last_name'      => $request->shipping_last_name,
                'shipping_email'          => $request->shipping_email,
                'shipping_phone'          => $request->shipping_phone,
                'shipping_street_address' => $request->shipping_street_address,
                'shipping_city'           => $request->shipping_city,
                'shipping_state'          => $request->shipping_state,
                'shipping_zip_code'       => $request->shipping_zip_code,
                'shipping_country'        => $request->shipping_country,
            ]);

            foreach ($resolvedItems as $resolved) {
                $order->items()->create($resolved);
            }

            LogAction::record($order->user_id, 'order_placed', "A new order #{$order->order_number} has been placed", ['order_id' => $order->id, 'total' => $order->total]);

            DB::commit();
            return response()->json([
                'status'  => 'success',
                'message' => 'Order created successfully',
                'data'    => $order->load(['items.product', 'items.variant']),
                'isError' => false,
            ], 201);

        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'status'  => 'error',
                'message' => 'Failed to create order: ' . $e->getMessage(),
                'isError' => true,
            ], 500);
        }
    }
}
