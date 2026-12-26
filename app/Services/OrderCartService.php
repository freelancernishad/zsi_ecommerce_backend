<?php

namespace App\Services;

use App\Models\Cart;
use App\Models\Order;
use Illuminate\Support\Facades\Log;

/** Takes the ordered pieces out of the customer's cart and leaves everything else in it. */
class OrderCartService
{
    public static function removeOrderedItems(Order $order): void
    {
        if (!$order->user_id) {
            return;
        }

        try {
            $items = $order->items()->get(['product_id', 'variant_id', 'quantity'])
                ->groupBy(fn ($item) => $item->product_id . ':' . $item->variant_id);

            foreach ($items as $group) {
                $left = (int) $group->sum('quantity');
                $lines = Cart::where('user_id', $order->user_id)
                    ->where('product_id', $group->first()->product_id)
                    ->where('variant_id', $group->first()->variant_id)
                    ->orderBy('id')->get();

                foreach ($lines as $line) {
                    if ($left <= 0) {
                        break;
                    }
                    $take = min($left, (int) $line->quantity);
                    if ($take >= (int) $line->quantity) {
                        $line->delete();
                    } else {
                        $line->update(['quantity' => (int) $line->quantity - $take]);
                    }
                    $left -= $take;
                }
            }
        } catch (\Throwable $e) {
            // The order counts more than the cart: a leftover cart line must never undo a payment.
            Log::error('Could not take the ordered items out of the cart', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }
    }
}
