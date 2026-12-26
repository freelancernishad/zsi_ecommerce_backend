<?php

namespace App\Http\Controllers\Admin\Orders;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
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
            } elseif ($status === 'refund_needed') {
                // Money that arrived but could not be refunded automatically.
                $query->whereNotNull('payment_details->refund_needed');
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
        $sortBy = in_array($request->get('sort_by'), ['created_at', 'total', 'id', 'status', 'payment_status'], true)
            ? $request->get('sort_by') : 'created_at';
        $sortOrder = strtolower((string) $request->get('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sortBy, $sortOrder);

        $rawPerPage = $request->get('per_page', 8);
        $perPage = is_numeric($rawPerPage) ? max(1, min(100, (int) $rawPerPage)) : 8;
        $orders = $query->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $orders
        ]);
    }

    public function exportCsv(Request $request)
    {
        $query = Order::query()->latest();
        if ($request->filled('status') && $request->status !== 'all') $query->where('status', $request->status);
        if ($request->filled('search')) { $s = $request->search; $query->where(fn ($q) => $q->where('order_number','like',"%{$s}%")->orWhere('shipping_email','like',"%{$s}%")); }
        return response()->stream(function () use ($query) {
            $f = fopen('php://output','w');
            fputcsv($f, ['Order ID','Order Number','Customer','Email','Status','Payment Status','Total','Created At']);
            $query->chunk(500, function ($orders) use ($f) {
                foreach ($orders as $o) fputcsv($f, array_map([\App\Services\HtmlSanitizer::class,'csvCell'],
                    [$o->id,$o->order_number,trim(($o->shipping_first_name??'').' '.($o->shipping_last_name??'')),$o->shipping_email,$o->status,$o->payment_status,$o->total,optional($o->created_at)->format('Y-m-d H:i:s')]));
            });
            fclose($f);
        }, 200, ['Content-Type'=>'text/csv','Content-Disposition'=>'attachment; filename="orders_export_'.date('Y-m-d_H-i').'.csv"']);
    }

    public function supplierQueue(Request $request)
    {
        $orders = Order::with(['items.product', 'items.variant'])
            ->whereNotIn('status', ['cancelled', 'refunded', 'returned', 'shipped', 'out_for_delivery', 'delivered', 'completed'])
            ->where(function ($q) {
                $q->whereIn('payment_status', ['paid', 'partially_refunded'])
                  ->orWhereRaw("LOWER(COALESCE(payment_method,'')) IN ('cod','cash_on_delivery','cash')");
            })
            ->latest()->limit(200)->get();
        $rows = [];
        foreach ($orders as $order) {
            foreach ($order->items as $item) {
                $prod = $item->product;
                if (!$prod) continue;
                $supplier = null; $supplierRef = null; $already = false;
                if ($prod->is_cj_product) { $supplier = 'cj'; $supplierRef = $prod->cj_product_id; $already = !empty($order->cj_order_id); }
                elseif ($prod->is_alibaba_product) { $supplier = 'alibaba'; $supplierRef = $prod->alibaba_product_id; $already = !empty($order->alibaba_order_id); }
                elseif ($prod->is_aliexpress_product) { $supplier = 'aliexpress'; $supplierRef = $prod->aliexpress_product_id; }
                elseif ($prod->is_amazon_product) { $supplier = 'amazon'; $supplierRef = $prod->amazon_asin; }
                elseif ($prod->is_walmart_product) { $supplier = 'walmart'; $supplierRef = $prod->walmart_item_id; }
                if (!$supplier || $already) continue;
                $rows[] = ['order_id'=>$order->id,'order_number'=>$order->order_number,'payment_status'=>$order->payment_status,
                    'status'=>$order->status,'supplier'=>$supplier,'supplier_ref'=>$supplierRef,
                    'product_id'=>$prod->id,'product_name'=>$prod->name,'variant'=>$item->variant?->combination_label,'quantity'=>$item->quantity,
                    'action'=> $supplier === 'cj' ? 'POST /api/admin/cj/orders/' . $order->id . '/fulfill'
                        : ($supplier === 'alibaba' ? 'POST /api/admin/alibaba/orders/create with local_order_id=' . $order->id : 'Order manually from supplier')];
            }
        }
        return response()->json(['status' => 'success', 'data' => $rows]);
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

    /** Tax for the order form before it is saved; with order_id, for an edit of that order. */
    public function taxPreview(Request $request)
    {
        $data = $request->validate([
            'order_id' => 'nullable|integer',
            'items' => 'required|array|max:100',
            'items.*.product_id' => 'nullable|integer',
            'items.*.price' => 'required|numeric|min:0|max:1000000',
            'items.*.quantity' => 'required|integer|min:1|max:' . (int) config('cart.max_quantity', 1000),
            'discount' => 'nullable|numeric|min:0',
            'country' => 'nullable|string|max:80',
            'state' => 'nullable|string|max:80',
            'city' => 'nullable|string|max:120',
            'postalCode' => 'nullable|string|max:20',
            'addressLine1' => 'nullable|string|max:255',
        ]);
        $lines = array_map(fn ($i) => ['product_id' => $i['product_id'] ?? null, 'price' => round((float) $i['price'], 2),
            'quantity' => (int) $i['quantity']], $data['items']);
        $discount = (float) ($data['discount'] ?? 0);
        $service = app(\App\Services\OrderTaxService::class);

        try {
            $quote = !empty($data['order_id'])
                ? $service->requote(Order::with('items')->findOrFail($data['order_id']), $lines, $discount)
                : $service->quote($data, $lines, $discount);
        } catch (\DomainException $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 422);
        }

        return response()->json(['status' => 'success', 'data' => [
            'tax' => $quote['tax'], 'rate' => $quote['rate'], 'source' => $quote['source'],
        ]]);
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
                $order = Order::with('items.product')->whereKey($id)->lockForUpdate()->firstOrFail();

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

                $lines = [];
                foreach ($request->items as $itemData) {
                    if ($item = $order->items->firstWhere('id', (int) $itemData['id'])) {
                        $lines[$item->id] = ['product_id' => $item->product_id, 'variant_id' => $item->variant_id,
                            'name' => $item->product?->name, 'price' => round((float) $itemData['price'], 2),
                            'quantity' => (int) $itemData['quantity']];
                    }
                }
                $newSubtotal = array_sum(array_map(fn ($l) => $l['price'] * $l['quantity'], $lines));
                $shippingCost = (float) $request->get('shipping_cost', $order->shipping_cost);
                $discount = round(min((float) $request->get('discount', $order->discount), $newSubtotal + $shippingCost), 2);
                // Before the items change: the old lines decide whether the tax changes at all.
                $tax = app(\App\Services\OrderTaxService::class)->requote($order, $lines, $discount);
                $total = max(0, round(round($newSubtotal, 2) + $tax['tax'] + $shippingCost + (float) $order->payment_fee - $discount, 2));

                // Money was received for this total, so an edit may not change it.
                $isPaid = in_array(strtolower((string) $order->payment_status), ['paid', 'partially_refunded', 'processing'], true);
                $sameAmounts = count($lines) === $order->items->count()
                    && $order->items->every(fn ($i) => isset($lines[$i->id]) && (int) $i->quantity === $lines[$i->id]['quantity']
                        && abs((float) $i->price - $lines[$i->id]['price']) < 0.005)
                    && abs($shippingCost - (float) $order->shipping_cost) < 0.005
                    && abs($discount - (float) $order->discount) < 0.005;
                if ($isPaid && !$sameAmounts && round(abs($total - (float) $order->total), 2) > 0.01) {
                    throw new \DomainException('This order is already paid. Refund the difference or create a new order for extra items.');
                }

                $keptItemIds = [];
                foreach ($request->items as $itemData) {
                    $item = $order->items->firstWhere('id', (int) $itemData['id']);
                    if (!$item) {
                        throw new \DomainException('One or more items do not belong to this order.');
                    }
                    $addDelta($item, (int) $itemData['quantity'] - (int) $item->quantity);

                    // The price on the form is the selling price. As in store(), discount_price
                    // holds that sale price, not an amount to take off.
                    $sellingPrice = round((float) $itemData['price'], 2);
                    $reg = max($sellingPrice, (float) ($itemData['regular_price'] ?? $item->regular_price ?? 0));
                    $disc = $sellingPrice < $reg ? $sellingPrice : 0;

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
                $subtotal = round((float) $order->items()->sum(DB::raw('quantity * price')), 2);

                $updatePayload = $isPaid && $sameAmounts ? [] : [
                    'subtotal' => $subtotal,
                    'tax' => $tax['tax'],
                    'tax_rate' => $tax['rate'],
                    'tax_details' => $tax['details'],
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
            'courier_name' => 'nullable|string|max:100',
            'tracking_number' => 'nullable|string|max:100',
            'tracking_url' => ['nullable', 'string', 'max:500', 'url:http,https'],
            'shipped_at' => 'nullable|date',
            'manual_payment_note' => 'nullable|string|max:500',
        ]);

        // M22: manually marking an order paid/refunded needs admin or super_admin.
        if ($request->filled('payment_status')
            && in_array(strtolower((string) $request->payment_status), ['paid', 'refunded', 'partially_refunded'], true)
            && !\Illuminate\Support\Facades\Auth::guard('admin')->user()?->hasRole('admin', 'super_admin')) {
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

        if (!empty($validated['status']) && !empty($validated['delivery_status'])
            && strtolower($validated['status']) !== strtolower($validated['delivery_status'])) {
            return response()->json(['status' => 'error', 'message' => 'status and delivery_status must match.'], 422);
        }
        // Cancelling a paid order refunds first (Stripe) or flags manual payout.
        // The transition is validated BEFORE money moves: an invalid cancel
        // (e.g. shipped -> cancelled) must never issue a refund (R2).
        $cancelRefund = [null, 0.0, false];
        $requestedStatus = strtolower((string) ($validated['delivery_status'] ?? $validated['status'] ?? ''));
        if ($requestedStatus === 'cancelled') {
            $existingOrder = Order::findOrFail($id);
            $prev = strtolower((string) ($existingOrder->delivery_status ?: $existingOrder->status));
            if ($prev !== 'cancelled' && !in_array('cancelled', $deliveryTransitions[$prev] ?? [], true)) {
                return response()->json(['status' => 'error',
                    'message' => "Order status cannot move from '{$prev}' to 'cancelled'."], 422);
            }
            if ($prev !== 'cancelled') {
                try { $cancelRefund = \App\Services\OrderRefundService::refundRemainingOnCancel($existingOrder); }
                catch (\Throwable $e) { return response()->json(['status'=>'error','message'=>'Refund failed, order not cancelled: ' . $e->getMessage()], 422); }
            }
        }
        try {
            $order = DB::transaction(function () use ($request, $validated, $id, $deliveryTransitions, $paymentTransitions, $fulfillmentTransitions, $cancelRefund) {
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
                    && !in_array($newPayment, ['paid', 'partially_refunded'], true)
                    // Refunded on the way: the parcel must still be able to arrive.
                    && !($newPayment === 'refunded' && \App\Services\OrderRefundService::goodsHaveLeft($order))) {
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

                if ($newStatus === 'cancelled' && $previousStatus !== 'cancelled') {
                    app(\App\Services\OrderStockService::class)->restockOnce($order);
                    \App\Services\OrderRefundService::applyCancelRefund($order, $cancelRefund[0], $cancelRefund[1], $cancelRefund[2]);
                    \App\Services\OrderRefundService::releaseCouponUsage($order);
                }

                if ($newStatus === 'returned' && $previousStatus !== 'returned') {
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

        if (in_array(strtolower((string) ($order->delivery_status ?: $order->status)), ['shipped','out_for_delivery'], true)) {
            try { app(\App\Services\OrderEmailService::class)->sendOrderShipped($order->fresh()); } catch (\Throwable $e) {}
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
        // Serialize refunds per order: concurrent partial refunds must not
        // both read the same already-refunded amount and over-refund.
        return \Illuminate\Support\Facades\Cache::lock('order-refund-' . \App\Services\TenantDatabaseManager::currentDatabase() . '-' . (int) $id, 30)
            ->block(10, fn () => $this->refundLocked($request, $id));
    }

    private function refundLocked(Request $request, $id)
    {
        $order = Order::with('items')->findOrFail($id);
        $validated = $request->validate([
            'amount' => 'nullable|numeric|min:0.01',
            'reason' => 'nullable|string|max:255',
            'manual' => 'nullable|boolean',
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
        $isStripe = $order->payment_gateway === 'stripe' && str_starts_with($txId, 'pi_');
        $manual = $request->boolean('manual');

        if ($manual && $isStripe) {
            return response()->json(['status' => 'error', 'message' => 'This order was paid through Stripe. Use the normal refund.'], 422);
        }
        if ($manual && $refundAmount < 0.01) {
            return response()->json(['status' => 'error', 'message' => 'Nothing is left to refund on this order.'], 422);
        }

        if ($manual) {
            // The staff member sends the money back by hand; this only records it.
            $refundId = null;
        } elseif ($isStripe) {
            $stripeSecret = \App\Models\SiteSetting::where('key', 'stripe_secret_key')->value('value')
                ?: config('services.stripe.secret')
                ?: config('services.stripe.env_secret');

            if (!$stripeSecret) {
                return response()->json(['status' => 'error', 'message' => 'Stripe secret key is not configured.'], 422);
            }

            \Stripe\Stripe::setApiKey($stripeSecret);
            $refund = \Stripe\Refund::create([
                'payment_intent' => $txId,
                'amount' => (int) round($refundAmount * 100),
            ], ['idempotency_key' => 'order-refund-' . $order->id . '-' . (int) round($totalRefundedBefore = ($alreadyRefunded + $refundAmount) * 100)]);
            $refundId = $refund->id;
        } else {
            return response()->json([
                'status' => 'error',
                'message' => 'Automatic refund is only available for Stripe orders. Send the money back by hand, then record it as a manual refund.',
            ], 422);
        }

        $totalRefunded = round($alreadyRefunded + $refundAmount, 2);
        $isFullRefund = $totalRefunded >= (float) $order->total - 0.01;
        // Goods that already left keep their delivery status and are not put
        // back in stock here: that happens when the order or item is returned.
        $cancelOrder = $isFullRefund && !\App\Services\OrderRefundService::goodsHaveLeft($order);
        $order->update([
            'payment_status' => $isFullRefund ? 'refunded' : 'partially_refunded',
            'status' => $cancelOrder ? 'cancelled' : $order->status,
            'delivery_status' => $cancelOrder ? 'cancelled' : $order->delivery_status,
            'payment_details' => array_merge(is_array($order->payment_details) ? $order->payment_details : [], [
                'refund_id' => $refundId,
                'refund_amount' => $totalRefunded,
                'refund_reason' => $validated['reason'] ?? 'Admin refund',
                'refunded_at' => now()->toIso8601String(),
            ], $manual ? [
                'refund_manual' => true,
                'refund_admin_id' => Auth::guard('admin')->id(),
            ] : []),
        ]);

        if ($cancelOrder) {
            app(\App\Services\OrderStockService::class)->restockOnce($order);
        }
        if ($isFullRefund) {
            \App\Services\OrderRefundService::releaseCouponUsage($order);
        }

        $order->statusHistories()->create([
            'status' => $order->delivery_status ?: $order->status,
            'description' => $manual
                ? 'Refund of $' . number_format($refundAmount, 2) . ' sent back by hand and recorded by ' . (Auth::guard('admin')->user()?->name ?: 'admin') . '.'
                : "Refund of \${$refundAmount} issued ({$refundId}).",
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Refund processed successfully.',
            'data' => $order->fresh(),
        ]);
    }

    /** The admin has sent the flagged money back by hand (Stripe/ZSI Pay dashboard, cash). */
    public function refundDone($id)
    {
        $order = DB::transaction(function () use ($id) {
            $order = Order::whereKey($id)->lockForUpdate()->firstOrFail();

            return \App\Services\OrderRefundService::settleManualRefund($order, Auth::guard('admin')->id()) ? $order : null;
        });

        if (!$order) {
            return response()->json(['status' => 'error', 'message' => 'This order has no refund waiting.'], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Refund marked as done.',
            'data' => $order->fresh(),
        ]);
    }

    public function addStatusHistory(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|string|max:100',
            'location' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:2000',
        ]);

        $order = Order::findOrFail($id);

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
            $isCod = in_array(strtolower((string) $order->payment_method), ['cod', 'cash_on_delivery', 'cash'], true);
            $unpaidAdvance = in_array($mapped, ['shipped', 'out_for_delivery', 'delivered'], true)
                && $mapped !== $previousStatus && !$isCod
                && !in_array(strtolower((string) $order->payment_status), ['paid', 'partially_refunded'], true)
                && !(strtolower((string) $order->payment_status) === 'refunded' && \App\Services\OrderRefundService::goodsHaveLeft($order));
            if (!$unpaidAdvance && ($mapped === $previousStatus || in_array($mapped, $deliveryTransitions[$previousStatus] ?? [], true))) {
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
                if ($mapped === 'cancelled' && $previousStatus !== 'cancelled') {
                    try { $cr = \App\Services\OrderRefundService::refundRemainingOnCancel($order); }
                    catch (\Throwable $e) { return response()->json(['status'=>'error','message'=>'Refund failed, order not cancelled: ' . $e->getMessage()], 422); }
                    $order->update($orderUpdates);
                    app(\App\Services\OrderStockService::class)->restockOnce($order);
                    \App\Services\OrderRefundService::applyCancelRefund($order, $cr[0], $cr[1], $cr[2]);
                    \App\Services\OrderRefundService::releaseCouponUsage($order);
                } else {
                    $order->update($orderUpdates);
                    if ($mapped === 'returned' && $previousStatus !== 'returned') {
                        app(\App\Services\OrderStockService::class)->restockOnce($order);
                    }
                }
                if ($mapped === 'shipped') {
                    try { app(\App\Services\OrderEmailService::class)->sendOrderShipped($order->fresh()); } catch (\Throwable $e) {}
                }
                $statusApplied = true;
            }
        }

        // History is written only after any refund/transition succeeded,
        // so a failed cancel never leaves a misleading 'cancelled' log.
        $history = $order->statusHistories()->create([
            'status' => $request->status,
            'location' => $request->location,
            'description' => $request->description,
        ]);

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
            $taxLines = [];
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
                } else {
                    // A product with options cannot be packed, priced or stocked
                    // correctly without one. A single option needs no choice.
                    $options = \App\Models\ProductVariant::where('product_id', $product->id)
                        ->lockForUpdate()->limit(2)->get();
                    if ($options->count() > 1) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'items' => ["Please choose an option (size, colour) for '{$product->name}'."],
                        ]);
                    }
                    $variant = $options->first();
                }

                // A variant without its own price sells at the product price.
                if ($variant && ((float) $variant->price > 0 || (float) $variant->discount_price > 0)) {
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
                    \App\Models\Product::refreshStockTotals([$product->id]);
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
                $taxLines[] = ['product_id' => $product->id, 'variant_id' => $variant?->id, 'name' => $product->name,
                    'price' => $unitPrice, 'quantity' => $line['quantity']];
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

            $shippingCost = (float) $request->get('shipping_cost', 0);
            $discount     = round(min((float) $request->get('discount', 0), $subtotal + $shippingCost), 2);
            $tax          = app(\App\Services\OrderTaxService::class)->quote([
                'country' => $request->shipping_country,
                'state' => $request->shipping_state,
                'city' => $request->shipping_city,
                'postalCode' => $request->shipping_zip_code,
                'addressLine1' => $request->shipping_street_address,
            ], $taxLines, $discount);
            $total        = max(0, round($subtotal + $tax['tax'] + $shippingCost - $discount, 2));

            $order = Order::create([
                'order_number'            => $orderNumber,
                'user_id'                 => $request->get('user_id'),
                'subtotal'                => $subtotal,
                'tax'                     => $tax['tax'],
                'tax_rate'                => $tax['rate'],
                'tax_details'             => $tax['details'],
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
        } catch (\DomainException $e) {
            DB::rollBack();
            return response()->json(['status' => 'error', 'message' => $e->getMessage(), 'isError' => true], 422);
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
