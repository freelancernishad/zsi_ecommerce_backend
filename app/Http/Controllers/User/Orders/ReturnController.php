<?php

namespace App\Http\Controllers\User\Orders;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderReturn;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ReturnController extends Controller
{
    public function index()
    {
        $userId = Auth::guard('user')->id() ?? Auth::id();
        $returns = OrderReturn::where('user_id', $userId)
            ->with(['order:id,order_number,status', 'orderItem.product:id,name,slug'])
            ->latest()
            ->paginate(20);

        return response()->json([
            'status' => 'success',
            'data' => $returns,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'order_id' => 'required|integer|exists:orders,id',
            'order_item_id' => 'required|integer|exists:order_items,id',
            'reason' => 'required|string|max:255',
            'details' => 'nullable|string|max:2000',
        ]);

        $userId = Auth::guard('user')->id() ?? Auth::id();

        $order = Order::where('id', $validated['order_id'])
            ->where('user_id', $userId)
            ->first();

        if (!$order) {
            return response()->json([
                'status' => 'error',
                'message' => 'Order not found.',
            ], 404);
        }

        // M11: returns only for delivered/completed orders.
        $orderState = strtolower((string) ($order->delivery_status ?: $order->status));
        $isDelivered = in_array($orderState, ['delivered', 'completed'], true)
            || strtolower((string) $order->status) === 'completed';
        if (!$isDelivered) {
            return response()->json([
                'status' => 'error',
                'message' => 'Returns are available only after the order is delivered.',
            ], 422);
        }

        $orderItem = OrderItem::where('id', $validated['order_item_id'])
            ->where('order_id', $order->id)
            ->first();

        if (!$orderItem) {
            return response()->json([
                'status' => 'error',
                'message' => 'Order item does not belong to this order.',
            ], 422);
        }

        $existing = OrderReturn::where('order_item_id', $orderItem->id)
            ->where('user_id', $userId)
            ->whereIn('status', ['pending', 'approved', 'completed'])
            ->first();

        if ($existing) {
            return response()->json([
                'status' => 'error',
                'message' => 'A return request for this item is already in progress.',
            ], 422);
        }

        $returnRequest = OrderReturn::create([
            'order_id' => $order->id,
            'order_item_id' => $orderItem->id,
            'user_id' => $userId,
            'reason' => $validated['reason'],
            'details' => $validated['details'] ?? null,
            'status' => 'pending',
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Return request submitted successfully.',
            'data' => $returnRequest,
        ], 201);
    }
}
