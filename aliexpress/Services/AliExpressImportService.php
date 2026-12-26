<?php

namespace AliExpress\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ProductImage;
use App\Models\Category;
use App\Support\SyncClock;
use App\Support\SyncPriceRule;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Exception;
use Throwable;

class AliExpressImportService
{
    protected AliExpressService $aliExpressService;

    public function __construct(AliExpressService $aliExpressService)
    {
        $this->aliExpressService = $aliExpressService;
    }

    /**
     * Bulk import multiple AliExpress Products into Laravel database.
     */
    public function bulkImportAliExpressProducts(
        array $productIdsOrUrls,
        float $profitMarginPercent = 0.0,
        ?int $categoryId = null,
        int $defaultStock = 50,
        string $status = 'published',
        ?callable $onProgress = null,
        string $markupType = 'percentage'
    ): array {
        @set_time_limit(600);

        $importedProducts = [];
        $errors = [];
        $total = count($productIdsOrUrls);

        foreach ($productIdsOrUrls as $index => $item) {
            if ($index > 0) {
                usleep(1200000); // 1.2s delay to prevent rate limits
            }

            try {
                $product = $this->importAliExpressProduct(
                    $item,
                    $profitMarginPercent,
                    $categoryId,
                    $defaultStock,
                    $status,
                    $markupType
                );

                $itemResult = [
                    'product_id_or_url' => $item,
                    'status' => 'completed',
                    'product_id' => $product->id,
                    'aliexpress_product_id' => $product->aliexpress_product_id,
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'price' => $product->price,
                ];
                $importedProducts[] = $itemResult;

                if (is_callable($onProgress)) {
                    $onProgress($index + 1, $total, $itemResult);
                }
            } catch (Throwable $e) {
                $itemError = [
                    'product_id_or_url' => $item,
                    'status' => 'failed',
                    'error' => $e->getMessage(),
                ];
                $errors[] = $itemError;

                if (is_callable($onProgress)) {
                    $onProgress($index + 1, $total, $itemError);
                }
            }
        }

        return [
            'total' => $total,
            'successful' => count($importedProducts),
            'failed' => count($errors),
            'imported_products' => $importedProducts,
            'errors' => $errors,
        ];
    }

    /**
     * Import or update an AliExpress product into the Laravel MySQL database.
     */
    public function importAliExpressProduct(
        string $productIdOrUrl,
        ?float $profitMarginPercent = null,
        ?int $categoryId = null,
        int $defaultStock = 50,
        string $status = 'published',
        string $markupType = 'percentage'
    ): Product {
        $aliData = $this->aliExpressService->getProductDetail($productIdOrUrl);

        if (empty($aliData) || empty($aliData['productId'])) {
            throw new Exception("Product details could not be retrieved from AliExpress for: {$productIdOrUrl}");
        }

        return DB::transaction(function () use ($aliData, $profitMarginPercent, $categoryId, $defaultStock, $status, $markupType) {
            $productId = (string)$aliData['productId'];
            $existingProduct = Product::where('aliexpress_product_id', $productId)->first();

            if ($profitMarginPercent !== null) {
                $resolvedMarkupType = in_array($markupType, ['percentage', 'fixed'], true) ? $markupType : 'percentage';
                $resolvedMarkupValue = round((float) $profitMarginPercent, 2);
            } elseif ($existingProduct && !empty($existingProduct->sync_markup_type) && $existingProduct->sync_markup_value !== null) {
                $resolvedMarkupType = (string) $existingProduct->sync_markup_type;
                $resolvedMarkupValue = round((float) $existingProduct->sync_markup_value, 2);
            } elseif ($existingProduct && (float) ($existingProduct->cost_per_item ?? 0) > 0 && (float) ($existingProduct->price ?? 0) > 0) {
                SyncPriceRule::start($existingProduct, $existingProduct->variants()->get()->map(fn ($v) => [
                    'price' => (float) $v->price,
                    'effective' => (float) $v->discount_price > 0 ? (float) $v->discount_price : (float) $v->price,
                    'cost' => (float) (collect($aliData['variants'] ?? [])->firstWhere('sku_id', $v->aliexpress_sku_id ?: '-')['cost_price'] ?? 0),
                ])->all());
                $resolvedMarkupType = (string) $existingProduct->sync_markup_type;
                $resolvedMarkupValue = round((float) $existingProduct->sync_markup_value, 2);
            } else {
                $resolvedMarkupType = 'percentage';
                $dbDefault = \App\Models\SiteSetting::getValue('aliexpress_default_profit_margin', 20);
                    $resolvedMarkupValue = is_numeric($dbDefault) && (float) $dbDefault > 0 ? (float) $dbDefault : 20.0;
            }

            // Default margin only for new products: a re-import keeps the markup the product has.
            $hasMarkup = ($existingProduct && ((!empty($existingProduct->sync_markup_type) && $existingProduct->sync_markup_value !== null) || ((float) $existingProduct->cost_per_item > 0 && (float) $existingProduct->price > 0)));
            if ($resolvedMarkupValue <= 0 && !$hasMarkup) {
                $dbDefault = \App\Models\SiteSetting::getValue('aliexpress_default_profit_margin', 20);
                $resolvedMarkupType = 'percentage';
                $resolvedMarkupValue = is_numeric($dbDefault) && (float) $dbDefault > 0 ? (float) $dbDefault : 20.0;
            }
            $costPrice = (float)($aliData['costPrice'] ?? 0);
            $retailPrice = ($resolvedMarkupType === 'fixed')
                ? round(max(0.01, $costPrice + $resolvedMarkupValue), 2)
                : round(max(0.01, $costPrice * (1 + ($resolvedMarkupValue / 100))), 2);
            if ($costPrice <= 0) $retailPrice = 0.0;

            $productName = $aliData['title'] ?? ('AliExpress Product ' . $productId);

            // Safe unique slug
            $baseSlug = Str::limit(Str::slug($productName), 120, '');
            if (empty($baseSlug)) {
                $baseSlug = 'aliexpress-product-' . $productId;
            }
            $slug = $baseSlug;

            if ($existingProduct) {
                $slug = $existingProduct->slug;
            } else {
                \App\Services\ProductDuplicateGuard::assertNotDuplicate($productName, 'aliexpress_product_id', $productId);
            }
            $isPlaceholder = \App\Services\ProductDuplicateGuard::isPlaceholderName($productName)
                || str_contains((string) ($aliData['mainImage'] ?? ''), 'images.unsplash.com')
                || $retailPrice <= 0;
            if ($isPlaceholder) {
                $status = 'draft';
            } elseif ($existingProduct?->status) {
                // Importing again never publishes a product that an admin took offline.
                $status = $existingProduct->status;
            }
            if ($isPlaceholder && $existingProduct
                && !\App\Services\ProductDuplicateGuard::isPlaceholderName((string) $existingProduct->name)) {
                // Keep the real name/description/images; only the status drops to draft.
                $productName = $existingProduct->name;
                $aliDescription = $existingProduct->description;
            } else {
                $aliDescription = \App\Services\ProductDescriptionFallback::ensure($productName,
                    (strlen(trim(strip_tags((string) ($aliData['description'] ?? '')))) >= 30 || !$existingProduct) ? ($aliData['description'] ?? '') : $existingProduct->description);
            }
            if ($retailPrice > 1000) \Illuminate\Support\Facades\Log::warning('High import price', ['price' => $retailPrice, 'name' => $productName]);

            // Preserve existing category on re-import, or use requested/fallback category
            $finalCategoryId = $categoryId ?: ($existingProduct?->category_id ?: (Category::first()?->id ?? 1));

            // Build variant_options JSON from variant attributes
            $optionsCollector = [];
            foreach (($aliData['variants'] ?? []) as $v) {
                if (empty($v['attributes']) || !is_array($v['attributes'])) {
                    continue;
                }
                foreach ($v['attributes'] as $optName => $optVal) {
                    $cleanOpt = trim((string) $optName);
                    $cleanVal = trim((string) $optVal);
                    if ($cleanOpt !== '' && $cleanVal !== '') {
                        $optionsCollector[$cleanOpt][$cleanVal] = true;
                    }
                }
            }
            $variantOptions = [];
            foreach ($optionsCollector as $optName => $valsMap) {
                $variantOptions[] = [
                    'name' => $optName,
                    'values' => array_values(array_keys($valsMap)),
                ];
            }

            $rawVariants = $aliData['variants'] ?? [];
            if (!empty($rawVariants)) {
                $productStock = array_sum(array_map(
                    fn($v) => isset($v['stock']) ? max(0, (int)$v['stock']) : $defaultStock,
                    $rawVariants
                ));
            } else {
                $productStock = isset($aliData['stock'])
                    ? max(0, (int)$aliData['stock'])
                    : $defaultStock;
            }

            $importedRating = min(5.0, max(0.0, round((float) ($aliData['rating'] ?? 0.0), 2)));
            $importedReviewCount = max(0, (int) ($aliData['review_count'] ?? 0));
            if ($existingProduct && $importedRating <= 0 && $importedReviewCount <= 0) {
                $importedRating = min(5.0, max(0.0, (float) ($existingProduct->imported_rating ?? 0.0)));
                $importedReviewCount = max(0, (int) ($existingProduct->imported_review_count ?? 0));
            }

            $productData = [
                'name' => $productName,
                'slug' => $slug,
                'sku' => str_starts_with((string)($aliData['spu'] ?? ''), 'ALI-') ? $aliData['spu'] : ('ALI-' . $productId),
                'description' => $aliDescription,
                'short_description' => Str::limit(strip_tags($aliDescription), 250),
                'cost_per_item' => $costPrice,
                'sync_markup_type' => $resolvedMarkupType,
                'sync_markup_value' => $resolvedMarkupValue,
                'price' => $retailPrice,
                'original_price' => $retailPrice,
                'stock_quantity' => $productStock,
                'category_id' => $finalCategoryId,
                'status' => $status,
                'rating' => $importedRating,
                'review_count' => $importedReviewCount,
                'imported_rating' => $importedRating,
                'imported_review_count' => $importedReviewCount,
                'import_source' => 'aliexpress',
                'variant_options' => !empty($variantOptions) ? $variantOptions : null,
                'aliexpress_product_id' => $productId,
                'aliexpress_url' => $aliData['productUrl'] ?? "https://www.aliexpress.com/item/{$productId}.html",
                'is_aliexpress_product' => true,
                'aliexpress_synced_at' => SyncClock::nowForDb(),
                'aliexpress_store_name' => $aliData['storeName'] ?? null,
            ];

            if ($existingProduct) {
                $existingProduct->update($productData);
                $product = $existingProduct;
                SyncPriceRule::dropSaleAfterImport($product, 'aliexpress', (string) $productId);
            } else {
                $product = Product::create($productData);
            }

            $product->recalculateRatingStats();

            // Sync Product Images
            $mainImage = $aliData['mainImage'] ?? null;
            $galleryImages = $aliData['images'] ?? [];
            $existingHasImages = $existingProduct && ProductImage::where('product_id', $product->id)->exists();

            if ($mainImage && !($isPlaceholder && $existingHasImages)) {
                // Delete old images if re-importing
                ProductImage::where('product_id', $product->id)->delete();

                ProductImage::create([
                    'product_id' => $product->id,
                    'image_path' => $mainImage,
                    'is_primary' => true,
                ]);

                foreach ($galleryImages as $img) {
                    if ($img !== $mainImage) {
                        ProductImage::create([
                            'product_id' => $product->id,
                            'image_path' => $img,
                            'is_primary' => false,
                        ]);
                    }
                }
            }

            // Sync Product Variants
            $rawVariants = $aliData['variants'] ?? [];
            if (!empty($rawVariants)) {
                $rows = [];
                foreach ($rawVariants as $index => $v) {
                    $rawVCost = $v['cost_price'] ?? null;
                    $vCostPrice = (is_numeric($rawVCost) && (float)$rawVCost > 0) ? (float)$rawVCost : $costPrice;
                    $vRetailPrice = ($resolvedMarkupType === 'fixed')
                        ? round(max(0, $vCostPrice + $resolvedMarkupValue), 2)
                        : round(max(0, $vCostPrice * (1 + ($resolvedMarkupValue / 100))), 2);
                    $attrs = is_array($v['attributes'] ?? null) ? $v['attributes'] : [];

                    $vStock = isset($v['stock']) ? max(0, (int)$v['stock']) : $defaultStock;
                    $rows[] = [
                        'generated_sku' => empty($v['sku_id']),
                        'combination_label' => $v['name'] ?? ('Option ' . ($index + 1)),
                        'sku' => $v['sku_id'] ?? ('ALI-' . $productId . '-' . ($index + 1)),
                        'price' => $vRetailPrice,
                        'stock' => $vStock,
                        'available_quantity' => $vStock,
                        'color' => $attrs['Color'] ?? $attrs['Colour'] ?? null,
                        'size' => $attrs['Size'] ?? null,
                        'image' => $v['image'] ?? null,
                        'aliexpress_sku_id' => $v['sku_id'] ?? null,
                        'aliexpress_variant_sku' => $v['sku_id'] ?? null,
                    ];
                }
                \App\Services\ImportedVariantWriter::save($product, $rows, 'aliexpress_sku_id');
            } else {
                // Ensure default variant exists if none from supplier
                if ($product->variants()->count() === 0) {
                    ProductVariant::create([
                        'product_id' => $product->id,
                        'combination_label' => 'Default',
                        'sku' => $product->sku,
                        'price' => $retailPrice,
                        'stock' => $product->stock_quantity,
                        'available_quantity' => $product->stock_quantity,
                    ]);
                } elseif ($product->variants()->count() === 1) {
                    // One option only: it must follow the product, or its old price and stock win below.
                    $product->variants()->first()->update(['price' => $retailPrice, 'stock' => $productStock, 'available_quantity' => $productStock]);
                }
            }

            $product->syncLowestVariantPrice();

            return $product->fresh(['images', 'variants']);
        });
    }
}
