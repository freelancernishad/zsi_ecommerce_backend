<?php

namespace Alibaba\Controllers;

use Alibaba\Jobs\ProcessAlibabaBulkImportJob;
use Alibaba\Services\AlibabaAuthService;
use Alibaba\Services\AlibabaImportService;
use Alibaba\Services\AlibabaInventoryService;
use Alibaba\Services\AlibabaService;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class AlibabaController extends Controller
{
    public function __construct(
        protected AlibabaAuthService $authService,
        protected AlibabaService $alibabaService,
        protected AlibabaImportService $importService,
        protected AlibabaInventoryService $inventoryService
    ) {
    }

    public function getSettings(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->authService->getSanitizedSettingsForAdmin(),
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'alibaba_provider_mode' => 'nullable|string|in:official,rapidapi,auto',
            'alibaba_environment' => 'nullable|string|in:production,sandbox',
            'alibaba_api_enabled' => 'nullable',
            'alibaba_app_key' => 'nullable|string|max:255',
            'alibaba_app_secret' => 'nullable|string|max:1000',
            'alibaba_access_token' => 'nullable|string|max:4000',
            'alibaba_refresh_token' => 'nullable|string|max:4000',
            'alibaba_callback_url' => 'nullable|string|max:500',
            'alibaba_rapidapi_key' => 'nullable|string|max:1000',
            'alibaba_rapidapi_host' => 'nullable|string|max:255',
            'clear_app_secret' => 'nullable|boolean',
            'clear_access_token' => 'nullable|boolean',
            'clear_refresh_token' => 'nullable|boolean',
            'clear_rapidapi_key' => 'nullable|boolean',
            'alibaba_timeout' => 'nullable|integer|min:5|max:120',
            'alibaba_rate_limit_delay_ms' => 'nullable|integer|min:100|max:10000',
            'alibaba_default_profit_margin' => 'nullable|numeric|gt:0|max:1000',
            'alibaba_default_stock' => 'nullable|integer|min:0|max:100000',
            'alibaba_default_status' => 'nullable|string|in:published,draft',
            'alibaba_max_moq' => 'nullable|integer|min:1|max:10000',
            'alibaba_currency' => 'nullable|string|size:3',
            'alibaba_ship_to_country' => 'nullable|string|max:5',
            'alibaba_ship_to_address' => 'nullable|string|max:300',
            'alibaba_ship_to_city' => 'nullable|string|max:120',
            'alibaba_ship_to_state' => 'nullable|string|max:60',
            'alibaba_ship_to_zip' => 'nullable|string|max:20',
            'alibaba_language' => 'nullable|string|max:10',
            'alibaba_auto_sync' => 'nullable',
            'alibaba_sync_on_product_view' => 'nullable',
            'alibaba_sync_on_add_to_cart' => 'nullable',
            'alibaba_sync_on_checkout' => 'nullable',
        ]);

        try {
            $updated = $this->authService->saveSettings($validated);
            return response()->json([
                'success' => true,
                'message' => 'Alibaba settings saved securely.',
                'data' => $updated,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function status(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->authService->getSanitizedSettingsForAdmin(),
        ]);
    }

    public function oauthUrl(Request $request): JsonResponse
    {
        $redirectUri = (string) ($request->query('redirect_uri') ?: $this->authService->getConfiguration()['callback_url'] ?: url('/settings/alibaba/callback'));

        try {
            $url = $this->authService->getOAuthAuthorizationUrl($redirectUri);
            return response()->json([
                'success' => true,
                'data' => [
                    'authorization_url' => $url,
                    'redirect_uri' => $redirectUri,
                ],
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function exchangeToken(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => 'required|string',
            'redirect_uri' => 'nullable|string|max:500',
        ]);

        try {
            $data = $this->authService->createTokenFromCode(
                $validated['code'],
                $validated['redirect_uri'] ?? null
            );

            return response()->json([
                'success' => true,
                'message' => 'Alibaba OAuth token generated successfully!',
                'data' => $data,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function refreshToken(): JsonResponse
    {
        try {
            $data = $this->authService->refreshAccessToken();
            return response()->json([
                'success' => true,
                'message' => 'Alibaba Access Token renewed successfully!',
                'data' => $data,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function testConnection(): JsonResponse
    {
        try {
            $result = $this->alibabaService->testConnection();
            return response()->json([
                'success' => true,
                'message' => $result['message'] ?? 'Connected successfully.',
                'data' => $result,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function search(Request $request): JsonResponse
    {
        $keyword = trim((string) $request->query('keyword', ''));
        $page = max(1, (int) $request->query('page', 1));
        $size = max(1, min(50, (int) $request->query('size', 20)));
        $filters = [
            'min_price' => $request->query('min_price'),
            'max_price' => $request->query('max_price'),
            'max_moq' => $request->query('max_moq'),
            'product_type' => $request->query('product_type'),
            'ship_from' => $request->query('ship_from'),
            'ship_to_country' => $request->query('ship_to_country'),
            'currency' => $request->query('currency'),
            'language' => $request->query('language'),
        ];

        try {
            $result = $this->alibabaService->searchProducts($keyword, $page, $size, $filters);
            return response()->json([
                'success' => true,
                'data' => $result,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function parse(Request $request): JsonResponse
    {
        $url = trim((string) $request->query('url', $request->query('product_id', '')));
        if ($url === '') {
            return response()->json([
                'success' => false,
                'message' => 'Product URL or ID is required.',
            ], 422);
        }

        try {
            $detail = $this->alibabaService->getProductDetail($url);
            return response()->json([
                'success' => true,
                'data' => $detail,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function detail(string $productId): JsonResponse
    {
        try {
            $detail = $this->alibabaService->getProductDetail($productId);
            return response()->json([
                'success' => true,
                'data' => $detail,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function import(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_id_or_url' => 'required|string',
            'profit_margin_percent' => 'nullable|numeric|gt:0|max:1000',
            'markup_type' => 'nullable|string|in:percentage,fixed',
            'category_id' => 'required|integer|exists:categories,id',
            'default_stock' => 'nullable|integer|min:0',
            'status' => 'nullable|string|in:published,draft',
        ]);

        try {
            $product = $this->importService->importProduct(
                $validated['product_id_or_url'],
                isset($validated['profit_margin_percent']) ? (float) $validated['profit_margin_percent'] : null,
                isset($validated['category_id']) ? (int) $validated['category_id'] : null,
                isset($validated['default_stock']) ? (int) $validated['default_stock'] : null,
                $validated['status'] ?? null,
                $validated['markup_type'] ?? 'percentage'
            );

            return response()->json([
                'success' => true,
                'message' => 'Alibaba product imported successfully.',
                'data' => $product,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function bulkImport(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_ids_or_urls' => 'required|array|min:1|max:100',
            'product_ids_or_urls.*' => 'required|string',
            'profit_margin_percent' => 'nullable|numeric|gt:0|max:1000',
            'markup_type' => 'nullable|string|in:percentage,fixed',
            'category_id' => 'required|integer|exists:categories,id',
            'default_stock' => 'nullable|integer|min:0',
            'status' => 'nullable|string|in:published,draft',
            'sync' => 'nullable|boolean',
        ]);

        $items = array_values(array_unique(array_filter(array_map('trim', $validated['product_ids_or_urls']))));
        $batchId = 'alb_' . Str::random(12);
        $filePath = "alibaba_imports/{$batchId}.json";

        $batchData = [
            'batch_id' => $batchId,
            'database' => (string) config('database.connections.mysql.database'),
            'status' => 'pending',
            'total_items' => count($items),
            'processed_count' => 0,
            'successful_count' => 0,
            'failed_count' => 0,
            'profit_margin_percent' => $validated['profit_margin_percent'] ?? null,
            'markup_type' => $validated['markup_type'] ?? 'percentage',
            'category_id' => $validated['category_id'] ?? null,
            'default_stock' => $validated['default_stock'] ?? null,
            'product_status' => $validated['status'] ?? null,
            'created_at' => now()->toDateTimeString(),
            'items' => array_map(fn ($i) => ['product_id_or_url' => $i, 'status' => 'pending'], $items),
        ];

        Storage::disk('local')->put($filePath, json_encode($batchData, JSON_PRETTY_PRINT));

        if (!empty($validated['sync'])) {
            $results = $this->importService->bulkImportProducts(
                $items,
                isset($validated['profit_margin_percent']) ? (float) $validated['profit_margin_percent'] : null,
                isset($validated['category_id']) ? (int) $validated['category_id'] : null,
                isset($validated['default_stock']) ? (int) $validated['default_stock'] : null,
                $validated['status'] ?? null,
                null,
                $validated['markup_type'] ?? 'percentage'
            );

            $batchData['status'] = 'completed';
            $batchData['processed_count'] = count($items);
            $batchData['successful_count'] = count(array_filter($results, fn ($r) => ($r['status'] ?? '') === 'completed'));
            $batchData['failed_count'] = count(array_filter($results, fn ($r) => ($r['status'] ?? '') === 'failed'));
            $batchData['items'] = $results;
            $batchData['completed_at'] = now()->toDateTimeString();
            Storage::disk('local')->put($filePath, json_encode($batchData, JSON_PRETTY_PRINT));

            return response()->json([
                'success' => true,
                'message' => 'Alibaba bulk import completed.',
                'batch_id' => $batchId,
                'data' => $batchData,
            ]);
        }

        ProcessAlibabaBulkImportJob::dispatch($batchId);

        return response()->json([
            'success' => true,
            'background' => true,
            'message' => 'Alibaba bulk import batch queued.',
            'batch_id' => $batchId,
            'data' => $batchData,
        ]);
    }

    public function getBulkImportBatches(): JsonResponse
    {
        $currentDb = (string) config('database.connections.mysql.database');
        $files = Storage::disk('local')->files('alibaba_imports');
        $batches = [];

        foreach ($files as $file) {
            if (!str_ends_with($file, '.json')) {
                continue;
            }
            $content = json_decode((string) Storage::disk('local')->get($file), true);
            if ($content && (empty($content['database']) || $content['database'] === $currentDb)) {
                $batches[] = $content;
            }
        }

        usort($batches, fn ($a, $b) => strcmp($b['created_at'] ?? '', $a['created_at'] ?? ''));

        return response()->json([
            'success' => true,
            'data' => array_slice($batches, 0, 30),
        ]);
    }

    public function getBulkImportStatus(string $batchId): JsonResponse
    {
        $filePath = "alibaba_imports/{$batchId}.json";
        if (!Storage::disk('local')->exists($filePath)) {
            return response()->json([
                'success' => false,
                'message' => 'Batch not found.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => json_decode((string) Storage::disk('local')->get($filePath), true),
        ]);
    }

    public function processBatch(string $batchId): JsonResponse
    {
        $filePath = "alibaba_imports/{$batchId}.json";
        if (!Storage::disk('local')->exists($filePath)) {
            return response()->json([
                'success' => false,
                'message' => 'Batch not found.',
            ], 404);
        }

        ProcessAlibabaBulkImportJob::dispatch($batchId);

        return response()->json([
            'success' => true,
            'message' => 'Alibaba batch dispatched.',
            'batch_id' => $batchId,
        ]);
    }

    public function syncProduct(int $productId): JsonResponse
    {
        $product = Product::findOrFail($productId);
        $res = $this->inventoryService->syncProduct($product);

        return response()->json([
            'success' => (bool) ($res['synced'] ?? false),
            'data' => $res,
        ], ($res['synced'] ?? false) ? 200 : 422);
    }

    public function inventory(Request $request, string $productId): JsonResponse
    {
        try {
            $data = $this->alibabaService->getProductInventory(
                $productId,
                $request->query('ship_from'),
                $request->query('ship_to')
            );
            return response()->json(['success' => true, 'data' => $data]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function recommendations(Request $request, string $productId): JsonResponse
    {
        try {
            $data = $this->alibabaService->getRecommendations(
                $productId,
                (int) $request->query('type', 2),
                max(1, (int) $request->query('page', 1)),
                max(1, min(50, (int) $request->query('size', 20)))
            );
            return response()->json(['success' => true, 'data' => $data]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function createOrder(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'local_order_id' => 'nullable|integer|exists:orders,id',
            'channel_refer_id' => 'required|string',
            'logistics_detail' => 'required|array',
            'product_list' => 'required|array|min:1',
            'remark' => 'nullable|string',
        ]);

        if (!empty($validated['local_order_id'])) {
            $localOrder = Order::find((int) $validated['local_order_id']);
            if ($localOrder && !empty($localOrder->alibaba_order_id)) {
                return response()->json(['success' => true, 'message' => 'Already submitted to Alibaba.', 'data' => ['trade_id' => $localOrder->alibaba_order_id]]);
            }
            $isCod = $localOrder && in_array(strtolower((string) $localOrder->payment_method), ['cod','cash_on_delivery','cash'], true);
            if ($localOrder && (in_array(strtolower((string) $localOrder->status), ['cancelled','refunded'], true)
                || (!$isCod && !in_array(strtolower((string) $localOrder->payment_status), ['paid','partially_refunded'], true)))) {
                return response()->json(['success' => false, 'message' => 'Only paid (or COD) orders can be sent to the supplier.'], 422);
            }
        }
        try {
            $payload = [
                'channel_refer_id' => $validated['channel_refer_id'],
                'logistics_detail' => json_encode($validated['logistics_detail'], JSON_UNESCAPED_SLASHES),
                'product_list' => json_encode($validated['product_list'], JSON_UNESCAPED_SLASHES),
            ];
            if (!empty($validated['remark'])) {
                $payload['remark'] = $validated['remark'];
            }

            $res = $this->alibabaService->createBuyNowOrder($payload);

            if (!empty($validated['local_order_id']) && !empty($res['trade_id'])) {
                Order::where('id', (int) $validated['local_order_id'])->update([
                    'alibaba_order_id' => (string) $res['trade_id'],
                    'alibaba_order_status' => 'created',
                ]);
            }

            return response()->json(['success' => true, 'data' => $res]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function orderTracking(string $tradeId): JsonResponse
    {
        try {
            $tracking = $this->alibabaService->getOrderTracking($tradeId);
            return response()->json(['success' => true, 'data' => $tracking]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }
}
