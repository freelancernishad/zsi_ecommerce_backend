<?php

namespace Walmart\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;
use Walmart\Exceptions\WalmartApiException;
use Walmart\Helpers\WalmartHelper;
use Walmart\Jobs\ProcessWalmartBulkImportJob;
use Walmart\Services\WalmartApiService;
use Walmart\Services\WalmartAuthService;
use Walmart\Services\WalmartImportService;
use Walmart\Services\WalmartInventoryService;
use Walmart\Services\WalmartProductService;

class WalmartController extends Controller
{
    public function __construct(
        protected WalmartAuthService $authService,
        protected WalmartApiService $apiService,
        protected WalmartProductService $productService,
        protected WalmartImportService $importService,
        protected WalmartInventoryService $inventoryService
    ) {
    }

    /**
     * GET /api/admin/walmart/settings
     */
    public function getSettings(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->authService->getSanitizedSettingsForAdmin(),
        ]);
    }

    /**
     * POST /api/admin/walmart/settings
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'walmart_provider' => 'nullable|string|in:walmart_io,walmart_marketplace,authorized_partner',
            'walmart_environment' => 'nullable|string|in:production,sandbox',
            'walmart_api_enabled' => 'nullable',
            'walmart_api_base_url' => 'nullable|string|max:500',
            'walmart_client_id' => 'nullable|string|max:255',
            'walmart_client_secret' => 'nullable|string|max:1000',
            'walmart_access_token' => 'nullable|string|max:4000',
            'walmart_private_key' => 'nullable|string|max:8000',
            'walmart_key_version' => 'nullable|string|max:20',
            'walmart_api_key' => 'nullable|string|max:1000',
            'walmart_service_name' => 'nullable|string|max:150',
            'walmart_publisher_id' => 'nullable|string|max:150',
            'walmart_zip_code' => 'nullable|string|max:20',
            'walmart_address' => 'nullable|string|max:300',
            'walmart_store_id' => 'nullable|string|max:20',
            'walmart_store_name' => 'nullable|string|max:255',
            'clear_client_secret' => 'nullable|boolean',
            'clear_access_token' => 'nullable|boolean',
            'clear_private_key' => 'nullable|boolean',
            'clear_api_key' => 'nullable|boolean',
            'walmart_timeout' => 'nullable|integer|min:5|max:120',
            'walmart_rate_limit_delay_ms' => 'nullable|integer|min:100|max:10000',
            'walmart_max_requests_per_minute' => 'nullable|integer|min:1|max:300',
            'walmart_retry_attempts' => 'nullable|integer|min:0|max:5',
            'walmart_default_markup_type' => 'nullable|string|in:percentage,fixed',
            'walmart_default_profit_margin' => 'nullable|numeric|min:0|max:1000',
            'walmart_default_category_id' => 'nullable|integer|exists:categories,id',
            'walmart_default_stock' => 'nullable|integer|min:0|max:100000',
            'walmart_default_status' => 'nullable|string|in:published,draft',
            'walmart_currency' => 'nullable|string|size:3',
            'walmart_image_mode' => 'nullable|string|in:reference_url,local_storage',
            'walmart_allow_image_storage' => 'nullable',
            'walmart_auto_sync_enabled' => 'nullable',
            'walmart_sync_frequency_hours' => 'nullable|integer|min:1|max:168',
            'walmart_sync_batch_size' => 'nullable|integer|min:1|max:200',
            'walmart_sync_on_product_view' => 'nullable',
            'walmart_sync_on_add_to_cart' => 'nullable',
            'walmart_sync_on_checkout' => 'nullable',
        ]);

        try {
            $updated = $this->authService->saveSettings($validated);
            return response()->json([
                'success' => true,
                'message' => 'Walmart settings saved securely.',
                'data' => $updated,
            ]);
        } catch (Throwable $e) {
            $status = $e instanceof WalmartApiException ? max(400, $e->getHttpStatus()) : 422;
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $status);
        }
    }

    /**
     * GET /api/admin/walmart/status
     */
    public function status(): JsonResponse
    {
        $settings = $this->authService->getSanitizedSettingsForAdmin();
        $provider = $this->apiService->resolveProvider();

        return response()->json([
            'success' => true,
            'data' => array_merge($settings, [
                'supports_url_parsing' => $provider->supportsUrlParsing(),
                'allows_image_storage' => $provider->allowsImageStorage(),
                'allows_image_hotlinking' => $provider->allowsImageHotlinking(),
                'imported_products_count' => Product::where('is_walmart_product', true)->count(),
            ]),
        ]);
    }

    /**
     * POST /api/admin/walmart/test-connection
     */
    public function testConnection(): JsonResponse
    {
        $result = $this->apiService->testConnection();
        return response()->json([
            'success' => (bool) ($result['connected'] ?? false),
            'message' => $result['message'] ?? 'Connection test completed.',
            'data' => $result,
        ], ($result['connected'] ?? false) ? 200 : 422);
    }

    /**
     * GET /api/admin/walmart/stores?zip=11372
     */
    public function nearbyStores(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'zip' => 'nullable|string|max:20',
            'address' => 'nullable|string|max:300',
        ]);

        $zip = trim((string) ($validated['zip'] ?? ''));
        if ($zip === '' && !empty($validated['address'])) {
            if (preg_match_all('/\b(\d{5})(?:-\d{4})?\b/', (string) $validated['address'], $matches) && !empty($matches[1])) {
                $zip = (string) end($matches[1]);
            }
        }

        if (!preg_match('/\b(\d{5})\b/', $zip, $m)) {
            return response()->json([
                'success' => false,
                'message' => 'Provide a valid 5-digit US ZIP code or address containing a 5-digit ZIP.',
            ], 422);
        }
        $cleanZip = $m[1];

        try {
            /** @var \Walmart\Services\Providers\WalmartIoProvider $ioProvider */
            $ioProvider = app(\Walmart\Services\Providers\WalmartIoProvider::class);
            $stores = $ioProvider->findNearbyStores($cleanZip);

            return response()->json([
                'success' => true,
                'data' => [
                    'zip' => $cleanZip,
                    'stores' => $stores,
                ],
            ]);
        } catch (Throwable $e) {
            return $this->errorResponse($e);
        }
    }

    /**
     * GET /api/admin/walmart/categories
     */
    public function categories(): JsonResponse
    {
        try {
            /** @var \Walmart\Services\Providers\WalmartIoProvider $ioProvider */
            $ioProvider = app(\Walmart\Services\Providers\WalmartIoProvider::class);
            $categories = $ioProvider->getTaxonomyCategories();

            return response()->json([
                'success' => true,
                'data' => $categories,
            ]);
        } catch (Throwable $e) {
            return $this->errorResponse($e);
        }
    }

    /**
     * GET /api/admin/walmart/search
     */
    public function search(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'query' => 'nullable|string|max:200',
            'keyword' => 'nullable|string|max:200',
            'upc' => 'nullable|string|max:20',
            'gtin' => 'nullable|string|max:20',
            'ean' => 'nullable|string|max:20',
            'isbn' => 'nullable|string|max:20',
            'item_id' => 'nullable|string|max:60',
            'url' => 'nullable|string|max:1000',
            'page' => 'nullable|integer|min:1|max:100',
            'size' => 'nullable|integer|min:1|max:50',
            'sort' => 'nullable|string|max:50',
            'category_id' => 'nullable|string|max:80',
            'brand' => 'nullable|string|max:120',
            'min_price' => 'nullable|numeric|min:0|max:1000000',
            'max_price' => 'nullable|numeric|min:0|max:1000000',
            'in_stock_only' => 'nullable',
        ]);

        if (empty($validated['query']) && !empty($validated['keyword'])) {
            $validated['query'] = $validated['keyword'];
        }

        try {
            $result = $this->productService->search($validated);
            return response()->json([
                'success' => true,
                'data' => $result->toArray(),
            ]);
        } catch (Throwable $e) {
            return $this->errorResponse($e);
        }
    }

    /**
     * GET /api/admin/walmart/preview
     */
    public function preview(Request $request): JsonResponse
    {
        $identifier = trim((string) (
            $request->query('url')
            ?: $request->query('item_id')
            ?: $request->query('upc')
            ?: $request->query('gtin')
            ?: $request->query('ean')
            ?: $request->query('isbn')
            ?: $request->query('identifier')
            ?: ''
        ));

        if ($identifier === '') {
            return response()->json([
                'success' => false,
                'message' => 'A Walmart Item ID, UPC, GTIN, EAN, ISBN, or supported URL is required.',
            ], 422);
        }

        $type = trim((string) $request->query('type', 'auto'));
        if ($type === 'auto') {
            if ($request->filled('url')) {
                $type = 'url';
            } elseif ($request->filled('upc')) {
                $type = 'upc';
            } elseif ($request->filled('gtin')) {
                $type = 'gtin';
            } elseif ($request->filled('ean')) {
                $type = 'ean';
            } elseif ($request->filled('isbn')) {
                $type = 'isbn';
            }
        }

        try {
            $preview = $this->productService->preview($identifier, $type);
            return response()->json([
                'success' => true,
                'data' => $preview,
            ]);
        } catch (Throwable $e) {
            return $this->errorResponse($e);
        }
    }

    /**
     * GET /api/admin/walmart/product/{itemId}
     */
    public function detail(string $itemId): JsonResponse
    {
        try {
            $dto = $this->productService->getProductDetail($itemId, 'item_id');
            return response()->json([
                'success' => true,
                'data' => $dto->toArray(),
            ]);
        } catch (Throwable $e) {
            return $this->errorResponse($e);
        }
    }

    /**
     * POST /api/admin/walmart/import
     */
    public function import(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_id_or_url' => 'required|string|max:1000',
            'identifier_type' => 'nullable|string|in:auto,item_id,upc,gtin,ean,isbn,url',
            'markup_type' => 'nullable|string|in:percentage,fixed',
            'markup_value' => 'nullable|numeric|min:-99|max:10000',
            'profit_margin_percent' => 'nullable|numeric|min:-99|max:1000',
            'fixed_markup_amount' => 'nullable|numeric|min:0|max:10000',
            'category_id' => 'required|integer|exists:categories,id',
            'default_stock' => 'nullable|integer|min:0|max:100000',
            'status' => 'nullable|string|in:published,draft',
            'allow_reimport' => 'nullable|boolean',
        ]);

        try {
            $result = $this->importService->importProduct($validated['product_id_or_url'], $validated);

            return response()->json([
                'success' => true,
                'message' => $result['message'] ?? 'Walmart product imported successfully.',
                'data' => $result,
            ]);
        } catch (Throwable $e) {
            return $this->errorResponse($e);
        }
    }

    /**
     * POST /api/admin/walmart/bulk-import
     */
    public function bulkImport(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_ids_or_urls' => 'required|array|min:1|max:250',
            'product_ids_or_urls.*' => 'required|string|max:1000',
            'identifier_type' => 'nullable|string|in:auto,item_id,upc,gtin,ean,isbn,url',
            'markup_type' => 'nullable|string|in:percentage,fixed',
            'markup_value' => 'nullable|numeric|min:-99|max:10000',
            'profit_margin_percent' => 'nullable|numeric|min:-99|max:1000',
            'category_id' => 'required|integer|exists:categories,id',
            'default_stock' => 'nullable|integer|min:0|max:100000',
            'status' => 'nullable|string|in:published,draft',
            'sync' => 'nullable|boolean',
        ]);

        $items = array_values(array_unique(array_filter(array_map(
            fn ($v) => trim((string) $v),
            $validated['product_ids_or_urls']
        ))));

        if (empty($items)) {
            return response()->json([
                'success' => false,
                'message' => 'No valid Walmart product identifiers provided.',
            ], 422);
        }

        $settings = $this->authService->getConfiguration();
        $markupType = $validated['markup_type'] ?? ($settings['default_markup_type'] ?? 'percentage');
        $markupValue = $validated['markup_value']
            ?? $validated['profit_margin_percent']
            ?? null; // the import then uses the saved markup or the default
        // category_id is required by validation above (R5)
        $categoryId = $validated['category_id'];
        $defaultStock = $validated['default_stock'] ?? (int) ($settings['default_stock'] ?? 20);
        $productStatus = $validated['status'] ?? ($settings['default_status'] ?? 'draft');
        $isSync = (bool) ($validated['sync'] ?? false);

        $batchId = 'wmt_batch_' . Str::lower(Str::random(10)) . '_' . time();
        $filePath = "walmart_imports/{$batchId}.json";
        $tenantDb = WalmartHelper::tenantKey();

        $batchData = [
            'batch_id' => $batchId,
            'import_source' => 'walmart',
            'database' => $tenantDb,
            'status' => $isSync ? 'processing' : 'pending',
            'total' => count($items),
            'total_items' => count($items),
            'processed_count' => 0,
            'successful_count' => 0,
            'failed_count' => 0,
            'items_input' => $items,
            'identifier_type' => $validated['identifier_type'] ?? 'auto',
            'markup_type' => $markupType,
            'markup_value' => $markupValue === null ? null : (float) $markupValue,
            'profit_margin_percent' => $markupValue === null ? null : (float) $markupValue,
            'category_id' => $categoryId ? (int) $categoryId : null,
            'default_stock' => (int) $defaultStock,
            'product_status' => $productStatus,
            'created_at' => now()->toDateTimeString(),
            'items' => array_map(fn (string $item) => [
                'product_id_or_url' => $item,
                'status' => 'pending',
            ], $items),
        ];

        Storage::disk('local')->put($filePath, json_encode($batchData, JSON_PRETTY_PRINT));

        if ($isSync) {
            Artisan::call('walmart:process-bulk-import', ['batchId' => $batchId]);
            $updatedBatch = json_decode((string) Storage::disk('local')->get($filePath), true);

            return response()->json([
                'success' => true,
                'message' => 'Walmart bulk import completed.',
                'data' => $updatedBatch,
            ]);
        }

        $phpBinary = $this->getPhpCliBinary();
        $artisanPath = base_path('artisan');
        $cmd = escapeshellarg($phpBinary) . ' ' . escapeshellarg($artisanPath) . ' walmart:process-bulk-import ' . escapeshellarg($batchId);

        if (!$this->spawnBackgroundProcess($cmd)) {
            try {
                ProcessWalmartBulkImportJob::dispatch($batchId, $tenantDb);
            } catch (Throwable $e) {
                Log::error("Failed to dispatch Walmart bulk import batch {$batchId}: " . $e->getMessage());
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Walmart bulk import batch created and scheduled for background processing.',
            'data' => $batchData,
        ]);
    }

    /**
     * GET /api/admin/walmart/bulk-import-batches
     */
    public function getBulkImportBatches(): JsonResponse
    {
        $currentDb = WalmartHelper::tenantKey();
        $files = Storage::disk('local')->files('walmart_imports');
        $batches = [];

        foreach ($files as $file) {
            if (!str_ends_with($file, '.json')) {
                continue;
            }
            $content = json_decode((string) Storage::disk('local')->get($file), true);
            if (!is_array($content)) {
                continue;
            }
            if (!empty($content['database']) && $content['database'] !== $currentDb) {
                continue;
            }
            $batches[] = $content;
        }

        usort($batches, fn (array $a, array $b) => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));

        return response()->json([
            'success' => true,
            'data' => array_slice($batches, 0, 30),
        ])->header('Cache-Control', 'no-cache, no-store, max-age=0, must-revalidate');
    }

    /**
     * GET /api/admin/walmart/bulk-import-status/{batchId}
     */
    public function getBulkImportStatus(string $batchId): JsonResponse
    {
        $safeBatchId = preg_replace('/[^A-Za-z0-9_-]/', '', $batchId);
        $filePath = "walmart_imports/{$safeBatchId}.json";

        if (!Storage::disk('local')->exists($filePath)) {
            return response()->json([
                'success' => false,
                'message' => 'Walmart bulk import batch not found.',
            ], 404);
        }

        $content = json_decode((string) Storage::disk('local')->get($filePath), true);
        if (!is_array($content) || (!empty($content['database']) && $content['database'] !== WalmartHelper::tenantKey())) {
            return response()->json([
                'success' => false,
                'message' => 'Walmart bulk import batch not found.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $content,
        ])->header('Cache-Control', 'no-cache, no-store, max-age=0, must-revalidate');
    }

    /**
     * POST /api/admin/walmart/process-batch/{batchId}
     * POST /api/admin/walmart/retry-batch/{batchId}
     */
    public function processBatch(string $batchId): JsonResponse
    {
        $safeBatchId = preg_replace('/[^A-Za-z0-9_-]/', '', $batchId);
        $filePath = "walmart_imports/{$safeBatchId}.json";

        if (!Storage::disk('local')->exists($filePath)) {
            return response()->json([
                'success' => false,
                'message' => 'Walmart batch file not found.',
            ], 404);
        }

        $batchData = json_decode((string) Storage::disk('local')->get($filePath), true);
        if (!is_array($batchData) || (!empty($batchData['database']) && $batchData['database'] !== WalmartHelper::tenantKey())) {
            return response()->json([
                'success' => false,
                'message' => 'Walmart batch file not found.',
            ], 404);
        }

        try {
            @set_time_limit(600);
            Artisan::call('walmart:process-bulk-import', ['batchId' => $safeBatchId]);
            $updated = json_decode((string) Storage::disk('local')->get($filePath), true);

            return response()->json([
                'success' => true,
                'message' => "Walmart batch {$safeBatchId} processed.",
                'data' => $updated,
            ]);
        } catch (Throwable $e) {
            return $this->errorResponse($e);
        }
    }

    /**
     * POST /api/admin/walmart/sync-product/{productId}
     */
    public function syncProduct(int $productId): JsonResponse
    {
        $product = Product::where('is_walmart_product', true)->with('variants')->find($productId);
        if (!$product) {
            return response()->json([
                'success' => false,
                'message' => 'Walmart product not found.',
            ], 404);
        }

        try {
            $result = $this->inventoryService->syncSingleProduct($product, ['_trigger' => 'manual']);
            $ok = ($result['status'] ?? '') === 'success';
            return response()->json([
                'success' => $ok,
                'message' => $ok ? 'Walmart product synchronized.' : ($result['error'] ?? 'Walmart sync failed.'),
                'data' => $result,
            ], $ok ? 200 : 422);
        } catch (Throwable $e) {
            return $this->errorResponse($e);
        }
    }

    protected function errorResponse(Throwable $e): JsonResponse
    {
        $status = 500;
        if ($e instanceof WalmartApiException) {
            $status = max(400, min(599, $e->getHttpStatus()));
        } elseif ($e instanceof \InvalidArgumentException) {
            $status = 422;
        }

        return response()->json([
            'success' => false,
            'message' => $e->getMessage(),
        ], $status);
    }

    protected function spawnBackgroundProcess(string $cmd): bool
    {
        $disabled = array_map('trim', explode(',', ini_get('disable_functions') ?: ''));

        try {
            if (str_starts_with(strtoupper(PHP_OS), 'WIN')) {
                if (!in_array('popen', $disabled, true) && function_exists('popen')) {
                    pclose(popen("start \"\" /B {$cmd}", 'r'));
                    return true;
                }
            } else {
                if (!in_array('exec', $disabled, true) && function_exists('exec')) {
                    exec("{$cmd} > /dev/null 2>&1 &");
                    return true;
                } elseif (!in_array('shell_exec', $disabled, true) && function_exists('shell_exec')) {
                    shell_exec("{$cmd} > /dev/null 2>&1 &");
                    return true;
                } elseif (!in_array('popen', $disabled, true) && function_exists('popen')) {
                    pclose(popen("{$cmd} > /dev/null 2>&1 &", 'r'));
                    return true;
                }
            }
        } catch (Throwable $e) {
            Log::warning('Walmart spawnBackgroundProcess failed: ' . $e->getMessage());
        }

        return false;
    }

    protected function getPhpCliBinary(): string
    {
        $phpBinary = PHP_BINARY;
        if (preg_match('/fpm|cgi|lsphp/i', $phpBinary)) {
            if (defined('PHP_BINDIR') && file_exists(PHP_BINDIR . '/php') && is_executable(PHP_BINDIR . '/php')) {
                return PHP_BINDIR . '/php';
            }
            foreach (['/usr/local/bin/php', '/usr/bin/php', '/usr/local/bin/ea-php83', '/usr/local/bin/ea-php82'] as $candidate) {
                if (file_exists($candidate) && is_executable($candidate)) {
                    return $candidate;
                }
            }
            return 'php';
        }
        return $phpBinary;
    }
}
