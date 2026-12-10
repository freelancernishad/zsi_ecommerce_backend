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

        $perPage = $request->get('per_page', 8);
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
        $order = Order::with('items')->findOrFail($id);

        $request->validate([
            'items' => 'required|array',
            'items.*.id' => 'required|exists:order_items,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.price' => 'required|numeric|min:0',
            'items.*.regular_price' => 'nullable|numeric|min:0',
            'items.*.discount_price' => 'nullable|numeric|min:0',
            'shipping_cost' => 'nullable|numeric|min:0',
            'discount' => 'nullable|numeric|min:0',
        ]);

        DB::beginTransaction();
        try {
            // Update items
            foreach ($request->items as $itemData) {
                $item = $order->items()->find($itemData['id']);
                if ($item) {
                    $reg = $itemData['regular_price'] ?? $item->regular_price ?? $itemData['price'];
                    $disc = $itemData['discount_price'] ?? $item->discount_price ?? 0;
                    $sellingPrice = max(0, $reg - $disc);

                    $item->update([
                        'quantity' => $itemData['quantity'],
                        'price' => $sellingPrice,
                        'regular_price' => $reg,
                        'discount_price' => $disc,
                    ]);
                }
            }

            // Recalculate Subtotal based on the updated items
            $subtotal = $order->items()->sum(DB::raw('quantity * price'));

            // Get Tax Rate for the order's state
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

            $taxAmount = ($subtotal * $taxRate) / 100;
            $shippingCost = $request->get('shipping_cost', $order->shipping_cost);
            $discount = $request->get('discount', $order->discount);
            $total = $subtotal + $taxAmount + $shippingCost - $discount;

            // Update Order Totals
            $order->update([
                'subtotal' => $subtotal,
                'tax' => $taxAmount,
                'shipping_cost' => $shippingCost,
                'discount' => $discount,
                'total' => $total,
            ]);

            DB::commit();
            return response()->json([
                'status' => 'success',
                'message' => 'Order updated and recalculated successfully',
                'data' => $order->load('items')
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update order: ' . $e->getMessage()
            ], 500);
        }
    }

    public function updateStatus(Request $request, $id)
    {
        $request->validate([
            'payment_status' => 'nullable|string',
            'fulfillment_status' => 'nullable|string',
            'delivery_status' => 'nullable|string',
            'status' => 'nullable|string',
            'courier_name' => 'nullable|string',
            'tracking_number' => 'nullable|string',
            'tracking_url' => 'nullable|string',
            'shipped_at' => 'nullable|date',
        ]);

        $order = Order::findOrFail($id);
        
        $updateData = $request->only([
            'payment_status', 'fulfillment_status', 'delivery_status', 'status',
            'courier_name', 'tracking_number', 'tracking_url', 'shipped_at'
        ]);

        if ($request->has('status') && !$request->has('delivery_status')) {
            $updateData['delivery_status'] = $request->status;
        } elseif ($request->has('delivery_status') && !$request->has('status')) {
            $updateData['status'] = $request->delivery_status;
        }

        $previousStatus = strtolower((string) ($order->delivery_status ?: $order->status));

        // Auto-set shipped_at if delivery_status is 'shipped' and not already set
        if (($request->delivery_status === 'shipped' || $request->status === 'shipped') && !$order->shipped_at) {
            $updateData['shipped_at'] = now();
        }

        $order->update($updateData);

        $newStatus = strtolower((string) ($updateData['delivery_status'] ?? $updateData['status'] ?? $previousStatus));
        // Restore inventory when an order is cancelled for the first time (#12)
        if ($newStatus === 'cancelled' && $previousStatus !== 'cancelled' && in_array(strtolower((string) $order->payment_status), ['paid', 'processing'], true)) {
            $order->loadMissing('items');
            foreach ($order->items as $item) {
                if ($item->variant_id) {
                    \App\Models\ProductVariant::where('id', $item->variant_id)->increment('available_quantity', (int) $item->quantity);
                } else {
                    \App\Models\Product::where('id', $item->product_id)->increment('stock_quantity', (int) $item->quantity);
                }
            }
        }

        if ($request->has('delivery_status') || $request->has('status')) {
            $newStatus = $request->delivery_status ?? $request->status;
            LogAction::record($order->user_id, 'order_status_updated', "Order #{$order->order_number} status updated to {$newStatus}", ['order_id' => $order->id, 'new_status' => $newStatus]);
        }

        return response()->json([
            'status' => 'success', 
            'message' => "Order status/tracking updated successfully",
            'data' => $order
        ]);
    }

    /**
     * Update an existing order's items, shipping, discount, or totals (#23).
     */
    public function update(Request $request, $id)
    {
        $order = Order::with('items')->findOrFail($id);

        $validated = $request->validate([
            'shipping_cost' => 'nullable|numeric|min:0',
            'discount' => 'nullable|numeric|min:0',
            'tax' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:2000',
            'items' => 'nullable|array',
            'items.*.product_id' => 'required_with:items|integer|exists:products,id',
            'items.*.variant_id' => 'nullable|integer',
            'items.*.quantity' => 'required_with:items|integer|min:1',
            'items.*.price' => 'required_with:items|numeric|min:0',
        ]);

        $subtotal = (float) $order->subtotal;
        if (isset($validated['items'])) {
            $subtotal = 0.0;
            $order->items()->delete();
            foreach ($validated['items'] as $itemData) {
                $qty = (int) $itemData['quantity'];
                $price = (float) $itemData['price'];
                $subtotal += ($qty * $price);
                $order->items()->create([
                    'product_id' => $itemData['product_id'],
                    'variant_id' => $itemData['variant_id'] ?? null,
                    'quantity' => $qty,
                    'price' => $price,
                ]);
            }
        }

        $shippingCost = array_key_exists('shipping_cost', $validated) && $validated['shipping_cost'] !== null
            ? (float) $validated['shipping_cost']
            : (float) $order->shipping_cost;
        $discount = array_key_exists('discount', $validated) && $validated['discount'] !== null
            ? min((float) $validated['discount'], $subtotal)
            : (float) $order->discount;
        $tax = array_key_exists('tax', $validated) && $validated['tax'] !== null
            ? (float) $validated['tax']
            : (float) $order->tax;

        $total = max(0, round($subtotal - $discount + $shippingCost + $tax, 2));

        $order->update([
            'subtotal' => round($subtotal, 2),
            'shipping_cost' => round($shippingCost, 2),
            'discount' => round($discount, 2),
            'tax' => round($tax, 2),
            'total' => $total,
            'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $order->notes,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Order updated successfully.',
            'data' => $order->fresh('items'),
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

        $txId = (string) ($order->transaction_id ?? '');
        $refundAmount = isset($validated['amount']) ? (float) $validated['amount'] : (float) $order->total;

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
            $refundId = 'REF-' . strtoupper(uniqid());
        }

        $isFullRefund = $refundAmount >= (float) $order->total - 0.01;
        $order->update([
            'payment_status' => $isFullRefund ? 'refunded' : 'partially_refunded',
            'status' => $isFullRefund ? 'cancelled' : $order->status,
            'delivery_status' => $isFullRefund ? 'cancelled' : $order->delivery_status,
            'payment_details' => array_merge(is_array($order->payment_details) ? $order->payment_details : [], [
                'refund_id' => $refundId,
                'refund_amount' => $refundAmount,
                'refund_reason' => $validated['reason'] ?? 'Admin refund',
                'refunded_at' => now()->toIso8601String(),
            ]),
        ]);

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

        // Auto-advance order status based on timeline activity
        $stLower = strtolower($request->status);
        $orderUpdates = [];

        if (str_contains($stLower, 'deliver')) {
            $orderUpdates['status'] = 'delivered';
            $orderUpdates['delivery_status'] = 'delivered';
            $orderUpdates['fulfillment_status'] = 'fulfilled';
        } elseif (str_contains($stLower, 'ship') || str_contains($stLower, 'dispatch') || str_contains($stLower, 'transit')) {
            $orderUpdates['status'] = 'shipped';
            $orderUpdates['delivery_status'] = 'shipped';
            if (!$order->shipped_at) {
                $orderUpdates['shipped_at'] = now();
            }
        } elseif (str_contains($stLower, 'process') || str_contains($stLower, 'packag') || str_contains($stLower, 'confirm') || str_contains($stLower, 'ready')) {
            if ($order->status === 'pending' || $order->delivery_status === 'pending') {
                $orderUpdates['status'] = 'processing';
                $orderUpdates['delivery_status'] = 'processing';
            }
        }

        if (!empty($orderUpdates)) {
            $order->update($orderUpdates);
        }

        LogAction::record($order->user_id, 'order_history_added', "New tracking log added for Order #{$order->order_number}: {$request->status}", ['order_id' => $order->id, 'status' => $request->status]);

        return response()->json([
            'status' => 'success',
            'message' => "Order tracking log added successfully",
            'data' => $history
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'items'                   => 'required|array|min:1',
            'items.*.product_id'      => 'required|exists:products,id',
            'items.*.variant_id'      => 'nullable|exists:product_variants,id',
            'items.*.quantity'        => 'required|integer|min:1',
            'items.*.price'           => 'required|numeric|min:0',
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
        ]);

        DB::beginTransaction();
        try {
            // Generate unique order number
            do {
                $orderNumber = 'ORD-' . strtoupper(substr(md5(uniqid()), 0, 7));
            } while (Order::where('order_number', $orderNumber)->exists());

            $subtotal = collect($request->items)->sum(fn($i) => $i['price'] * $i['quantity']);

            // Auto-calculate tax if state & country provided
            $taxRate = 0;
            if ($request->shipping_state && $request->shipping_country) {
                $taxRecord = DB::table('taxes')
                    ->where('country', $request->shipping_country)
                    ->where('state', $request->shipping_state)
                    ->first();
                if ($taxRecord) $taxRate = $taxRecord->tax_rate;
            }

            $taxAmount    = round(($subtotal * $taxRate) / 100, 2);
            $shippingCost = (float) $request->get('shipping_cost', 0);
            $discount     = (float) $request->get('discount', 0);
            $total        = $subtotal + $taxAmount + $shippingCost - $discount;

            $order = Order::create([
                'order_number'            => $orderNumber,
                'user_id'                 => $request->get('user_id'),
                'subtotal'                => $subtotal,
                'tax'                     => $taxAmount,
                'shipping_cost'           => $shippingCost,
                'discount'                => $discount,
                'total'                   => $total,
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

            foreach ($request->items as $item) {
                $order->items()->create([
                    'product_id'    => $item['product_id'],
                    'variant_id'    => $item['variant_id'] ?? null,
                    'quantity'      => $item['quantity'],
                    'price'         => $item['price'],
                    'regular_price' => $item['price'],
                    'discount_price'=> 0,
                ]);
            }

            LogAction::record($order->user_id, 'order_placed', "A new order #{$order->order_number} has been placed", ['order_id' => $order->id, 'total' => $order->total]);

            DB::commit();
            return response()->json([
                'status'  => 'success',
                'message' => 'Order created successfully',
                'data'    => $order->load(['items.product', 'items.variant']),
                'isError' => false,
            ], 201);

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
