<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OrderStockService
{
    /**
     * Aggregate order item quantities per variant / per simple product.
     * Duplicate lines for the same variant/product are summed.
     *
     * @return array{variants: array<int,int>, products: array<int,int>}
     */
    public function aggregateItems(Order $order, bool $onlyUnrestocked = false): array
    {
        $order->loadMissing('items');
        $variants = [];
        $products = [];
        foreach ($order->items as $item) {
            $qty = (int) $item->quantity - ($onlyUnrestocked ? (int) ($item->restocked_qty ?? 0) : 0);
            $qty = max(0, $qty);
            if ($qty <= 0) {
                continue;
            }
            if ($item->variant_id) {
                $variants[(int) $item->variant_id] = ($variants[(int) $item->variant_id] ?? 0) + $qty;
            } else {
                $products[(int) $item->product_id] = ($products[(int) $item->product_id] ?? 0) + $qty;
            }
        }
        return ['variants' => $variants, 'products' => $products];
    }

    /**
     * Deduct stock for an order exactly once.
     *
     * $conditional=true  -> fail with DomainException if any line lacks
     *                       stock (admin manual-paid path; caller rolls back).
     * $conditional=false -> money already taken (gateway webhook); deduct
     *                       even into negative so inventory tells the truth
     *                       (negative = backorder signal), never silently skip.
     *
     * Returns true only when this call performed the deduction.
     */
    public function deductOnce(Order $order, bool $conditional = false): bool
    {
        return DB::transaction(function () use ($order, $conditional) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();
            if (!$locked || $locked->stock_deducted || $locked->restocked_at) {
                return false;
            }

            $agg = $this->aggregateItems($locked);

            // Deterministic lock order (sorted ids) to avoid deadlocks.
            $variantIds = array_keys($agg['variants']);
            sort($variantIds);
            foreach ($variantIds as $variantId) {
                $qty = $agg['variants'][$variantId];
                $variant = ProductVariant::whereKey($variantId)->lockForUpdate()->first();
                if (!$variant) {
                    continue;
                }
                $continueSelling = (bool) optional($variant->product)->continue_selling;
                if ($conditional && !$continueSelling) {
                    $updated = ProductVariant::whereKey($variantId)
                        ->where('available_quantity', '>=', $qty)
                        ->decrement('available_quantity', $qty);
                    if (!$updated) {
                        throw new \DomainException("Insufficient stock for variant '{$variant->combination_label}'.");
                    }
                } else {
                    ProductVariant::whereKey($variantId)->decrement('available_quantity', $qty);
                }
            }

            $productIds = array_keys($agg['products']);
            sort($productIds);
            foreach ($productIds as $productId) {
                $qty = $agg['products'][$productId];
                $product = Product::whereKey($productId)->lockForUpdate()->first();
                if (!$product) {
                    continue;
                }
                if ($conditional && !$product->continue_selling) {
                    $updated = Product::whereKey($productId)
                        ->where('stock_quantity', '>=', $qty)
                        ->decrement('stock_quantity', $qty);
                    if (!$updated) {
                        throw new \DomainException("Insufficient stock for product '{$product->name}'.");
                    }
                } else {
                    Product::whereKey($productId)->decrement('stock_quantity', $qty);
                }
            }

            $this->refreshProductTotals($variantIds);
            $locked->update(['stock_deducted' => true]);
            $order->stock_deducted = true;
            return true;
        });
    }

    /**
     * Restock a whole order exactly once, and only if stock was deducted.
     * Returns true only when this call performed the restock.
     */
    public function restockOnce(Order $order): bool
    {
        return DB::transaction(function () use ($order) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();
            if (!$locked || !$locked->stock_deducted || $locked->restocked_at) {
                return false;
            }

            $agg = $this->aggregateItems($locked, onlyUnrestocked: true);
            foreach ($agg['variants'] as $variantId => $qty) {
                ProductVariant::whereKey($variantId)->increment('available_quantity', $qty);
            }
            foreach ($agg['products'] as $productId => $qty) {
                Product::whereKey($productId)->increment('stock_quantity', $qty);
            }
            $this->refreshProductTotals(array_keys($agg['variants']));
            foreach ($locked->items as $item) {
                if ((int) ($item->restocked_qty ?? 0) < (int) $item->quantity) {
                    $item->update(['restocked_qty' => (int) $item->quantity]);
                }
            }
            $locked->update(['restocked_at' => now()]);
            $order->restocked_at = $locked->restocked_at;
            Log::info("Order #{$locked->id} ({$locked->order_number}) restocked once.");
            return true;
        });
    }

    /**
     * Apply a net quantity delta for one product/variant (admin order edit, M10).
     * $delta > 0 = need more stock (conditional decrement), $delta < 0 = give back.
     * Caller must already hold the order row lock inside a transaction.
     */
    public function applyDelta(?int $variantId, int $productId, int $delta): void
    {
        if ($delta === 0) {
            return;
        }
        if ($variantId) {
            $variant = ProductVariant::whereKey($variantId)->lockForUpdate()->first();
            if (!$variant) {
                throw new \DomainException('Order item variant no longer exists.');
            }
            if ($delta > 0) {
                $continueSelling = (bool) optional($variant->product)->continue_selling;
                if ($continueSelling) {
                    ProductVariant::whereKey($variantId)->decrement('available_quantity', $delta);
                } else {
                    $updated = ProductVariant::whereKey($variantId)
                        ->where('available_quantity', '>=', $delta)
                        ->decrement('available_quantity', $delta);
                    if (!$updated) {
                        throw new \DomainException("Insufficient stock for variant '{$variant->combination_label}'.");
                    }
                }
            } else {
                ProductVariant::whereKey($variantId)->increment('available_quantity', -$delta);
            }
            $this->refreshProductTotals([$variantId]);
            return;
        }

        $product = Product::whereKey($productId)->lockForUpdate()->first();
        if (!$product) {
            throw new \DomainException('Order item product no longer exists.');
        }
        if ($delta > 0) {
            if ($product->continue_selling) {
                Product::whereKey($productId)->decrement('stock_quantity', $delta);
            } else {
                $updated = Product::whereKey($productId)
                    ->where('stock_quantity', '>=', $delta)
                    ->decrement('stock_quantity', $delta);
                if (!$updated) {
                    throw new \DomainException("Insufficient stock for product '{$product->name}'.");
                }
            }
        } else {
            Product::whereKey($productId)->increment('stock_quantity', -$delta);
        }
    }

    /** The product's own stock number is the sum of its variants. */
    private function refreshProductTotals(array $variantIds): void
    {
        if ($variantIds) {
            Product::refreshStockTotals(ProductVariant::whereIn('id', $variantIds)->pluck('product_id'));
        }
    }
}
