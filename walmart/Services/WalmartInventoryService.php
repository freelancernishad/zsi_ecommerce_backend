<?php

namespace Walmart\Services;

use App\Models\InventorySyncLog;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\SiteSetting;
use App\Services\InventorySyncService;
use App\Support\SyncPriceRule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;
use Walmart\DTOs\WalmartProductDTO;
use Walmart\DTOs\WalmartVariantDTO;
use Walmart\Helpers\WalmartHelper;

class WalmartInventoryService
{
    public function __construct(
        protected WalmartAuthService $authService,
        protected WalmartProductService $productService
    ) {
    }

    /**
     * Synchronize a batch of imported Walmart products for the current tenant database.
     */
    public function syncBatch(?int $limit = null, array $syncConfig = [], ?callable $onProgress = null): array
    {
        $walmartCfg = $this->authService->getConfiguration();
        $batchSize = $limit ?: (int) ($syncConfig['batch_limit'] ?? $walmartCfg['sync_batch_size'] ?? 50);
        $delayMs = (int) ($syncConfig['rate_limit_delay_ms'] ?? $walmartCfg['rate_limit_delay_ms'] ?? 1200);

        $products = Product::where('is_walmart_product', true)
            ->whereNotNull('walmart_item_id')
            ->with('variants')
            ->supplierSyncOrder('walmart_synced_at')
            ->take(max(1, $batchSize))
            ->get();

        $summary = [
            'total_checked' => 0,
            'successful' => 0,
            'failed' => 0,
            'stock_changes' => 0,
            'price_changes' => 0,
            'out_of_stock_detected' => 0,
            'restocked' => 0,
            'unavailable_detected' => 0,
            'results' => [],
        ];

        foreach ($products as $index => $product) {
            if ($index > 0 && $delayMs > 0) {
                usleep($delayMs * 1000);
            }

            $product->markSupplierSyncAttempt();
            $res = $this->syncSingleProduct($product, $syncConfig);
            $summary['total_checked']++;
            if (($res['status'] ?? '') === 'success') {
                $summary['successful']++;
                if (!empty($res['stock_changed'])) {
                    $summary['stock_changes']++;
                }
                if (!empty($res['price_changed'])) {
                    $summary['price_changes']++;
                }
                if (!empty($res['is_out_of_stock'])) {
                    $summary['out_of_stock_detected']++;
                }
                if (!empty($res['restocked'])) {
                    $summary['restocked']++;
                }
            } else {
                $summary['failed']++;
                if (!empty($res['supplier_removed'])) {
                    $summary['unavailable_detected']++;
                }
            }
            $summary['results'][] = $res;

            if (is_callable($onProgress)) {
                $onProgress($summary);
            }
        }

        SiteSetting::setValue('walmart_last_sync_at', now()->toDateTimeString(), 'walmart');

        return $summary;
    }

    /**
     * Fail-safe single product synchronization.
     * NEVER zeroes out stock on API failure or when the provider omits stock/availability.
     */
    public function syncSingleProduct(Product $product, array $syncConfig = []): array
    {
        $itemId = (string) $product->walmart_item_id;
        if ($itemId === '') {
            return [
                'status' => 'failed',
                'product_id' => $product->id,
                'name' => $product->name,
                'error' => 'Product is missing walmart_item_id.',
            ];
        }

        $walmartCfg = $this->authService->getConfiguration();
        $dto = null;
        $lastException = null;

        try {
            $dto = $this->productService->getProductDetail($itemId, 'item_id');
        } catch (Throwable $e) {
            $lastException = $e;
        }

        if ($dto === null || $dto->productId === '') {
            $errMsg = $lastException ? $lastException->getMessage() : "Could not retrieve Walmart product {$itemId}";
            $httpStatus = $lastException instanceof \Walmart\Exceptions\WalmartApiException
                ? $lastException->getHttpStatus()
                : ($lastException ? (int) $lastException->getCode() : null);
            if ($lastException && InventorySyncService::isDefinitiveSupplierRemoved($errMsg, $httpStatus ?: null)) {
                return app(InventorySyncService::class)->handleSupplierRemoved($product, 'walmart', $itemId, $errMsg, $syncConfig);
            }

            Log::warning('Walmart inventory sync failed; existing stock preserved', [
                'tenant' => WalmartHelper::tenantKey(),
                'product_id' => $product->id,
                'walmart_item_id' => $itemId,
                'error' => $errMsg,
            ]);

            InventorySyncLog::create([
                'product_id' => $product->id,
                'product_name' => $product->name,
                'supplier' => 'walmart',
                'supplier_id' => $itemId,
                'status' => 'error',
                'changes_detected' => false,
                'details' => [
                    'trigger' => $syncConfig['_trigger'] ?? 'cron',
                ],
                'error_message' => 'API Error (Preserved existing stock): ' . $errMsg,
            ]);

            return [
                'status' => 'failed',
                'product_id' => $product->id,
                'name' => $product->name,
                'error' => $errMsg,
            ];
        }

        return $this->applyProductSyncChanges($product, $dto, $syncConfig, $walmartCfg);
    }

    protected function applyProductSyncChanges(
        Product $product,
        WalmartProductDTO $dto,
        array $syncConfig,
        array $walmartCfg
    ): array {
        return DB::transaction(function () use ($product, $dto, $syncConfig, $walmartCfg) {
            $oldStock = (int) ($product->stock_quantity ?? 0);
            $oldPrice = (float) ($product->price ?? 0);
            $oldStatus = (string) $product->status;

            $stockOutAction = (string) ($syncConfig['stock_out_action'] ?? 'variant_zero_keep_visible');
            $autoRestock = array_key_exists('auto_restock_enabled', $syncConfig) ? (bool) $syncConfig['auto_restock_enabled'] : true;
            $priceIncreaseAction = (string) ($syncConfig['price_increase_action'] ?? 'auto_update_markup');
            $priceDecreaseAction = (string) ($syncConfig['price_decrease_action'] ?? 'keep_higher_margin');

            $stockChanged = false;
            $priceChanged = false;
            $variantLogs = [];

            $localVariants = $product->variants()->get();
            $dtoVariantsById = [];
            foreach ($dto->variants as $v) {
                if ($v->variantId) {
                    $dtoVariantsById[$v->variantId] = $v;
                }
            }

            if ($localVariants->isNotEmpty() && !empty($dtoVariantsById)) {
                $totalVariantStock = 0;
                $minInStockPrice = null;
                $minPrice = null;
                $minInStockCost = 0.0;
                $minCost = 0.0;
                $priceRule = SyncPriceRule::start($product, $localVariants->map(fn ($v) => [
                    'price' => (float) $v->price,
                    'effective' => (float) $v->discount_price > 0 ? (float) $v->discount_price : (float) $v->price,
                    'cost' => (float) ($dtoVariantsById[$v->walmart_variant_id]->price ?? 0),
                ])->all());

                foreach ($localVariants as $lVar) {
                    $oldVarStock = (int) ($lVar->stock ?? $lVar->available_quantity ?? 0);
                    $oldVarPrice = (float) ($lVar->price ?? 0);
                    $matched = $lVar->walmart_variant_id ? ($dtoVariantsById[$lVar->walmart_variant_id] ?? null) : null;

                    $newVarStock = $this->resolveSyncedStock(
                        $matched?->stock,
                        $matched?->availability,
                        $oldVarStock,
                        (int) ($walmartCfg['default_stock'] ?? 0)
                    );
                    $newVarPrice = $this->resolveSyncedPrice(
                        $product,
                        $matched?->price,
                        $oldVarPrice,
                        $priceIncreaseAction,
                        $priceDecreaseAction,
                        $walmartCfg
                    );
                    $varCost = (float) ($matched?->price ?? 0);
                    $newVarPrice = $priceRule->check($oldVarPrice, $newVarPrice, $varCost, (string) $lVar->combination_label);

                    if ($newVarStock !== $oldVarStock) {
                        $stockChanged = true;
                    }
                    if (abs($newVarPrice - $oldVarPrice) > 0.001) {
                        $priceChanged = true;
                    }

                    $lVar->stock = $newVarStock;
                    $lVar->available_quantity = $newVarStock;
                    $lVar->price = $newVarPrice;
                    $priceRule->dropSaleBelowCost($lVar, 'discount_price', $varCost, (string) $lVar->combination_label);
                    if ($matched && !empty($matched->image)) {
                        $mImg = trim((string) $matched->image);
                        if (str_starts_with($mImg, 'https://') && ($lVar->image !== $mImg || empty($lVar->image))) {
                            $lVar->image = $mImg;
                        }
                    }
                    $lVar->save();

                    $totalVariantStock += $newVarStock;
                    // The product shows the price and the cost of the same option.
                    $effectivePrice = (float) $lVar->discount_price > 0 ? (float) $lVar->discount_price : $newVarPrice;
                    if ($effectivePrice > 0) {
                        if ($minPrice === null || $effectivePrice < $minPrice) {
                            $minPrice = $effectivePrice;
                            $minCost = $varCost;
                        }
                        if ($newVarStock > 0 && ($minInStockPrice === null || $effectivePrice < $minInStockPrice)) {
                            $minInStockPrice = $effectivePrice;
                            $minInStockCost = $varCost;
                        }
                    }

                    $variantLogs[] = [
                        'variant_id' => $lVar->id,
                        'label' => $lVar->combination_label,
                        'old_stock' => $oldVarStock,
                        'new_stock' => $newVarStock,
                        'old_price' => $oldVarPrice,
                        'new_price' => $newVarPrice,
                    ];
                }

                $newStock = $totalVariantStock;
                $newPrice = $minInStockPrice ?? $minPrice ?? $oldPrice;
                $newCost = $minInStockPrice !== null ? $minInStockCost : $minCost;
                if (abs($newPrice - $oldPrice) > 0.001) {
                    $priceChanged = true;
                }
            } else {
                $newStock = $this->resolveSyncedStock(
                    $dto->stock,
                    $dto->availability,
                    $oldStock,
                    (int) ($walmartCfg['default_stock'] ?? 0)
                );
                $newCost = (float) ($dto->price ?? 0);
                $priceRule = SyncPriceRule::start($product, [], $newCost);
                $newPrice = $this->resolveSyncedPrice(
                    $product,
                    $dto->price,
                    $oldPrice,
                    $priceIncreaseAction,
                    $priceDecreaseAction,
                    $walmartCfg
                );
                $newPrice = $priceRule->check($oldPrice, $newPrice, $newCost, 'product');

                if ($newStock !== $oldStock) {
                    $stockChanged = true;
                }
                if (abs($newPrice - $oldPrice) > 0.001) {
                    $priceChanged = true;
                }

                // Keep single Default variant in sync if present
                if ($localVariants->count() === 1 && $localVariants->first()->combination_label === 'Default') {
                    $def = $localVariants->first();
                    $def->stock = $newStock;
                    $def->available_quantity = $newStock;
                    if ($newPrice > 0) {
                        $def->price = $newPrice;
                    }
                    $priceRule->dropSaleBelowCost($def, 'discount_price', $newCost, 'Default');
                    $def->save();
                }
            }

            // Sync any missing product gallery images (preserves existing images)
            $candidateUrls = [];
            if (!empty($dto->mainImage)) {
                $candidateUrls[] = $dto->mainImage;
            }
            foreach ((array) $dto->galleryImages as $gImg) {
                $candidateUrls[] = $gImg;
            }
            $existingPaths = ProductImage::where('product_id', $product->id)->pluck('image_path')->all();
            $hasPrimary = ProductImage::where('product_id', $product->id)->where('is_primary', true)->exists();
            foreach ($candidateUrls as $idx => $rawUrl) {
                $url = trim((string) $rawUrl);
                if ($url === '' || !str_starts_with($url, 'https://') || in_array($url, $existingPaths, true)) {
                    continue;
                }
                ProductImage::create([
                    'product_id' => $product->id,
                    'image_path' => $url,
                    'is_primary' => !$hasPrimary && $idx === 0,
                ]);
                $existingPaths[] = $url;
                $hasPrimary = true;
            }

            $isOutOfStock = $newStock <= 0;
            $wasSupplierUnavailable = !empty($product->supplier_unavailable_at);
            $newStatus = $product->statusAfterSync(!$isOutOfStock, $stockOutAction === 'unpublish_product', $autoRestock, $newPrice > 0);
            if ($wasSupplierUnavailable && Product::hasSupplierUnavailableColumns()) {
                $product->supplier_unavailable_at = null;
                $product->supplier_unavailable_supplier = null;
                $product->supplier_unavailable_reason = null;
            }

            $product->stock_quantity = $newStock;
            if ($newPrice > 0) {
                $product->price = $newPrice;
                $priceRule->dropSaleBelowCost($product, 'sale_price', $newCost, 'product');
                if ($product->sale_price === null && (float) ($product->original_price ?? 0) < $newPrice) {
                    $product->original_price = $newPrice;
                }
            }
            if ($newCost > 0) {
                $product->cost_per_item = $newCost;
            }
            $priceNotes = $priceRule->finish();
            $product->status = $newStatus;
            $product->walmart_synced_at = now();
            $product->save();

            $changesDetected = $stockChanged || $priceChanged || $priceNotes !== [] || ($oldStatus !== $newStatus);

            InventorySyncLog::create([
                'product_id' => $product->id,
                'product_name' => $product->name,
                'supplier' => 'walmart',
                'supplier_id' => (string) $product->walmart_item_id,
                'status' => 'success',
                'changes_detected' => $changesDetected,
                'old_stock' => $oldStock,
                'new_stock' => $newStock,
                'old_price' => $oldPrice,
                'new_price' => (float) $product->price,
                'details' => [
                    'trigger' => $syncConfig['_trigger'] ?? 'cron',
                    'provider' => $dto->dataSource,
                    'old_status' => $oldStatus,
                    'new_status' => $newStatus,
                    'availability_available' => $dto->availability,
                    'stock_available' => $dto->stock !== null,
                    'price_available' => $dto->price !== null,
                    'variants' => $variantLogs,
                ] + $priceNotes,
            ]);

            return [
                'status' => 'success',
                'product_id' => $product->id,
                'name' => $product->name,
                'changes_detected' => $changesDetected,
                'stock_changed' => $stockChanged,
                'price_changed' => $priceChanged,
                'is_out_of_stock' => $isOutOfStock,
                'restocked' => ($oldStock <= 0 && $newStock > 0),
                'old_stock' => $oldStock,
                'new_stock' => $newStock,
                'old_price' => $oldPrice,
                'new_price' => (float) $product->price,
            ];
        });
    }

    protected function resolveSyncedStock(?int $remoteStock, ?bool $remoteAvailability, int $currentStock, int $defaultStock): int
    {
        if ($remoteAvailability === false) {
            return 0;
        }
        if ($remoteStock !== null) {
            return max(0, $remoteStock);
        }
        if ($remoteAvailability === true) {
            return $currentStock > 0 ? $currentStock : ($defaultStock > 0 ? $defaultStock : 1);
        }
        // Reliability guard: if neither stock nor availability is known, preserve current stock
        return $currentStock;
    }

    protected function resolveSyncedPrice(
        Product $product,
        ?float $remoteCost,
        float $currentPrice,
        string $priceIncreaseAction,
        string $priceDecreaseAction,
        array $walmartCfg
    ): float {
        if ($remoteCost === null || $remoteCost <= 0) {
            return $currentPrice;
        }

        $markupType = in_array($product->sync_markup_type, ['percentage', 'fixed'], true)
            ? (string) $product->sync_markup_type
            : (($walmartCfg['default_markup_type'] ?? 'percentage') === 'fixed' ? 'fixed' : 'percentage');

        $markupVal = $product->sync_markup_value !== null
            ? (float) $product->sync_markup_value
            : (float) ($walmartCfg['default_profit_margin'] ?? 20.0);

        $targetPrice = WalmartHelper::calculateRetailPrice($remoteCost, $markupType, $markupVal) ?? $currentPrice;

        if ($currentPrice <= 0) {
            return $targetPrice;
        }
        if ($targetPrice > $currentPrice && $priceIncreaseAction === 'auto_update_markup') {
            return $targetPrice;
        }
        if ($targetPrice < $currentPrice && $priceDecreaseAction === 'update_lower_price') {
            return $targetPrice;
        }

        return $currentPrice;
    }
}
