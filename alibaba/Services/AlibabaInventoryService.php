<?php

namespace Alibaba\Services;

use App\Models\Product;
use Throwable;

class AlibabaInventoryService
{
    public function __construct(
        protected AlibabaService $alibabaService,
        protected AlibabaAuthService $authService
    ) {
    }

    /**
     * Lightweight sync for a single Alibaba-linked product (updates ONLY live price & real stock).
     */
    public function syncProduct(Product $product, ?float $markupPercent = null): array
    {
        if (!$product->is_alibaba_product || empty($product->alibaba_product_id)) {
            return [
                'status' => 'failed',
                'synced' => false,
                'supplier' => 'alibaba',
                'product_id' => $product->id,
                'message' => 'Product is not linked to Alibaba.',
            ];
        }

        $cfg = $this->authService->getConfiguration();
        $markupType = !empty($product->sync_markup_type) ? (string) $product->sync_markup_type : 'percentage';
        $margin = $product->sync_markup_value !== null
            ? (float) $product->sync_markup_value
            : ($markupPercent ?? $cfg['default_profit_margin']);

        try {
            $live = $this->alibabaService->getLivePriceAndStock((string) $product->alibaba_product_id);
            $costPrice = (float) ($live['price'] ?? 0);
            $newStock = max(0, (int) ($live['stock'] ?? $product->stock));

            $calcRetail = function (float $cost) use ($markupType, $margin): float {
                if ($cost <= 0) {
                    return 0.0;
                }
                return $markupType === 'fixed'
                    ? round(max(0, $cost + $margin), 2)
                    : round(max(0, $cost * (1 + ($margin / 100))), 2);
            };

            if ($costPrice > 0) {
                $product->cost_per_item = $costPrice;
                $product->price = $calcRetail($costPrice);
            }
            if (isset($live['shipping_fee'])) {
                $product->supplier_shipping_cost = round((float) $live['shipping_fee'], 2);
            }

            // Update per-variant live stock & price
            $variantMap = [];
            foreach ((array) ($live['variants'] ?? []) as $v) {
                if (!empty($v['sku_id'])) {
                    $variantMap[(string) $v['sku_id']] = $v;
                }
            }

            if (!empty($variantMap)) {
                $product->loadMissing('variants');
                foreach ($product->variants as $variant) {
                    $sid = (string) ($variant->alibaba_sku_id ?? '');
                    if ($sid !== '' && isset($variantMap[$sid])) {
                        $vData = $variantMap[$sid];
                        if ((float) ($vData['price'] ?? 0) > 0) {
                            $variant->price = $calcRetail((float) $vData['price']);
                        }
                        if (isset($vData['shipping_fee'])) {
                            $variant->supplier_shipping_cost = round((float) $vData['shipping_fee'], 2);
                        }
                        $vStock = max(0, (int) ($vData['stock'] ?? 0));
                        $variant->stock = $vStock;
                        $variant->available_quantity = $vStock;
                        $variant->save();
                    }
                }
            }

            $product->stock_quantity = $newStock;
            $product->alibaba_synced_at = now();
            $product->save();

            return [
                'status' => 'success',
                'synced' => true,
                'supplier' => 'alibaba',
                'product_id' => $product->id,
                'price' => $product->price,
                'stock' => $product->stock_quantity,
            ];
        } catch (Throwable $e) {
            return [
                'status' => 'failed',
                'synced' => false,
                'supplier' => 'alibaba',
                'product_id' => $product->id,
                'error' => $e->getMessage(),
            ];
        }
    }
}
