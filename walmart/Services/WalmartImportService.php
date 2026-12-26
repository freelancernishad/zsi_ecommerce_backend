<?php

namespace Walmart\Services;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;
use Walmart\Exceptions\WalmartApiException;
use Walmart\Helpers\WalmartHelper;

class WalmartImportService
{
    public function __construct(
        protected WalmartAuthService $authService,
        protected WalmartApiService $apiService,
        protected WalmartProductService $productService,
        protected WalmartImageService $imageService,
        protected WalmartVariantService $variantService
    ) {
    }

    /**
     * Import or re-import a single Walmart product inside a database transaction.
     *
     * @param array{
     *   identifier_type?: string,
     *   markup_type?: ?string,
     *   markup_value?: ?float,
     *   profit_margin_percent?: ?float,
     *   fixed_markup_amount?: ?float,
     *   category_id?: ?int,
     *   default_stock?: ?int,
     *   status?: ?string,
     *   allow_reimport?: bool
     * } $options
     */
    public function importProduct(string $identifier, array $options = []): array
    {
        $settings = $this->authService->getConfiguration();
        $identifierType = (string) ($options['identifier_type'] ?? 'auto');
        $parsed = WalmartHelper::validateIdentifier($identifier, $identifierType);
        $lockKey = 'walmart_import_item:' . WalmartHelper::tenantKey() . ':' . sha1($parsed['value']);

        $lock = Cache::lock($lockKey, 60);
        if (!$lock->get()) {
            throw new WalmartApiException('An import for this Walmart item is already in progress. Please wait a moment.', 409, 'walmart');
        }

        try {
            $dto = $this->productService->getProductDetail($identifier, $identifierType);
            if ($dto->productId === '' || trim($dto->title) === '') {
                throw new WalmartApiException("Required fields (product ID and title) were missing for Walmart item: {$identifier}", 422, $dto->dataSource);
            }

            $itemId = $dto->productId;
            $existingProduct = Product::withTrashed()->where('walmart_item_id', $itemId)->first();
            $allowReimport = array_key_exists('allow_reimport', $options) ? (bool) $options['allow_reimport'] : true;

            if ($existingProduct && !$allowReimport) {
                return [
                    'duplicate' => true,
                    'action' => 'skipped_duplicate',
                    'message' => 'This Walmart item already exists in your store catalog.',
                    'product' => $existingProduct->fresh(['images', 'variants', 'brand', 'category']),
                    'warnings' => $dto->warnings,
                ];
            }

            $markupType = $this->resolveMarkupType($options, $existingProduct, $settings);
            $markupValue = $this->resolveMarkupValue($options, $markupType, $existingProduct, $settings);
            // Nothing or 0 chosen: importing again keeps the markup of the product.
            if ($existingProduct && $this->resolveMarkupValue($options, $markupType, null, []) == 0) {
                \App\Support\SyncPriceRule::start($existingProduct);
                if ($existingProduct->sync_markup_value !== null) {
                    $markupType = $existingProduct->sync_markup_type === 'fixed' ? 'fixed' : 'percentage';
                    $markupValue = (float) $existingProduct->sync_markup_value;
                }
            }
            $defaultStock = isset($options['default_stock']) && is_numeric($options['default_stock'])
                ? max(0, (int) $options['default_stock'])
                : max(0, (int) ($settings['default_stock'] ?? 0));

            $requestedStatus = (string) ($options['status'] ?? ($settings['default_status'] ?? 'draft'));
            if (!in_array($requestedStatus, ['published', 'draft'], true)) {
                $requestedStatus = 'draft';
            }

            $warnings = $dto->warnings;
            $costPrice = $dto->price;
            $retailPrice = WalmartHelper::calculateRetailPrice($costPrice, $markupType, $markupValue);

            if ($retailPrice === null) {
                if ($existingProduct && (float) $existingProduct->price > 0) {
                    $retailPrice = (float) $existingProduct->price;
                    $costPrice = $existingProduct->cost_per_item !== null ? (float) $existingProduct->cost_per_item : null;
                    $warnings[] = 'Supplier price unavailable on refresh; preserved existing store retail price.';
                } else {
                    $retailPrice = 0.0;
                    $requestedStatus = 'draft';
                    $warnings[] = 'Supplier price unavailable; product saved as Draft with $0.00 until pricing is verified.';
                }
            }

            $msrpRetail = ($dto->msrp !== null && $costPrice !== null && $dto->msrp > $costPrice)
                ? WalmartHelper::calculateRetailPrice($dto->msrp, $markupType, $markupValue)
                : null;
            $originalPrice = ($msrpRetail !== null && $msrpRetail > $retailPrice) ? $msrpRetail : $retailPrice;

            $product = DB::transaction(function () use (
                $dto,
                $existingProduct,
                $options,
                $settings,
                $markupType,
                $markupValue,
                $costPrice,
                $retailPrice,
                $originalPrice,
                $defaultStock,
                $requestedStatus,
                &$warnings
            ) {
                $isUpdate = $existingProduct !== null;
                if ($existingProduct && $existingProduct->trashed()) {
                    $existingProduct->restore();
                }

                // Preserve existing slug on re-import
                if ($existingProduct && !empty($existingProduct->slug)) {
                    $slug = $existingProduct->slug;
                } else {
                    $baseSlug = Str::limit(Str::slug($dto->title), 120, '');
                    if ($baseSlug === '') {
                        $baseSlug = 'walmart-item-' . $dto->productId;
                    }
                    $slug = $baseSlug;
                    $suffix = 1;
                    while (Product::withTrashed()->where('slug', $slug)->exists()) {
                        $slug = Str::limit($baseSlug, 110, '') . '-' . (++$suffix);
                    }
                }

                // Preserve existing category on re-import unless caller explicitly overrides it
                $explicitCategoryId = !empty($options['category_id']) ? (int) $options['category_id'] : null;
                if ($existingProduct && $explicitCategoryId === null && $existingProduct->category_id) {
                    $categoryId = (int) $existingProduct->category_id;
                } else {
                    $categoryId = $explicitCategoryId
                        ?: ($settings['default_category_id'] ?: null)
                        ?: (Category::query()->value('id') ?: 1);
                }

                $brandId = $this->resolveBrandId($dto->brand, $existingProduct);

                if ($dto->availability === false) {
                    $resolvedStock = 0;
                } elseif ($dto->stock !== null) {
                    $resolvedStock = max(0, $dto->stock);
                } elseif ($dto->availability === true) {
                    $resolvedStock = $defaultStock > 0 ? $defaultStock : 1;
                } else {
                    // Unavailable / unknown stock from API must NEVER fabricate stock
                    $resolvedStock = 0;
                }

                $basePayload = [
                    'price' => $retailPrice,
                    'original_price' => $originalPrice,
                    'cost_per_item' => $costPrice,
                    'sync_markup_type' => $markupType,
                    'sync_markup_value' => $markupValue,
                    'stock_quantity' => $resolvedStock,
                    'category_id' => $categoryId,
                    'import_source' => 'walmart',
                    'is_walmart_product' => true,
                    'walmart_item_id' => $dto->productId,
                    'walmart_product_url' => $dto->productUrl,
                    'walmart_upc' => $dto->upc ?: $dto->gtin,
                    'walmart_synced_at' => now(),
                ];

                if ($existingProduct) {
                    // On re-import, avoid overwriting customized customer-facing fields unnecessarily
                    $updatePayload = $basePayload;
                    if (trim((string) $existingProduct->name) === '') {
                        $updatePayload['name'] = $dto->title;
                    }
                    if (trim(strip_tags((string) $existingProduct->description)) === '' && !empty($dto->description)) {
                        $updatePayload['description'] = $dto->description;
                    }
                    if (trim((string) $existingProduct->short_description) === '' && !empty($dto->shortDescription)) {
                        $updatePayload['short_description'] = $dto->shortDescription;
                    }
                    if (empty($existingProduct->brand_id) && $brandId !== null) {
                        $updatePayload['brand_id'] = $brandId;
                    }
                    if (empty($existingProduct->barcode) && ($dto->upc || $dto->gtin)) {
                        $updatePayload['barcode'] = $dto->upc ?: $dto->gtin;
                    }
                    if ($retailPrice <= 0) {
                        $updatePayload['status'] = 'draft';
                    }

                    $existingProduct->update($updatePayload);
                    $product = $existingProduct;
                    \App\Support\SyncPriceRule::dropSaleAfterImport($product, 'walmart', (string) $dto->productId);
                } else {
                    \App\Services\ProductDuplicateGuard::assertNotDuplicate((string) $dto->title, 'walmart_item_id', $dto->productId);
                    if (\App\Services\ProductDuplicateGuard::isPlaceholderName($dto->title) || $retailPrice <= 0) $requestedStatus = 'draft';
                    $sku = $dto->sku ?: ('WMT-' . $dto->productId);
                    $createPayload = array_merge($basePayload, [
                        'name' => $dto->title,
                        'slug' => $slug,
                        'description' => \App\Services\ProductDescriptionFallback::ensure((string) $dto->title, $dto->description ?? '', array_filter([(string) ($dto->brand ?? '')])),
                        'short_description' => $dto->shortDescription ?: Str::limit(strip_tags((string) ($dto->description ?? '')), 250),
                        'sku' => $sku,
                        'barcode' => $dto->upc ?: $dto->gtin,
                        'brand_id' => $brandId,
                        'status' => $requestedStatus,
                        'rating' => $dto->rating !== null ? min(5.0, max(0.0, round($dto->rating, 2))) : 0,
                        'review_count' => $dto->reviewCount !== null ? max(0, $dto->reviewCount) : 0,
                        'is_physical' => true,
                    ]);
                    $product = Product::create($createPayload);
                }

                $provider = $this->apiService->resolveProvider();
                $imgResult = $this->imageService->syncProductImages($product, $dto, $provider, $settings);
                $warnings = array_merge($warnings, $imgResult['warnings']);

                $this->variantService->syncProductVariants(
                    $product,
                    $dto,
                    $retailPrice,
                    $markupType,
                    $markupValue,
                    $defaultStock
                );

                return $product;
            });

            return [
                'duplicate' => false,
                'action' => $existingProduct ? 'updated' : 'created',
                'message' => $existingProduct ? 'Walmart product re-imported and updated.' : 'Walmart product imported successfully.',
                'product' => $product->fresh(['images', 'variants', 'brand', 'category']),
                'warnings' => array_values(array_unique($warnings)),
                'data_source' => $dto->dataSource,
                'retrieved_at' => $dto->retrievedAt,
            ];
        } catch (Throwable $e) {
            Log::error('Walmart product import failed', WalmartHelper::redactForLogs([
                'tenant' => WalmartHelper::tenantKey(),
                'identifier' => $identifier,
                'error' => $e->getMessage(),
            ]));
            throw $e;
        } finally {
            optional($lock)->release();
        }
    }

    /**
     * Bulk import Walmart products individually with rate-limit delay and progress callback.
     */
    public function bulkImportProducts(array $identifiers, array $options = [], ?callable $onProgress = null): array
    {
        @set_time_limit(PHP_SAPI === 'cli' ? 0 : 600);

        $settings = $this->authService->getConfiguration();
        $delayMs = max(0, (int) ($settings['rate_limit_delay_ms'] ?? 1200));
        $imported = [];
        $errors = [];
        $total = count($identifiers);

        foreach (array_values($identifiers) as $index => $identifier) {
            if ($index > 0 && $delayMs > 0) {
                usleep($delayMs * 1000);
            }

            $itemInput = (string) $identifier;

            try {
                $res = $this->importProduct($itemInput, $options);
                $product = $res['product'];

                $itemResult = [
                    'product_id_or_url' => $itemInput,
                    'status' => 'completed',
                    'action' => $res['action'],
                    'product_id' => $product?->id,
                    'walmart_item_id' => $product?->walmart_item_id,
                    'name' => $product?->name,
                    'sku' => $product?->sku,
                    'price' => $product?->price,
                    'warnings' => $res['warnings'] ?? [],
                ];
                $imported[] = $itemResult;

                if (is_callable($onProgress)) {
                    $onProgress($index + 1, $total, $itemResult);
                }
            } catch (Throwable $e) {
                Log::warning('Walmart bulk import item failed', [
                    'tenant' => WalmartHelper::tenantKey(),
                    'identifier' => $itemInput,
                    'error' => $e->getMessage(),
                ]);

                $itemError = [
                    'product_id_or_url' => $itemInput,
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
            'successful' => count($imported),
            'failed' => count($errors),
            'imported_products' => $imported,
            'errors' => $errors,
        ];
    }

    protected function resolveMarkupType(array $options, ?Product $existing, array $settings): string
    {
        if (!empty($options['markup_type']) && in_array($options['markup_type'], ['percentage', 'fixed'], true)) {
            return (string) $options['markup_type'];
        }
        if ($existing && in_array($existing->sync_markup_type, ['percentage', 'fixed'], true)) {
            return (string) $existing->sync_markup_type;
        }
        return ($settings['default_markup_type'] ?? 'percentage') === 'fixed' ? 'fixed' : 'percentage';
    }

    protected function resolveMarkupValue(array $options, string $markupType, ?Product $existing, array $settings): float
    {
        if ($markupType === 'fixed' && array_key_exists('fixed_markup_amount', $options) && $options['fixed_markup_amount'] !== null) {
            return (float) $options['fixed_markup_amount'];
        }
        if (array_key_exists('markup_value', $options) && $options['markup_value'] !== null) {
            return (float) $options['markup_value'];
        }
        if ($markupType === 'percentage' && array_key_exists('profit_margin_percent', $options) && $options['profit_margin_percent'] !== null) {
            return (float) $options['profit_margin_percent'];
        }
        if ($existing && $existing->sync_markup_value !== null) {
            return (float) $existing->sync_markup_value;
        }
        return (float) ($settings['default_profit_margin'] ?? 0.0);
    }

    protected function resolveBrandId(?string $rawBrand, ?Product $existing): ?int
    {
        $clean = trim((string) $rawBrand);
        if ($clean === '' || in_array(strtolower($clean), ['generic', 'unknown', 'n/a', 'unbranded'], true)) {
            return $existing?->brand_id;
        }

        $brandName = Str::limit($clean, 180, '');
        $brandSlug = Str::slug($brandName);
        if ($brandSlug === '') {
            return $existing?->brand_id;
        }

        $brand = Brand::firstOrCreate(
            ['slug' => $brandSlug],
            ['name' => $brandName, 'status' => 'active']
        );

        return $brand->id;
    }
}
