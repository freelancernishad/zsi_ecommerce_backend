<?php

namespace Amazon\Services;

use App\Models\Brand;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ProductImage;
use App\Models\Category;
use App\Support\SyncClock;
use App\Support\SyncPriceRule;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Exception;
use Throwable;

class AmazonImportService
{
    protected AmazonScraperService $scraperService;

    /**
     * In-memory per-product variant change telemetry from the most recent import/sync.
     * Kept off Eloquent model attributes so $product->save() never tries to persist it to MySQL.
     *
     * @var array<int, array{added: array, soft_disabled: array, blank_image_variants: array}>
     */
    protected array $lastSyncVariantChanges = [];

    public function __construct(AmazonScraperService $scraperService)
    {
        $this->scraperService = $scraperService;
    }

    public function getLastSyncVariantChanges(int $productId): array
    {
        return $this->lastSyncVariantChanges[$productId] ?? [
            'added' => [],
            'soft_disabled' => [],
            'blank_image_variants' => [],
        ];
    }

    /**
     * Bulk import multiple Amazon Products into Laravel MySQL Database.
     */
    public function bulkImportAmazonProducts(
        array $asinsOrUrls,
        float $profitMarginPercent = 0.0,
        ?int $categoryId = null,
        int $defaultStock = 20,
        string $status = 'published',
        ?callable $onProgress = null,
        string $markupType = 'percentage',
        float $fixedMarkupAmount = 0.0
    ): array {
        @set_time_limit(PHP_SAPI === 'cli' ? 0 : 600);

        $importedProducts = [];
        $errors = [];
        $total = count($asinsOrUrls);

        foreach ($asinsOrUrls as $index => $item) {
            if ($index > 0) {
                usleep(1500000); // 1.5s delay between requests
            }

            try {
                $product = $this->importAmazonProduct(
                    $item,
                    $profitMarginPercent,
                    $categoryId,
                    $defaultStock,
                    $status,
                    $markupType,
                    $fixedMarkupAmount
                );

                $itemResult = [
                    'asin_or_url' => $item,
                    'status' => 'completed',
                    'product_id' => $product->id,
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
                    'asin_or_url' => $item,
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
     * Import or update an Amazon Product into Laravel MySQL Database.
     */
    public function importAmazonProduct(
        string $asinOrUrl,
        float $profitMarginPercent = 0.0,
        ?int $categoryId = null,
        int $defaultStock = 20,
        string $status = 'published',
        string $markupType = 'percentage',
        float $fixedMarkupAmount = 0.0,
        array $knownVariantAsins = []
    ): Product {
        // Load Site Settings for Amazon defaults
        $siteSettings = \App\Models\SiteSetting::where('group', 'amazon')->pluck('value', 'key')->toArray();
        if ($defaultStock == 20 && !empty($siteSettings['amazon_default_stock'])) {
            $defaultStock = (int) $siteSettings['amazon_default_stock'];
        }
        if ($status == 'published' && !empty($siteSettings['amazon_default_status'])) {
            $status = $siteSettings['amazon_default_status'];
        }
        $affiliateTag = $siteSettings['amazon_affiliate_tag'] ?? '';

        // Refuse a foreign link before paying for the page.
        AmazonMarketplace::assertStoreCurrency(AmazonMarketplace::currencyForUrl($asinOrUrl));

        if (empty($knownVariantAsins)) {
            $lookupAsin = $this->scraperService->extractAsin($asinOrUrl);
            if ($lookupAsin !== '') {
                $existingForAsins = Product::where('amazon_asin', $lookupAsin)->with('variants:id,product_id,amazon_asin')->first();
                if ($existingForAsins && $existingForAsins->variants->isNotEmpty()) {
                    $knownVariantAsins = $existingForAsins->variants->pluck('amazon_asin')->filter()->unique()->values()->all();
                }
            }
        }

        $amazonData = $this->scraperService->getProductDetail($asinOrUrl, $knownVariantAsins);

        return $this->persistNormalizedProduct(
            $amazonData,
            $asinOrUrl,
            $profitMarginPercent,
            $categoryId,
            $defaultStock,
            $status,
            $markupType,
            $fixedMarkupAmount
        );
    }

    /**
     * Find an existing non-deleted Amazon product in the store that already owns $asinOrUrl
     * either as its primary amazon_asin or as one of its variant amazon_asins.
     */
    public function findExistingProductByAsin(string $asinOrUrl, array $extraVariantAsins = []): ?Product
    {
        $asin = strtoupper(trim($this->scraperService->extractAsin($asinOrUrl)));
        if ($asin === '' && preg_match('/^[A-Z0-9]{10}$/', strtoupper(trim($asinOrUrl)))) {
            $asin = strtoupper(trim($asinOrUrl));
        }

        $candidateAsins = array_values(array_unique(array_filter(array_map(
            static fn ($a) => strtoupper(trim((string) $a)),
            array_merge($asin !== '' ? [$asin] : [], $extraVariantAsins)
        ))));

        if (empty($candidateAsins)) {
            return null;
        }

        // 1. Direct primary product match
        if ($asin !== '') {
            $direct = Product::where('amazon_asin', $asin)->first();
            if ($direct) {
                return $direct;
            }
        }

        // 2. Existing product that already owns this ASIN (or a sibling ASIN) as a variant
        $owner = Product::where('is_amazon_product', true)
            ->whereHas('variants', fn ($q) => $q->whereIn('amazon_asin', $candidateAsins))
            ->orderBy('id')
            ->first();

        if ($owner) {
            return $owner;
        }

        // 3. Fallback: any candidate ASIN is already a primary product ASIN
        return Product::whereIn('amazon_asin', $candidateAsins)->orderBy('id')->first();
    }

    /**
     * Build a structured duplicate-product info payload with admin & storefront links.
     */
    public function formatExistingProductNotice(Product $existing): array
    {
        return [
            'id' => $existing->id,
            'name' => $existing->name,
            'slug' => $existing->slug,
            'sku' => $existing->sku,
            'amazon_asin' => $existing->amazon_asin,
            'admin_url' => "/products/view/{$existing->id}",
            'edit_url' => "/products/edit/{$existing->id}",
        ];
    }

    /**
     * Persist an already-normalized Amazon product payload into the local database.
     */
    public function persistNormalizedProduct(
        array $amazonData,
        string $asinOrUrl = '',
        float $profitMarginPercent = 0.0,
        ?int $categoryId = null,
        int $defaultStock = 20,
        string $status = 'published',
        string $markupType = 'percentage',
        float $fixedMarkupAmount = 0.0
    ): Product {
        $siteSettings = \App\Models\SiteSetting::where('group', 'amazon')->pluck('value', 'key')->toArray();
        if ($defaultStock == 20 && !empty($siteSettings['amazon_default_stock'])) {
            $defaultStock = (int) $siteSettings['amazon_default_stock'];
        }
        if ($status == 'published' && !empty($siteSettings['amazon_default_status'])) {
            $status = $siteSettings['amazon_default_status'];
        }
        $affiliateTag = $siteSettings['amazon_affiliate_tag'] ?? '';

        if (empty($amazonData) || empty($amazonData['title'])) {
            throw new Exception("Product details not found or title empty for Amazon item: {$asinOrUrl}");
        }

        AmazonMarketplace::assertStoreCurrency(
            AmazonMarketplace::currencyCode($amazonData['currency'] ?? null)
                ?? AmazonMarketplace::currencyForUrl($amazonData['url'] ?? null)
                ?? AmazonMarketplace::currencyForUrl($asinOrUrl)
                ?? 'USD'
        );

        $sanitizedMainTitle = app(\App\Services\AmazonVariantTitleResolver::class)
            ->sanitizeAmazonTitle((string) $amazonData['title']);
        if ($sanitizedMainTitle !== '') {
            $amazonData['title'] = $sanitizedMainTitle;
        }

        return DB::transaction(function () use ($asinOrUrl, $amazonData, $profitMarginPercent, $categoryId, $defaultStock, $status, $affiliateTag, $markupType, $fixedMarkupAmount) {
            $asin = $amazonData['asin'] ?? $this->scraperService->extractAsin($asinOrUrl);
            $costPrice = (float) ($amazonData['price'] ?? 0.0);

            if ($costPrice <= 0 && !empty($amazonData['variants']) && is_array($amazonData['variants'])) {
                $positiveVarPrices = array_values(array_filter(array_map(
                    fn($v) => (float) ($v['price'] ?? 0.0),
                    $amazonData['variants']
                ), fn($p) => $p > 0));
                if (!empty($positiveVarPrices)) {
                    $costPrice = min($positiveVarPrices);
                }
            }

            if ($costPrice <= 0) {
                throw new Exception("Unable to extract a valid price from Amazon for ASIN {$asin}. The product may be out of stock or currently unavailable.");
            }

            $existingAmazonProduct = Product::where('amazon_asin', $asin)->first();
            // No margin chosen: keep the one saved on the product.
            $given = $markupType === 'fixed' ? $fixedMarkupAmount : $profitMarginPercent;
            $priceRule = null;
            if ($existingAmazonProduct) {
                $costs = [];
                foreach ((array) ($amazonData['variants'] ?? []) as $v) {
                    $costs[strtoupper(trim((string) ($v['asin'] ?? $asin)))] = (float) ($v['price'] ?? 0);
                }
                $priceRule = SyncPriceRule::startForAmazon($existingAmazonProduct, $costs, $costPrice, $given == 0);
            }
            if ($given == 0 && $existingAmazonProduct && $existingAmazonProduct->sync_markup_value !== null) {
                $markupType = $existingAmazonProduct->sync_markup_type === 'fixed' ? 'fixed' : 'percentage';
                $fixedMarkupAmount = $markupType === 'fixed' ? (float) $existingAmazonProduct->sync_markup_value : 0.0;
                $profitMarginPercent = $markupType === 'fixed' ? 0.0 : (float) $existingAmazonProduct->sync_markup_value;
            }
            // The default margin is only for new products. A re-sync keeps the markup saved on the product, also 0 or below.
            if ($existingAmazonProduct?->sync_markup_value === null && (($markupType === 'fixed' && $fixedMarkupAmount <= 0) || ($markupType !== 'fixed' && $profitMarginPercent <= 0))) {
                $markupType = 'percentage'; $db = \App\Models\SiteSetting::getValue('default_markup_percent', 20);
                $profitMarginPercent = is_numeric($db) && (float) $db > 0 ? (float) $db : 20.0;
            }
            if ($markupType === 'fixed') {
                $salePrice = round(max(0.01, $costPrice + $fixedMarkupAmount), 2);
            } else {
                $salePrice = round(max(0.01, $costPrice * (1 + ($profitMarginPercent / 100))), 2);
            }

            if ($priceRule && empty($amazonData['variants'])) {
                $salePrice = $priceRule->check((float) $existingAmazonProduct->price, $salePrice, $costPrice, (string) $asin);
            }

            $listCost = (float) ($amazonData['list_price'] ?? 0.0);
            if ($listCost > $costPrice) {
                $originalPrice = ($markupType === 'fixed')
                    ? round($listCost + $fixedMarkupAmount, 2)
                    : round($listCost * (1 + ($profitMarginPercent / 100)), 2);
            } else {
                $originalPrice = $salePrice;
            }
            // Ensure Regular/Compare-at price is never below Cost (e.g. when store uses negative fixed discount like -$1.00)
            if ($originalPrice < $costPrice) {
                $originalPrice = round($costPrice, 2);
            }

            if (!$existingAmazonProduct) \App\Services\ProductDuplicateGuard::assertNotDuplicate((string) ($amazonData['title'] ?? ''), 'amazon_asin', $asin);

            // Preserve existing slug when updating, or generate safe & unique slug
            if ($existingAmazonProduct && !empty($existingAmazonProduct->slug)) {
                $slug = $existingAmazonProduct->slug;
            } else {
                $titleName = $amazonData['title'] ?? ('amazon-product-' . $asin);
                $baseSlug = Str::limit(Str::slug($titleName), 120, '');
                $slug = $baseSlug;

                while (Product::where('slug', $slug)->where('amazon_asin', '!=', $asin)->exists()) {
                    $slug = $baseSlug . '-' . Str::random(6);
                }
            }

            // Preserve existing category on re-import if caller omitted categoryId
            $targetCategoryId = $categoryId
                ?: ($existingAmazonProduct?->category_id)
                ?: (Category::query()->value('id') ?: 1);

            // Resolve Brand entity from payload (brand/specs/byline/manufacturer) or known-brand title prefix
            $brandId = $this->resolveBrandId($amazonData, $existingAmazonProduct);

            // Build JSON variant options array
            $variantOptions = $this->buildVariantOptions($amazonData);

            // Build Amazon URL with Affiliate Tag if configured
            $amazonUrl = $amazonData['url'] ?? "https://www.amazon.com/dp/{$asin}";
            if (!empty($affiliateTag)) {
                $separator = str_contains($amazonUrl, '?') ? '&' : '?';
                if (!str_contains($amazonUrl, 'tag=')) {
                    $amazonUrl .= "{$separator}tag=" . urlencode($affiliateTag);
                }
            }

            // Create or Update Product in DB
            $resolvedMarkupType = ($markupType === 'fixed') ? 'fixed' : 'percentage';
            $resolvedMarkupValue = $resolvedMarkupType === 'fixed' ? $fixedMarkupAmount : $profitMarginPercent;

            $realProductStock = $defaultStock;
            if (!empty($amazonData['variants']) && is_array($amazonData['variants'])) {
                $realProductStock = array_sum(array_map(function ($v) use ($defaultStock) {
                    if (isset($v['available']) && $v['available'] === false) return 0;
                    return isset($v['stock']) && is_numeric($v['stock']) ? max(0, (int)$v['stock']) : $defaultStock;
                }, $amazonData['variants']));
            } elseif (isset($amazonData['available']) && $amazonData['available'] === false) {
                $realProductStock = 0;
            } elseif (isset($amazonData['stock']) && is_numeric($amazonData['stock'])) {
                $realProductStock = max(0, (int)$amazonData['stock']);
            }

            $scrapedRating = min(5.0, max(0.0, round((float) ($amazonData['rating'] ?? 0.0), 2)));
            $scrapedReviewCount = max(0, (int) ($amazonData['review_count'] ?? 0));
            // Update rating & review_count from live payload whenever present; preserve existing if scrape omitted them
            $rating = $scrapedRating > 0 ? $scrapedRating : (float) ($existingAmazonProduct?->imported_rating ?? $existingAmazonProduct?->rating ?? 0.0);
            $reviewCount = $scrapedReviewCount > 0 ? $scrapedReviewCount : (int) ($existingAmazonProduct?->imported_review_count ?? $existingAmazonProduct?->review_count ?? 0);

            $sanitizer = app(\App\Services\AmazonContentSanitizer::class);
            $cleanDescription = $sanitizer->sanitizeDescriptionForProduct(
                $amazonData['description'] ?? '',
                (string) ($amazonData['title'] ?? '')
            );
            // Strip Amazon A+ storefront nav blocks ("From the brand ... Visit the Store ...")
            $cleanDescription = trim((string) preg_replace(
                '/<div\b[^>]*>\s*From\s+the\s+brand\b[\s\S]*?Visit\s+the\s+Store[\s\S]*?<\/div>/i',
                '',
                $cleanDescription
            ));
            $cleanDescription = \App\Services\ProductDescriptionFallback::ensure((string) ($amazonData['title'] ?? ''), $cleanDescription);

            // Build properly spaced short/SEO description (bullet-separated, decoded entities, sentence/word boundary)
            $plainForShort = (string) preg_replace('/<h[1-6]\b[^>]*>\s*About\s+this\s+item\s*<\/h[1-6]>/i', '', $cleanDescription);
            $plainForShort = (string) preg_replace('/<\/li>\s*<li\b[^>]*>/i', ' · ', $plainForShort);
            $plainForShort = (string) preg_replace('/<\/(?:li|p|div|h[1-6]|tr)>/i', ' ', $plainForShort);
            $plainForShort = (string) preg_replace('/<br\s*\/?>/i', ' ', $plainForShort);
            $plainForShort = html_entity_decode(html_entity_decode(strip_tags($plainForShort), ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $plainForShort = trim((string) preg_replace('/^\s*About\s+this\s+item\s*:?\s*/i', '', $plainForShort));
            $plainForShort = trim((string) preg_replace('/\s+/', ' ', $plainForShort));

            $truncateAtBoundary = static function (string $text, int $maxLen): string {
                $clean = trim($text);
                if (mb_strlen($clean) <= $maxLen) {
                    return $clean;
                }
                $slice = mb_substr($clean, 0, $maxLen);
                // Prefer ending at a clean sentence boundary if >= 65% of budget
                if (preg_match('/^(.+[\.\!\?])(?:\s|$)/u', $slice, $sm) && mb_strlen($sm[1]) >= (int) ($maxLen * 0.65)) {
                    return trim($sm[1]);
                }
                // Otherwise end at the last word boundary (never cut mid-word)
                $lastSpace = mb_strrpos($slice, ' ');
                if ($lastSpace !== false && $lastSpace >= (int) ($maxLen * 0.5)) {
                    $slice = mb_substr($slice, 0, $lastSpace);
                }
                return rtrim($slice, " \t\n\r\0\x0B,;:-·");
            };

            $shortDescAuto = $plainForShort !== '' ? $truncateAtBoundary($plainForShort, 160) : null;

            // Sanitize parent product weight so bogus tiny placeholders (e.g. "0.01 oz" on #4611)
            // are explicitly cleared instead of persisted or carried over from stale DB values.
            $sanitizedParentWeight = $amazonData['weight'] ?? null;
            $sanitizedParentWeightUnit = $amazonData['weight_unit'] ?? 'kg';
            if ($sanitizedParentWeight !== null && is_numeric($sanitizedParentWeight)) {
                $parentWeightStr = trim((string) $sanitizedParentWeight) . ' ' . $sanitizedParentWeightUnit;
                $checkedParentWeight = $sanitizer->sanitizeVariantWeight(
                    $parentWeightStr,
                    '',
                    (string) ($amazonData['title'] ?? '')
                );
                if ($checkedParentWeight === null) {
                    $sanitizedParentWeight = null;
                }
            }

            $productPayload = [
                'name' => $amazonData['title'],
                'slug' => $slug,
                'description' => $cleanDescription,
                'short_description' => $shortDescAuto ?? Str::limit($plainForShort, 160),
                'price' => $salePrice,
                'original_price' => $originalPrice,
                'cost_per_item' => $costPrice,
                'sync_markup_type' => $resolvedMarkupType,
                'sync_markup_value' => $resolvedMarkupValue,
                'sku' => $amazonData['sku'] ?? ("AMZ-" . $asin),
                'barcode' => $amazonData['barcode'] ?? ($existingAmazonProduct?->barcode ?: null),
                'stock_quantity' => $realProductStock,
                'category_id' => $targetCategoryId,
                'brand_id' => $brandId,
                // Importing again never publishes a product that an admin took offline.
                'status' => $existingAmazonProduct?->status ?: (in_array($status, ['published', 'draft']) ? $status : 'published'),
                'rating' => $rating,
                'review_count' => $reviewCount,
                'imported_rating' => $rating,
                'imported_review_count' => $reviewCount,
                'weight' => $sanitizedParentWeight,
                'weight_unit' => $sanitizedParentWeightUnit,
                'width' => $amazonData['width'] ?? null,
                'width_unit' => $amazonData['width_unit'] ?? 'in',
                'height' => $amazonData['height'] ?? null,
                'height_unit' => $amazonData['height_unit'] ?? 'in',
                'variant_options' => $variantOptions,
                'is_physical' => array_key_exists('is_physical', $amazonData) ? (bool) $amazonData['is_physical'] : true,
                'is_amazon_product' => true,
                'import_source' => 'amazon',
                'amazon_asin' => $asin,
                'amazon_url' => $amazonUrl,
                'amazon_synced_at' => SyncClock::nowForDb(),
            ];

            try {
                $product = Product::updateOrCreate(['amazon_asin' => $asin], $productPayload);
            } catch (\Illuminate\Database\QueryException $e) {
                // If duplicate product, slug or SKU collision occurs, update existing product & mark SUCCESS
                $existingProduct = Product::where('amazon_asin', $asin)
                    ->orWhere('sku', $productPayload['sku'])
                    ->first();

                if ($existingProduct) {
                    $existingProduct->update([
                        'name' => $amazonData['title'],
                        'description' => $productPayload['description'],
                        'short_description' => $productPayload['short_description'],
                        'price' => $salePrice,
                        'original_price' => $originalPrice,
                        'cost_per_item' => $costPrice,
                        'sync_markup_type' => $resolvedMarkupType,
                        'sync_markup_value' => $resolvedMarkupValue,
                        'stock_quantity' => $realProductStock,
                        'brand_id' => $brandId ?: $existingProduct->brand_id,
                        'rating' => $rating,
                        'review_count' => $reviewCount,
                        'imported_rating' => $rating,
                        'imported_review_count' => $reviewCount,
                        'weight' => $productPayload['weight'],
                        'weight_unit' => $productPayload['weight_unit'],
                        'width' => $productPayload['width'] ?? $existingProduct->width,
                        'width_unit' => $productPayload['width_unit'],
                        'height' => $productPayload['height'] ?? $existingProduct->height,
                        'height_unit' => $productPayload['height_unit'],
                        'variant_options' => $variantOptions ?? $existingProduct->variant_options,
                        'is_physical' => $productPayload['is_physical'],
                        'is_amazon_product' => true,
                        'import_source' => 'amazon',
                        'amazon_asin' => $asin,
                        'amazon_synced_at' => SyncClock::nowForDb(),
                    ]);
                    $product = $existingProduct;
                } else {
                    $productPayload['slug'] = Str::limit($slug, 90, '') . '-' . uniqid() . '-' . rand(100, 999);
                    $product = Product::create($productPayload);
                }
            }

            $product->recalculateRatingStats();

            // Import Product Images (skip delete/recreate if identical)
            if (!empty($amazonData['images']) && is_array($amazonData['images'])) {
                $newImgPaths = array_values(array_filter($amazonData['images'], fn($u) => !empty($u)));
                $existingImgPaths = $product->images()->orderBy('id')->pluck('image_path')->all();

                if ($existingImgPaths !== $newImgPaths) {
                    $product->images()->delete();
                    foreach ($newImgPaths as $index => $imgUrl) {
                        ProductImage::create([
                            'product_id' => $product->id,
                            'image_path' => $imgUrl,
                            'is_primary' => $index === 0,
                        ]);
                    }
                }
            }

            // Import or Update Variants in-place (preserves variant IDs in carts/wishlists and avoids churn)
            if (!empty($amazonData['variants']) && is_array($amazonData['variants'])) {
                $existingVariants = $product->variants()->get();
                $byAsin = [];
                $bySku = [];
                $byLabel = [];
                foreach ($existingVariants as $ev) {
                    if (!empty($ev->amazon_asin)) {
                        $byAsin[strtoupper(trim((string) $ev->amazon_asin))][] = $ev;
                    }
                    if (!empty($ev->sku)) {
                        $bySku[(string) $ev->sku] = $ev;
                    }
                    if (!empty($ev->combination_label)) {
                        $byLabel[strtolower(trim((string) $ev->combination_label))] = $ev;
                    }
                }

                $titleResolver = app(\App\Services\AmazonVariantTitleResolver::class);
                $siblingDims = [];
                if (is_array($variantOptions)) {
                    foreach ($variantOptions as $vo) {
                        if (!empty($vo['values']) && is_array($vo['values'])) {
                            $siblingDims[] = array_map('strval', $vo['values']);
                        }
                    }
                }
                $fallbackProductImage = !empty($amazonData['images'][0]) ? trim((string) $amazonData['images'][0]) : null;

                $hasVariantCol = static function (string $col): bool {
                    static $cache = [];
                    $db = (string) config('database.connections.mysql.database', 'default');
                    $key = $db . ':' . $col;
                    if (!array_key_exists($key, $cache)) {
                        try {
                            $cache[$key] = \Illuminate\Support\Facades\Schema::hasColumn('product_variants', $col);
                        } catch (\Throwable) {
                            $cache[$key] = false;
                        }
                    }
                    return $cache[$key];
                };
                $hasVariantImagesCol = $hasVariantCol('images');
                $hasVariantDescriptionCol = $hasVariantCol('description');
                $hasVariantAplusCol = $hasVariantCol('aplus_description');
                $hasVariantRatingCol = $hasVariantCol('rating');
                $hasVariantReviewCountCol = $hasVariantCol('review_count');
                $hasVariantRatingScopeCol = $hasVariantCol('rating_scope');
                $hasVariantAvailTextCol = $hasVariantCol('availability_text');
                $hasVariantWeightCol = $hasVariantCol('weight');
                $hasVariantDimsCol = $hasVariantCol('dimensions');
                $hasVariantLastSyncedCol = $hasVariantCol('last_synced_at');

                $keptIds = [];
                $addedVariants = [];
                $softDisabledVariants = [];
                $blankImageVariants = [];
                $deferredVariants = [];
                foreach ($amazonData['variants'] as $v) {
                    $vCost = (float) ($v['price'] ?? $costPrice);
                    if ($markupType === 'fixed') {
                        $vPrice = round(max(0.01, $vCost + $fixedMarkupAmount), 2);
                    } else {
                        $vPrice = round(max(0.01, $vCost * (1 + ($profitMarginPercent / 100))), 2);
                    }
                    $vLabel = $v['title'] ?? 'Default Title';
                    $vSku = $v['sku'] ?? ($product->sku . '-' . ($v['id'] ?? Str::random(4)));
                    $vStock = (isset($v['available']) && $v['available'] === false)
                        ? 0
                        : (isset($v['stock']) && is_numeric($v['stock']) ? max(0, (int)$v['stock']) : $defaultStock);

                    // Never create a brand-new $0.00 ghost variant when Amazon has no active offer ($vCost <= 0 && $vStock <= 0)
                    $isNoOfferZeroPrice = ($vCost <= 0 && $vStock <= 0);
                    if ($vPrice <= 0 && $vStock > 0) {
                        $vPrice = $salePrice;
                    } elseif ($isNoOfferZeroPrice) {
                        $vPrice = 0.0;
                    }

                    $isDefaultPlaceholder = in_array(strtolower(trim($vLabel)), ['default', 'default title', 'default variant', 'one size'], true);
                    $rawColorCandidate = $v['attributes']['Color'] ?? $v['attributes']['Colour'] ?? null;
                    if ($rawColorCandidate === null && !empty($v['attributes']) && is_array($v['attributes'])) {
                        foreach ($v['attributes'] as $attrK => $attrV) {
                            if ($sanitizer->isColorAttributeName((string) $attrK)) {
                                $rawColorCandidate = (string) $attrV;
                                break;
                            }
                        }
                    }
                    $vColor = ($rawColorCandidate !== null && $sanitizer->isGenuineColorValue((string) $rawColorCandidate))
                        ? trim((string) $rawColorCandidate)
                        : null;
                    $vAsin = $v['asin'] ?? $asin;
                    $vAsinKey = strtoupper(trim((string) $vAsin));

                    $vOptionVals = !empty($v['attributes']) && is_array($v['attributes'])
                        ? array_values(array_filter(array_map('strval', $v['attributes'])))
                        : ($isDefaultPlaceholder ? [] : array_map('trim', preg_split('/\s+\/\s+|\s+\|\s+/', (string) $vLabel)));

                    $rawProductTitle = !empty($v['product_title']) ? trim((string) $v['product_title']) : null;
                    $resolvedTitle = $titleResolver->resolve(
                        $rawProductTitle,
                        (string) ($amazonData['title'] ?? $product->name ?? ''),
                        $vOptionVals,
                        $siblingDims
                    );
                    $vProductTitle = $resolvedTitle['title'] !== ''
                        ? Str::limit($resolvedTitle['title'], 500, '')
                        : null;

                    $vImages = [];
                    if (!empty($v['images']) && is_array($v['images'])) {
                        foreach ($v['images'] as $gImg) {
                            $gUrl = is_string($gImg) ? trim($gImg) : '';
                            if ($gUrl !== '' && str_starts_with($gUrl, 'http')) {
                                $vImages[] = $gUrl;
                            }
                        }
                    }

                    $vImage = !empty($v['image']) ? trim((string) $v['image']) : null;
                    $isLowResThumb = static fn (?string $u): bool => $u !== null && (bool) preg_match('/_S[XY]\d{2,3}_|_AC_US\d+_/i', $u);
                    $canonImg = static fn (?string $u): string => $u
                        ? (string) preg_replace('/\._[^\/.]+_\.(jpg|jpeg|png|webp)$/i', '.$1', strtolower(explode('?', $u)[0]))
                        : '';

                    // Prefer child-ASIN gallery[0] over stale/parent-inherited or low-res twister swatch thumbnails
                    if (!empty($vImages) && empty($v['asin_mismatch'])) {
                        $vImageIsStaleOrThumb = $vImage === null
                            || $vImage === ''
                            || $isLowResThumb($vImage)
                            || ($fallbackProductImage !== null && $vAsin !== $asin && $canonImg($vImage) === $canonImg($fallbackProductImage));
                        if ($vImageIsStaleOrThumb) {
                            $vImage = $vImages[0];
                        }
                    }

                    $sourceImageWasBlank = ($vImage === null || $vImage === '');
                    if ($sourceImageWasBlank) {
                        $vImage = $fallbackProductImage;
                    }
                    if ($vImage === null || $vImage === '') {
                        $blankImageVariants[] = [
                            'asin' => $vAsin,
                            'sku' => $vSku,
                            'label' => $vLabel,
                        ];
                    }

                    $vSize = $v['attributes']['Size'] ?? $v['attributes']['size'] ?? null;
                    if (empty($vSize) && !empty($v['attributes']) && is_array($v['attributes'])) {
                        foreach ($v['attributes'] as $attrK => $attrV) {
                            $cleanAttrV = trim((string) $attrV);
                            if ($cleanAttrV !== '' && (
                                stripos((string) $attrK, 'size') !== false ||
                                preg_match('/\b(?:fl\s*oz|oz|ounces?|ml|liters?|size\s*\d+|newborn|preemie|small|medium|large|x-?large)\b|\d+\'\s*[x×]\s*\d+\'/i', $cleanAttrV)
                            )) {
                                $vSize = $cleanAttrV;
                                break;
                            }
                        }
                    }
                    if (empty($vSize) && str_contains((string) $vLabel, ' / ')) {
                        foreach (explode(' / ', (string) $vLabel) as $seg) {
                            $seg = trim($seg);
                            if ($seg !== '' && preg_match('/\b(?:fl\s*oz|oz|ounces?|ml|liters?|size\s*\d+|newborn|preemie|small|medium|large|x-?large)\b|\d+\'\s*[x×]\s*\d+\'/i', $seg)) {
                                $vSize = $seg;
                                break;
                            }
                        }
                    }

                    if (
                        !empty($vImage)
                        && str_starts_with((string) $vImage, 'http')
                        && !$isLowResThumb($vImage)
                        && !in_array($vImage, $vImages, true)
                    ) {
                        $alreadyCanon = false;
                        $vImageCanon = $canonImg($vImage);
                        foreach ($vImages as $existingG) {
                            if ($canonImg($existingG) === $vImageCanon) {
                                $alreadyCanon = true;
                                break;
                            }
                        }
                        if (!$alreadyCanon) {
                            array_unshift($vImages, (string) $vImage);
                        }
                    }
                    $vImages = array_slice(array_values(array_unique($vImages)), 0, 8);

                    $payload = [
                        'combination_label' => $vLabel,
                        'title' => $vProductTitle,
                        'price' => $vPrice,
                        'discount_price' => null,
                        'sku' => $vSku,
                        'stock' => $vStock,
                        'available_quantity' => $vStock,
                        'color' => $vColor,
                        'size' => $vSize,
                        'image' => $vImage,
                        'amazon_asin' => $vAsin,
                        'amazon_variant_sku' => $vSku,
                    ];
                    if ($hasVariantImagesCol) {
                        $payload['images'] = !empty($vImages) ? $vImages : null;
                    }
                    if ($hasVariantDescriptionCol) {
                        if (!empty($v['asin_mismatch'])) {
                            // Never retain or copy parent/sibling description on an ASIN-mismatched redirect
                            $payload['description'] = null;
                        } elseif (!empty($v['description']) && is_string($v['description'])) {
                            $vCleanDesc = $sanitizer->sanitizeDescriptionForProduct(
                                (string) $v['description'],
                                (string) ($vProductTitle ?: $amazonData['title'] ?? '')
                            );
                            if ($vCleanDesc !== '') {
                                $payload['description'] = $vCleanDesc;
                            }
                        }
                    }
                    if ($hasVariantAplusCol && !empty($v['aplus_description']) && is_string($v['aplus_description'])) {
                        $payload['aplus_description'] = trim(\App\Services\HtmlSanitizer::clean($v['aplus_description']));
                    }
                    if ($hasVariantRatingCol && isset($v['rating']) && is_numeric($v['rating']) && (float) $v['rating'] > 0) {
                        $payload['rating'] = round((float) $v['rating'], 2);
                    }
                    if ($hasVariantReviewCountCol && isset($v['review_count']) && is_numeric($v['review_count'])) {
                        $payload['review_count'] = max(0, (int) $v['review_count']);
                    }
                    if ($hasVariantRatingScopeCol && isset($v['rating_scope']) && in_array($v['rating_scope'], ['variant', 'parent'], true)) {
                        $payload['rating_scope'] = $v['rating_scope'];
                    }
                    if ($hasVariantAvailTextCol && !empty($v['availability_text']) && is_string($v['availability_text'])) {
                        $payload['availability_text'] = Str::limit(trim((string) $v['availability_text']), 255, '');
                    }
                    $sanitizedWeight = null;
                    if ($hasVariantWeightCol) {
                        $rawWt = (!empty($v['weight']) && is_string($v['weight'])) ? trim((string) $v['weight']) : null;
                        $sanitizedWeight = $sanitizer->sanitizeVariantWeight(
                            $rawWt,
                            (string) ($vSize ?: $vLabel),
                            (string) ($vProductTitle ?: $amazonData['title'] ?? '')
                        );
                        // Explicitly clear bogus weights (e.g. 0.01 oz clippers #412, 1.12 oz 30-pack pads #391) on resync
                        $payload['weight'] = $sanitizedWeight !== null ? Str::limit($sanitizedWeight, 64, '') : null;
                    }
                    if ($hasVariantDimsCol && !empty($v['dimensions']) && is_string($v['dimensions'])) {
                        $sanitizedDims = $sanitizer->sanitizeVariantDimensions(
                            trim((string) $v['dimensions']),
                            $sanitizedWeight,
                            (string) ($vProductTitle ?: $amazonData['title'] ?? '')
                        );
                        $payload['dimensions'] = $sanitizedDims !== null ? Str::limit($sanitizedDims, 128, '') : null;
                    }
                    if ($hasVariantLastSyncedCol && empty($v['preserve_stock_on_error'])) {
                        $payload['last_synced_at'] = \App\Support\SyncClock::nowForDb();
                    }

                    $matched = null;
                    if (!empty($byAsin[$vAsinKey])) {
                        foreach ($byAsin[$vAsinKey] as $candidate) {
                            if (!in_array($candidate->id, $keptIds, true)) {
                                $matched = $candidate;
                                break;
                            }
                        }
                    }
                    if (!$matched && isset($bySku[$vSku]) && !in_array($bySku[$vSku]->id, $keptIds, true)) {
                        $matched = $bySku[$vSku];
                    }
                    $labelKey = strtolower(trim((string) $vLabel));
                    if (!$matched && $labelKey !== '' && isset($byLabel[$labelKey]) && !in_array($byLabel[$labelKey]->id, $keptIds, true)) {
                        $matched = $byLabel[$labelKey];
                    }

                    if ($matched) {
                        // Transient scrape failure (503 dogs page / captcha / timeout):
                        // preserve existing price, stock, and availability instead of falsely marking Out of Stock.
                        if (!empty($v['preserve_stock_on_error'])) {
                            $payload['price'] = (float) ($matched->price ?? $payload['price']);
                            $payload['stock'] = (int) ($matched->stock ?? $matched->available_quantity ?? 0);
                            $payload['available_quantity'] = $payload['stock'];
                            if ($hasVariantAvailTextCol && !empty($matched->availability_text)) {
                                $payload['availability_text'] = $matched->availability_text;
                            }
                        } elseif ($isNoOfferZeroPrice) {
                            // Guard against $0.00 sellable/ghost variants when Amazon has no current offer:
                            // - If the variant previously had a valid positive price, keep it at stock=0 with its last known price.
                            // - If it had NO valid price (already $0.00) and still has no Amazon offer, soft-delete it so no $0.00 variant remains.
                            $existingPrice = (float) ($matched->price ?? 0);
                            if ($existingPrice > 0) {
                                $payload['price'] = $existingPrice;
                                $payload['stock'] = 0;
                                $payload['available_quantity'] = 0;
                            } else {
                                $matched->update(['stock' => 0, 'available_quantity' => 0]);
                                $matched->delete();
                                $softDisabledVariants[] = [
                                    'variant_id' => $matched->id,
                                    'asin' => $vAsin,
                                    'sku' => $vSku,
                                    'label' => $vLabel,
                                    'reason' => 'no_offer_zero_price_removed',
                                ];
                                continue;
                            }
                        } elseif ($priceRule) {
                            $payload['price'] = $priceRule->check((float) $matched->price, $vPrice, $vCost, (string) $vAsin);
                        }
                        if ($rawProductTitle === null && !empty($matched->title) && strcasecmp((string) $matched->title, (string) $product->name) !== 0) {
                            $existingResolved = $titleResolver->resolve(
                                (string) $matched->title,
                                (string) ($amazonData['title'] ?? $product->name ?? ''),
                                $vOptionVals,
                                $siblingDims
                            );
                            $payload['title'] = Str::limit($existingResolved['title'], 500, '');
                        }
                        if (empty($payload['image']) && !empty($matched->image)) {
                            $payload['image'] = $matched->image;
                        }
                        if ($hasVariantImagesCol && empty($payload['images']) && !empty($matched->images)) {
                            $payload['images'] = $matched->images;
                        }
                        $matched->update($payload);
                        $keptIds[] = $matched->id;
                        $savedVariantId = $matched->id;
                    } else {
                        if ($isNoOfferZeroPrice) {
                            // Never create a new $0.00 variant when Amazon has no current offer
                            continue;
                        }
                        // If a previously soft-deleted variant comes back in stock with a real price, restore it cleanly
                        $trashed = ProductVariant::onlyTrashed()
                            ->where('product_id', $product->id)
                            ->where(function ($q) use ($vAsinKey, $vSku) {
                                $q->where('amazon_asin', $vAsinKey)->orWhere('sku', $vSku);
                            })
                            ->first();
                        if ($trashed) {
                            $trashed->restore();
                            $trashed->update($payload);
                            $keptIds[] = $trashed->id;
                            $savedVariantId = $trashed->id;
                        } else {
                            $created = ProductVariant::create(array_merge(['product_id' => $product->id], $payload));
                            $keptIds[] = $created->id;
                            $savedVariantId = $created->id;
                            $addedVariants[] = [
                                'variant_id' => $created->id,
                                'asin' => $vAsin,
                                'sku' => $vSku,
                                'label' => $vLabel,
                            ];
                        }
                    }
                    if (($v['title_sync_status'] ?? null) === 'deferred_budget') {
                        $deferredVariants[] = [
                            'variant_id' => $savedVariantId,
                            'asin' => $vAsin,
                            'sku' => $vSku,
                            'label' => $vLabel,
                            'reason' => 'deferred_by_web_time_budget',
                        ];
                    }
                }

                // Soft-disable variants omitted from this scrape instead of silently deleting them
                if (!empty($keptIds)) {
                    $missingVariants = $product->variants()->whereNotIn('id', $keptIds)->get();
                    foreach ($missingVariants as $mv) {
                        $mv->update([
                            'stock' => 0,
                            'available_quantity' => 0,
                        ]);
                        $softDisabledVariants[] = [
                            'variant_id' => $mv->id,
                            'asin' => $mv->amazon_asin,
                            'sku' => $mv->sku,
                            'label' => $mv->combination_label,
                            'reason' => 'missing_from_source_sync_soft_disabled',
                        ];
                    }
                    if (!empty($softDisabledVariants)) {
                        Log::warning("AmazonImportService soft-disabled " . count($softDisabledVariants) . " missing variant(s) for product #{$product->id}", [
                            'product_id' => $product->id,
                            'soft_disabled' => $softDisabledVariants,
                        ]);
                    }
                }

                $this->lastSyncVariantChanges[$product->id] = [
                    'added' => $addedVariants,
                    'soft_disabled' => $softDisabledVariants,
                    'blank_image_variants' => $blankImageVariants,
                    'deferred_variants' => $deferredVariants,
                ];

                // Prune orphan option values from variant_options so removed/$0 variants never leave dead buttons
                $this->pruneOrphanVariantOptions($product);

                // Recompute parent stock_quantity from the actual saved variant stocks
                // (so preserved stocks from transient 503/captcha errors are reflected on the parent too).
                $actualVariantStockSum = (int) ProductVariant::where('product_id', $product->id)->sum('stock');
                if ((int) ($product->stock_quantity ?? 0) !== $actualVariantStockSum) {
                    $product->stock_quantity = $actualVariantStockSum;
                    $product->save();
                }
            }

            $product->syncLowestVariantPrice();
            self::finishPriceRule($product, $priceRule);

            return $product;
        });
    }

    /** After an import on top of an existing product: no sale below cost, and no guessed markup that raised a price too far. */
    public static function finishPriceRule(Product $product, ?SyncPriceRule $priceRule): void
    {
        if (!$priceRule) {
            return;
        }
        $priceRule->dropSaleBelowCost($product, 'sale_price', (float) $product->cost_per_item, 'product');
        $priceNotes = $priceRule->finish();
        if (!empty($priceNotes['price_rise_needs_admin'])) {
            $product->sync_markup_type = null;
            $product->sync_markup_value = null;
        }
        $product->save();
        if ($priceNotes !== []) {
            SyncPriceRule::logImportNotes($product, 'amazon', (string) $product->amazon_asin, $priceNotes);
        }
    }

    /**
     * Build variant_options JSON structure for Product model from Amazon data.
     */
    protected function buildVariantOptions(array $amazonData): ?array
    {
        if (empty($amazonData['variants']) || !is_array($amazonData['variants'])) {
            return null;
        }

        $optionsCollector = [];

        foreach ($amazonData['variants'] as $v) {
            if (empty($v['attributes']) || !is_array($v['attributes'])) {
                continue;
            }
            foreach ($v['attributes'] as $optName => $val) {
                $cleanOpt = trim((string) $optName);
                $cleanVal = trim((string) $val);
                if (!empty($cleanOpt) && !empty($cleanVal)) {
                    $optKey = ucfirst($cleanOpt);
                    $lowerKey = strtolower($cleanVal);
                    // Deduplicate case-insensitively (e.g. "5 pound (Pack of 1)" vs "5 Pound (Pack of 1)")
                    // Prefer the version with more uppercase letters (Title Case).
                    if (!isset($optionsCollector[$optKey][$lowerKey])) {
                        $optionsCollector[$optKey][$lowerKey] = $cleanVal;
                    } else {
                        $existing = $optionsCollector[$optKey][$lowerKey];
                        $existingUpper = preg_match_all('/[A-Z]/', $existing);
                        $newUpper = preg_match_all('/[A-Z]/', $cleanVal);
                        if ($newUpper > $existingUpper) {
                            $optionsCollector[$optKey][$lowerKey] = $cleanVal;
                        }
                    }
                }
            }
        }

        if (empty($optionsCollector)) {
            return null;
        }

        $formatted = [];
        foreach ($optionsCollector as $optName => $valsMap) {
            $vals = array_values($valsMap);
            // Sort numeric counts (e.g. 32, 96, 164, 198) or "Size N" labels naturally
            $allNumeric = count($vals) > 1 && collect($vals)->every(fn($v) => is_numeric(trim((string) $v)));
            if ($allNumeric) {
                usort($vals, fn($a, $b) => (float) $a <=> (float) $b);
            } else {
                $hasNumberedSizes = count($vals) > 1 && collect($vals)->contains(fn($v) => (bool) preg_match('/^size\s+\d+/i', (string) $v));
                if ($hasNumberedSizes) {
                    usort($vals, fn($a, $b) => strnatcasecmp((string) $a, (string) $b));
                }
            }
            $formatted[] = [
                'name' => ucfirst($optName),
                'values' => $vals,
            ];
        }

        return $formatted;
    }

    /**
     * Prune orphan option values from $product->variant_options so removed/$0 soft-deleted
     * variants never leave unclickable/dead option buttons on the storefront.
     */
    protected function pruneOrphanVariantOptions(Product $product): void
    {
        $rawOptions = $product->variant_options;
        if (!is_array($rawOptions) || empty($rawOptions)) {
            return;
        }

        $activeVariants = $product->variants()->get(['combination_label', 'color', 'size']);
        if ($activeVariants->isEmpty()) {
            return;
        }

        $activeTokens = [];
        foreach ($activeVariants as $av) {
            foreach ([$av->color, $av->size] as $directVal) {
                $clean = strtolower(trim((string) $directVal));
                if ($clean !== '') {
                    $activeTokens[$clean] = true;
                }
            }
            $label = trim((string) ($av->combination_label ?? ''));
            if ($label !== '') {
                $activeTokens[strtolower($label)] = true;
                foreach (preg_split('/\s+\/\s+|\s+\|\s+/', $label) ?: [] as $seg) {
                    $segClean = strtolower(trim((string) $seg));
                    if ($segClean !== '') {
                        $activeTokens[$segClean] = true;
                    }
                }
            }
        }

        $pruned = [];
        foreach ($rawOptions as $group) {
            if (!is_array($group) || empty($group['name']) || !is_array($group['values'] ?? null)) {
                continue;
            }
            $keptValues = [];
            foreach ($group['values'] as $val) {
                $valStr = trim((string) $val);
                if ($valStr !== '' && isset($activeTokens[strtolower($valStr)])) {
                    $keptValues[] = $valStr;
                }
            }
            if (!empty($keptValues)) {
                $pruned[] = [
                    'name' => $group['name'],
                    'values' => array_values($keptValues),
                ];
            }
        }

        if ($pruned !== $rawOptions) {
            $product->update(['variant_options' => !empty($pruned) ? $pruned : null]);
        }
    }

    /**
     * Resolve Brand ID from Amazon payload fields (brand, details, specifications, byline, manufacturer),
     * falling back to existing product brand_id or longest word-boundary match against existing active brands
     * at the start of the product title.
     */
    public function resolveBrandId(array $amazonData, ?Product $existingProduct = null): ?int
    {
        // 1. Explicit Amazon brand (brand / details.brand / specifications['Brand'] / byline)
        $rawBrand = AmazonCustomScraperService::cleanBrandString((string) ($amazonData['brand'] ?? ''));
        if ($rawBrand === '') {
            $rawBrand = AmazonCustomScraperService::extractBrandName($amazonData, false);
        }

        if ($rawBrand !== '') {
            $brandName = Str::limit($rawBrand, 180, '');
            $brandSlug = Str::slug($brandName);
            if ($brandSlug !== '') {
                $brand = Brand::firstOrCreate(
                    ['slug' => $brandSlug],
                    ['name' => $brandName, 'status' => 'active']
                );
                return $brand->id;
            }
        }

        // 2. Known active brand matching product title prefix (e.g. "Neutrogena ..." beats
        //    corporate parent company manufacturer like "Johnson & Johnson")
        $title = trim((string) ($amazonData['title'] ?? ''));
        if ($title !== '') {
            $matchedId = $this->matchExistingBrandFromTitlePrefix($title);
            if ($matchedId !== null) {
                return $matchedId;
            }
        }

        // 3. Manufacturer fallback when neither explicit brand nor title-prefix brand matched
        $rawMfg = AmazonCustomScraperService::extractManufacturerName($amazonData);
        if ($rawMfg !== '') {
            $mfgName = Str::limit($rawMfg, 180, '');
            $mfgSlug = Str::slug($mfgName);
            if ($mfgSlug !== '') {
                $brand = Brand::firstOrCreate(
                    ['slug' => $mfgSlug],
                    ['name' => $mfgName, 'status' => 'active']
                );
                return $brand->id;
            }
        }

        // 4. Preserve existing product brand_id if present
        if ($existingProduct && !empty($existingProduct->brand_id)) {
            return (int) $existingProduct->brand_id;
        }

        return null;
    }

    protected function matchExistingBrandFromTitlePrefix(string $title): ?int
    {
        static $brandsByStore = [];
        $store = (string) config('database.connections.mysql.database', 'default');
        $cachedBrands = $brandsByStore[$store] ?? null;
        if ($cachedBrands === null) {
            try {
                $cachedBrands = Brand::query()
                    ->where('status', 'active')
                    ->get(['id', 'name'])
                    ->filter(fn($b) => mb_strlen(trim((string) $b->name)) >= 3)
                    ->sortByDesc(fn($b) => mb_strlen(trim((string) $b->name)))
                    ->values()
                    ->all();
            } catch (\Throwable) {
                $cachedBrands = [];
            }
            $brandsByStore[$store] = $cachedBrands;
        }

        foreach ($cachedBrands as $brand) {
            $name = trim((string) $brand->name);
            if ($name === '') {
                continue;
            }
            $pattern = '/^' . preg_quote($name, '/') . '(?=$|[\s,\-–—:|\(\)\/™®])/iu';
            if (preg_match($pattern, $title)) {
                return (int) $brand->id;
            }
        }

        return null;
    }
}
