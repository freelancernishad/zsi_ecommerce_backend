<?php

namespace Alibaba\Services;

use App\Models\InventorySyncLog;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\InventorySyncService;
use App\Support\SyncPriceRule;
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
        $margin = (float) $margin;

        try {
            $live = $this->alibabaService->getLivePriceAndStock((string) $product->alibaba_product_id);
            $costPrice = (float) ($live['price'] ?? 0);
            $oldPrice = (float) $product->price;
            $oldStock = (int) $product->stock_quantity;
            $newStock = max(0, (int) ($live['stock'] ?? $product->stock));

            $variantMap = [];
            foreach ((array) ($live['variants'] ?? []) as $v) {
                if (!empty($v['sku_id'])) {
                    $variantMap[(string) $v['sku_id']] = $v;
                }
            }
            $priceRule = SyncPriceRule::start($product, $product->variants()->get()->map(fn ($v) => [
                'price' => (float) $v->price,
                'effective' => (float) $v->discount_price > 0 ? (float) $v->discount_price : (float) $v->price,
                'cost' => (float) ($variantMap[(string) $v->alibaba_sku_id]['price'] ?? 0),
            ])->all(), $costPrice);
            if (!empty($product->sync_markup_type) && $product->sync_markup_value !== null) {
                $markupType = (string) $product->sync_markup_type;
                $margin = (float) $product->sync_markup_value;
            }

            $calcRetail = function (float $cost) use (&$markupType, &$margin): float {
                if ($cost <= 0) {
                    return 0.0;
                }
                return $markupType === 'fixed'
                    ? round(max(0.01, $cost + $margin), 2)
                    : round(max(0.01, $cost * (1 + ($margin / 100))), 2);
            };

            if ($costPrice > 0) {
                $product->cost_per_item = $costPrice;
                $product->price = $priceRule->check((float) $product->price, $calcRetail($costPrice), $costPrice, 'product');
            }
            if (isset($live['shipping_fee'])) {
                $product->supplier_shipping_cost = round((float) $live['shipping_fee'], 2);
            }

            // Sync missing product gallery images (including newly discovered SKU images)
            $liveImages = array_values(array_filter(array_map('strval', (array) ($live['images'] ?? []))));
            $imagesUpdated = 0;
            if (!empty($liveImages)) {
                $existingPaths = ProductImage::where('product_id', $product->id)
                    ->pluck('image_path')
                    ->all();
                $hasPrimary = ProductImage::where('product_id', $product->id)
                    ->where('is_primary', true)
                    ->exists();
                foreach ($liveImages as $idx => $imgUrl) {
                    if ($imgUrl !== '' && !in_array($imgUrl, $existingPaths, true)) {
                        ProductImage::create([
                            'product_id' => $product->id,
                            'image_path' => $imgUrl,
                            'is_primary' => !$hasPrimary && $idx === 0,
                        ]);
                        $existingPaths[] = $imgUrl;
                        $hasPrimary = true;
                        $imagesUpdated++;
                    }
                }
            }

            // Update per-variant live stock, price, and repair/update variant image
            $variantImagesUpdated = 0;
            if (!empty($variantMap)) {
                $product->loadMissing('variants');
                foreach ($product->variants as $variant) {
                    $sid = (string) ($variant->alibaba_sku_id ?? '');
                    if ($sid !== '' && isset($variantMap[$sid])) {
                        $vData = $variantMap[$sid];
                        $vCost = (float) ($vData['price'] ?? 0);
                        if ($vCost > 0) {
                            $variant->price = $priceRule->check((float) $variant->price, $calcRetail($vCost), $vCost, (string) $variant->combination_label);
                            $priceRule->dropSaleBelowCost($variant, 'discount_price', $vCost, (string) $variant->combination_label);
                        }
                        if (isset($vData['shipping_fee'])) {
                            $variant->supplier_shipping_cost = round((float) $vData['shipping_fee'], 2);
                        }
                        $vImage = trim((string) ($vData['image'] ?? ''));
                        $hasSkuImage = !empty($vData['has_sku_image']);
                        if ($vImage !== '') {
                            if (($hasSkuImage && $variant->image !== $vImage) || empty($variant->image)) {
                                $variant->image = $vImage;
                                $variantImagesUpdated++;
                            }
                        }
                        $vStock = max(0, (int) ($vData['stock'] ?? 0));
                        $variant->stock = $vStock;
                        $variant->available_quantity = $vStock;
                        $variant->save();
                    }
                }
            }

            $onlyVariant = $variantMap === [] && $product->variants()->count() === 1 ? $product->variants()->first() : null;
            if ($onlyVariant && $costPrice > 0) {
                // The supplier has no options: ours is the product itself.
                $onlyVariant->fill(['price' => $product->price, 'stock' => $newStock, 'available_quantity' => $newStock]);
                $priceRule->dropSaleBelowCost($onlyVariant, 'discount_price', $costPrice, (string) $onlyVariant->combination_label);
                $onlyVariant->save();
            }

            // The product shows the price and the cost of the cheapest option that can be bought.
            $shown = $product->variants()->get()
                ->map(fn ($v) => [
                    'price' => (float) $v->discount_price > 0 ? (float) $v->discount_price : (float) $v->price,
                    'cost' => (float) ($variantMap[(string) $v->alibaba_sku_id]['price'] ?? 0),
                    'sold_out' => (int) $v->available_quantity <= 0,
                ])
                ->filter(fn ($v) => $v['price'] > 0 && $v['cost'] > 0)
                ->sortBy([['sold_out', 'asc'], ['price', 'asc']])
                ->first();
            if ($shown) {
                $product->price = $shown['price'];
                $product->cost_per_item = $shown['cost'];
            }
            $priceRule->dropSaleBelowCost($product, 'sale_price', (float) $product->cost_per_item, 'product');
            $priceNotes = $priceRule->finish();

            $product->stock_quantity = $newStock;
            $product->alibaba_synced_at = now();
            $product->refreshVisibility();
            if (!empty($product->supplier_unavailable_at)) {
                // Supplier has it again: clear stamp and restore listing.
                if (Product::hasSupplierUnavailableColumns()) {
                    $product->supplier_unavailable_at = null;
                    $product->supplier_unavailable_supplier = null;
                    $product->supplier_unavailable_reason = null;
                }
                if ($product->status === 'draft' && (float) $product->price > 0) {
                    $product->status = 'published';
                }
            }
            $product->save();

            // This sync writes no log of its own; an admin still has to see a held price or a removed sale price.
            if ($priceNotes !== []) {
                InventorySyncLog::create([
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'supplier' => 'alibaba',
                    'supplier_id' => (string) $product->alibaba_product_id,
                    'status' => 'success',
                    'changes_detected' => true,
                    'old_stock' => $oldStock,
                    'new_stock' => $newStock,
                    'old_price' => $oldPrice,
                    'new_price' => (float) $product->price,
                    'details' => $priceNotes,
                ]);
            }

            return [
                'status' => 'success',
                'synced' => true,
                'supplier' => 'alibaba',
                'product_id' => $product->id,
                'price' => $product->price,
                'stock' => $product->stock_quantity,
                'images_added' => $imagesUpdated,
                'variant_images_updated' => $variantImagesUpdated,
            ];
        } catch (Throwable $e) {
            if (InventorySyncService::isDefinitiveSupplierRemoved($e->getMessage(), (int) $e->getCode() ?: null)) {
                return app(InventorySyncService::class)->handleSupplierRemoved(
                    $product,
                    'alibaba',
                    (string) $product->alibaba_product_id,
                    $e->getMessage()
                ) + ['synced' => false, 'supplier' => 'alibaba'];
            }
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
