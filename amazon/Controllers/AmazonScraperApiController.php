<?php

namespace Amazon\Controllers;

use Amazon\Services\AmazonCustomScraperService;
use App\Http\Controllers\Controller;
use App\Support\SyncClock;
use Exception;
use Illuminate\Http\Request;
use Throwable;

class AmazonScraperApiController extends Controller
{
    protected AmazonCustomScraperService $scraperApi;

    public function __construct(AmazonCustomScraperService $scraperApi)
    {
        $this->scraperApi = $scraperApi;
    }

    /**
     * GET /api/admin/amazon/scraper-api/health
     */
    public function health()
    {
        return response()->json([
            'success' => true,
            'data' => $this->scraperApi->health(),
        ]);
    }

    /**
     * GET /api/admin/amazon/scraper-api/search
     */
    public function search(Request $request)
    {
        $query = trim((string) $request->query('query', ''));
        if ($query === '') {
            return response()->json([
                'success' => false,
                'message' => 'Search query is required.',
            ], 400);
        }

        try {
            $result = $this->scraperApi->searchProducts($query, [
                'country' => $request->query('country', 'US'),
                'page' => $request->query('page', 1),
                'sort' => $request->query('sort'),
                'min_price' => $request->query('min_price'),
                'max_price' => $request->query('max_price'),
                'is_prime' => $request->has('is_prime') ? $request->boolean('is_prime') : null,
                'four_stars_and_up' => $request->has('four_stars_and_up') ? $request->boolean('four_stars_and_up') : null,
                'deals' => $request->has('deals') ? $request->boolean('deals') : null,
                'brand' => $request->query('brand'),
                'condition' => $request->query('condition'),
            ]);

            return response()->json([
                'success' => true,
                'data' => $result,
            ]);
        } catch (Throwable $e) {
            return $this->errorResponse($e);
        }
    }

    /**
     * POST /api/admin/amazon/scraper-api/preview
     * Fetch one or more products via GET /products/full and return normalized preview payloads.
     */
    public function preview(Request $request)
    {
        $request->validate([
            'products' => 'required',
            'country' => 'nullable|string|max:5',
            'postal_code' => 'nullable|string|max:20',
            'language' => 'nullable|string|max:16',
            'include_offers' => 'nullable|boolean',
            'include_variation_prices' => 'nullable|boolean',
            'max_variations' => 'nullable|integer|min:1|max:30',
        ]);

        @set_time_limit(180);

        $rawProducts = $request->input('products');
        $list = is_array($rawProducts)
            ? $rawProducts
            : preg_split('/[\r\n,]+/', (string) $rawProducts);

        $items = array_values(array_unique(array_filter(array_map(
            fn ($v) => trim((string) $v),
            $list ?: []
        ))));

        if (empty($items)) {
            return response()->json([
                'success' => false,
                'message' => 'Please provide at least one ASIN or Amazon product URL.',
            ], 400);
        }

        $country = $request->input('country', 'US');
        $options = [
            'postal_code' => $request->input('postal_code'),
            'language' => $request->input('language'),
            'include_offers' => $request->boolean('include_offers', true),
            'include_variation_prices' => $request->boolean('include_variation_prices', true),
            'max_variations' => (int) $request->input('max_variations', 10),
        ];

        $previews = [];
        $errors = [];

        foreach ($items as $idx => $item) {
            if ($idx > 0) {
                usleep(500000);
            }
            try {
                // Use fast GET /products/details when include_variation_prices=false (variants enrich via /products/price-stock)
                $raw = !empty($options['include_variation_prices'])
                    ? $this->scraperApi->fetchFullProduct($item, $country, $options)
                    : $this->scraperApi->fetchProductDetails($item, $country, $options);
                $previews[] = $this->scraperApi->normalizeFullProduct($raw);
            } catch (Throwable $e) {
                $errors[] = [
                    'product' => $item,
                    'error' => $e->getMessage(),
                ];
            }
        }

        return response()->json([
            'success' => true,
            'data' => [
                'total' => count($items),
                'loaded' => count($previews),
                'failed' => count($errors),
                'items' => $previews,
                'errors' => $errors,
            ],
        ]);
    }

    /**
     * POST /api/admin/amazon/scraper-api/enrich-variants
     * Enrich up to 10 variant ASINs at a time using GET /products/bulk for fast progressive UI loading.
     */
    public function enrichVariants(Request $request)
    {
        $request->validate([
            'asins' => 'required|array|min:1|max:30',
            'asins.*' => 'required|string|max:32',
            'country' => 'nullable|string|max:5',
            'postal_code' => 'nullable|string|max:20',
            'language' => 'nullable|string|max:16',
            'default_stock' => 'nullable|integer|min:1',
            'fresh' => 'nullable|boolean',
        ]);

        @set_time_limit(90);

        try {
            $variants = $this->scraperApi->enrichVariantsBatch(
                $request->input('asins', []),
                $request->input('country', 'US'),
                [
                    'postal_code' => $request->input('postal_code'),
                    'language' => $request->input('language'),
                    'default_stock' => (int) $request->input('default_stock', 20),
                    'fresh' => $request->boolean('fresh', false),
                ]
            );

            return response()->json([
                'success' => true,
                'data' => [
                    'count' => count($variants),
                    'variants' => $variants,
                ],
            ]);
        } catch (Throwable $e) {
            return $this->errorResponse($e);
        }
    }

    /**
     * POST /api/admin/amazon/scraper-api/import
     * Import one or multiple products into local store (supports pre-fetched preview items or ASINs/URLs).
     */
    public function import(Request $request)
    {
        $request->validate([
            'products' => 'nullable',
            'prefetched_items' => 'nullable|array',
            'country' => 'nullable|string|max:5',
            'postal_code' => 'nullable|string|max:20',
            'language' => 'nullable|string|max:16',
            'include_offers' => 'nullable|boolean',
            'include_variation_prices' => 'nullable|boolean',
            'max_variations' => 'nullable|integer|min:1|max:30',
            'profit_margin_percent' => 'nullable|numeric|min:-99',
            'markup_type' => 'nullable|string|in:percentage,fixed',
            'fixed_markup_amount' => 'nullable|numeric',
            'category_id' => 'required|exists:categories,id',
            'default_stock' => 'nullable|integer|min:1',
            'status' => 'nullable|string|in:published,draft',
            'mark_no_buybox_unavailable' => 'nullable|boolean',
        ]);

        @set_time_limit(300);

        $prefetched = $request->input('prefetched_items', []);
        $rawProducts = $request->input('products');
        $list = is_array($rawProducts)
            ? $rawProducts
            : preg_split('/[\r\n,]+/', (string) $rawProducts);
        $productInputs = array_values(array_unique(array_filter(array_map(
            fn ($v) => trim((string) $v),
            $list ?: []
        ))));

        if (empty($prefetched) && empty($productInputs)) {
            return response()->json([
                'success' => false,
                'message' => 'Please provide at least one ASIN, URL, or prefetched product item.',
            ], 400);
        }

        $options = [
            'country' => $request->input('country', 'US'),
            'postal_code' => $request->input('postal_code'),
            'language' => $request->input('language'),
            'include_offers' => $request->boolean('include_offers', true),
            'include_variation_prices' => $request->boolean('include_variation_prices', true),
            'max_variations' => (int) $request->input('max_variations', 10),
            'profit_margin_percent' => (float) $request->input('profit_margin_percent', 0),
            'markup_type' => $request->input('markup_type', 'fixed'),
            'fixed_markup_amount' => $request->has('fixed_markup_amount')
                ? (float) $request->input('fixed_markup_amount')
                : ($request->input('markup_type', 'fixed') === 'fixed' ? -1.0 : 0.0),
            'category_id' => $request->input('category_id'),
            'default_stock' => (int) $request->input('default_stock', 20),
            'status' => $request->input('status', 'published'),
            'mark_no_buybox_unavailable' => $request->boolean('mark_no_buybox_unavailable', false),
        ];

        $imported = [];
        $failed = [];
        $importService = app(\Amazon\Services\AmazonImportService::class);

        if (!empty($prefetched)) {
            foreach ($prefetched as $item) {
                $asin = (string) ($item['asin'] ?? $item['url'] ?? '');
                $variantAsins = [];
                if (!empty($item['variants']) && is_array($item['variants'])) {
                    foreach ($item['variants'] as $vItem) {
                        if (!empty($vItem['asin'])) {
                            $variantAsins[] = (string) $vItem['asin'];
                        }
                    }
                }
                $existing = $importService->findExistingProductByAsin($asin, $variantAsins);
                if ($existing) {
                    $failed[] = [
                        'asin' => $asin,
                        'title' => (string) ($item['title'] ?? $asin),
                        'already_exists' => true,
                        'existing_product' => $importService->formatExistingProductNotice($existing),
                        'error' => "Product already exists in store (#{$existing->id}: {$existing->name}).",
                    ];
                    continue;
                }
                try {
                    $product = $this->scraperApi->importProduct($asin, $options, $item);
                    $imported[] = [
                        'id' => $product->id,
                        'asin' => $product->amazon_asin,
                        'name' => $product->name,
                        'sku' => $product->sku,
                        'price' => $product->price,
                        'stock_quantity' => $product->stock_quantity,
                        'variants_count' => $product->variants()->count(),
                        'amazon_synced_at' => SyncClock::toIsoUtc($product->amazon_synced_at),
                    ];
                } catch (Throwable $e) {
                    $failed[] = [
                        'asin' => $asin,
                        'title' => (string) ($item['title'] ?? $asin),
                        'error' => $e->getMessage(),
                    ];
                }
            }
        } else {
            foreach ($productInputs as $idx => $input) {
                $existing = $importService->findExistingProductByAsin($input);
                if ($existing) {
                    $failed[] = [
                        'asin' => $input,
                        'title' => $input,
                        'already_exists' => true,
                        'existing_product' => $importService->formatExistingProductNotice($existing),
                        'error' => "Product already exists in store (#{$existing->id}: {$existing->name}).",
                    ];
                    continue;
                }
                if ($idx > 0) {
                    sleep(2);
                }
                try {
                    $product = $this->scraperApi->importProduct($input, $options);
                    $imported[] = [
                        'id' => $product->id,
                        'asin' => $product->amazon_asin,
                        'name' => $product->name,
                        'sku' => $product->sku,
                        'price' => $product->price,
                        'stock_quantity' => $product->stock_quantity,
                        'variants_count' => $product->variants()->count(),
                        'amazon_synced_at' => SyncClock::toIsoUtc($product->amazon_synced_at),
                    ];
                } catch (Throwable $e) {
                    $failed[] = [
                        'asin' => $input,
                        'title' => $input,
                        'error' => $e->getMessage(),
                    ];
                }
            }
        }

        $total = count($imported) + count($failed);

        return response()->json([
            'success' => count($imported) > 0 || count($failed) === 0,
            'message' => "Imported {$total} item(s): " . count($imported) . " succeeded, " . count($failed) . " failed.",
            'data' => [
                'total' => $total,
                'imported_count' => count($imported),
                'failed_count' => count($failed),
                'imported' => $imported,
                'failed' => $failed,
            ],
        ], count($imported) === 0 && count($failed) > 0 ? 422 : 200);
    }

    /**
     * POST /api/admin/amazon/scraper-api/bulk-sync
     * Sync prices & stock in bulk using GET /products/bulk (chunks of up to 10 ASINs, retry on 502).
     */
    public function bulkSync(Request $request)
    {
        $request->validate([
            'asins' => 'nullable',
            'country' => 'nullable|string|max:5',
            'postal_code' => 'nullable|string|max:20',
            'language' => 'nullable|string|max:16',
            'limit' => 'nullable|integer|min:1|max:100',
        ]);

        @set_time_limit(300);

        $rawAsins = $request->input('asins');
        $asins = [];
        if (is_array($rawAsins)) {
            $asins = $rawAsins;
        } elseif (is_string($rawAsins) && trim($rawAsins) !== '') {
            $asins = preg_split('/[\r\n,]+/', $rawAsins) ?: [];
        }

        try {
            $result = $this->scraperApi->bulkSyncPricesAndStock(
                $asins,
                $request->input('country', 'US'),
                [
                    'postal_code' => $request->input('postal_code'),
                    'language' => $request->input('language'),
                    'limit' => $request->input('limit', 30),
                ]
            );

            return response()->json([
                'success' => true,
                'message' => "Bulk sync finished: {$result['updated_products']} product(s) and {$result['updated_variants']} variant(s) updated.",
                'data' => $result,
            ]);
        } catch (Throwable $e) {
            return $this->errorResponse($e);
        }
    }

    protected function errorResponse(Throwable $e)
    {
        $code = (int) $e->getCode();
        $status = ($code >= 400 && $code < 600) ? $code : 422;

        return response()->json([
            'success' => false,
            'message' => $e->getMessage(),
        ], $status);
    }
}
