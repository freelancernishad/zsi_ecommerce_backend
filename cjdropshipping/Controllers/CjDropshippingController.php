<?php

namespace CjDropshipping\Controllers;

use App\Http\Controllers\Controller;
use App\Support\CountryCode;
use App\Support\ImportBatchFile;
use CjDropshipping\Services\CjDropshippingService;
use CjDropshipping\Services\CjImportService;
use App\Models\Order;
use Illuminate\Http\Request;
use Exception;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use CjDropshipping\Jobs\ProcessCjBulkImportJob;

class CjDropshippingController extends Controller
{
    protected CjDropshippingService $cjService;
    protected CjImportService $cjImportService;

    public function __construct(CjDropshippingService $cjService, CjImportService $cjImportService)
    {
        $this->cjService = $cjService;
        $this->cjImportService = $cjImportService;
    }

    /**
     * Search products live on CJ Dropshipping.
     */
    public function search(Request $request)
    {
        $keyword = $request->query('keyword', 'hoodie');
        $page = (int) $request->query('page', 1);
        $size = (int) $request->query('size', 20);
        $categoryId = $request->query('category_id');
        $countryCode = $request->query('country_code');
        $minPrice = $request->has('min_price') && $request->query('min_price') !== null ? (float) $request->query('min_price') : null;
        $maxPrice = $request->has('max_price') && $request->query('max_price') !== null ? (float) $request->query('max_price') : null;
        $freeShipping = $request->has('free_shipping') && $request->query('free_shipping') !== null ? (int) $request->query('free_shipping') : null;
        $videoOnly = $request->has('video_only') && (int)$request->query('video_only') === 1 ? 10 : null;

        try {
            $result = $this->cjService->searchProducts(
                $keyword,
                $page,
                $size,
                $categoryId,
                $countryCode,
                $minPrice,
                $maxPrice,
                $freeShipping,
                $videoOnly
            );
            return response()->json($result);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get CJ product details by CJ Product ID (PID).
     */
    public function detail($pid)
    {
        try {
            $productData = $this->cjService->getProductDetail($pid);

            if (!$productData) {
                return response()->json([
                    'success' => false,
                    'message' => 'Product not found on CJ Dropshipping',
                ], 404);
            }

            return response()->json([
                'success' => true,
                'data' => $productData,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Import a CJ product to local Laravel database.
     */
    public function import(Request $request)
    {
        $request->validate([
            'cj_product_id' => 'required|string',
            'profit_margin_percent' => 'nullable|numeric|min:-99',
            'markup_type' => 'nullable|string|in:percentage,fixed',
            'category_id' => 'required|exists:categories,id',
        ]);

        $cjProductId = $request->input('cj_product_id');
        $profitMargin = (float) $request->input('profit_margin_percent', 0);
        $markupType = (string) $request->input('markup_type', 'percentage');
        $categoryId = $request->input('category_id');

        try {
            $importedProduct = $this->cjImportService->importCjProduct(
                $cjProductId,
                $profitMargin,
                $categoryId ? (int) $categoryId : null,
                $markupType
            );

            return response()->json([
                'success' => true,
                'message' => 'Product imported successfully to local store!',
                'data' => $importedProduct->load(['images', 'variants']),
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Bulk import multiple CJ products. Spawns an asynchronous background CLI process without cron job or queue workers.
     */
    public function bulkImport(Request $request)
    {
        $request->validate([
            'cj_product_ids' => 'required|array|min:1',
            'cj_product_ids.*' => 'required|string',
            'profit_margin_percent' => 'nullable|numeric|min:-99',
            'markup_type' => 'nullable|string|in:percentage,fixed',
            'category_id' => 'required|exists:categories,id',
            'sync' => 'nullable|boolean',
        ]);

        $cjProductIds = $request->input('cj_product_ids');
        $profitMargin = (float) $request->input('profit_margin_percent', 0);
        $markupType = (string) $request->input('markup_type', 'percentage');
        $categoryId = $request->input('category_id');
        $isSync = $request->boolean('sync', false);

        // If sync flag explicitly requested and single item, process synchronously
        if ($isSync && count($cjProductIds) === 1) {
            @set_time_limit(300);
            try {
                $result = $this->cjImportService->bulkImportCjProducts(
                    $cjProductIds,
                    $profitMargin,
                    $categoryId ? (int) $categoryId : null,
                    null,
                    $markupType
                );

                return response()->json([
                    'success' => true,
                    'message' => "Successfully imported {$result['successful']} of {$result['total']} products to store!",
                    'data' => $result,
                ]);
            } catch (Exception $e) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 500);
            }
        }

        // Automatic Zero-Cron Background Execution: Save batch payload & spawn CLI process asynchronously
        $batchId = 'cj_batch_' . uniqid() . '_' . time();
        $batchPayload = [
            'batch_id' => $batchId,
            'database' => config('database.connections.mysql.database'),
            'status' => 'pending',
            'created_at' => now()->toDateTimeString(),
            'pids' => $cjProductIds,
            'profit_margin_percent' => $profitMargin,
            'markup_type' => $markupType,
            'category_id' => $categoryId ? (int) $categoryId : null,
            'total' => count($cjProductIds),
        ];

        Storage::disk('local')->put("cj_imports/{$batchId}.json", json_encode($batchPayload, JSON_PRETTY_PRINT));

        // Spawn background CLI process (works on both Windows & Linux without cron job or queue workers)
        $phpBinary = $this->getPhpCliBinary();
        $artisanPath = base_path('artisan');
        $cmd = escapeshellarg($phpBinary) . ' ' . escapeshellarg($artisanPath) . ' cj:process-bulk-import ' . escapeshellarg($batchId);

        $spawned = $this->spawnBackgroundProcess($cmd);

        if (!$spawned) {
            // Fallback to queue if background process spawn failed or exec disabled on live server
            try {
                Artisan::queue('cj:process-bulk-import', ['batchId' => $batchId]);
            } catch (Exception $e) {
                Log::error("Failed to queue CJ bulk import batch {$batchId}: " . $e->getMessage());
            }
        }

        return response()->json([
            'success' => true,
            'background' => true,
            'batch_id' => $batchId,
            'total' => count($cjProductIds),
            'message' => "Bulk import of " . count($cjProductIds) . " products started in the background! You can safely navigate away.",
        ]);
    }

    /**
     * Check status of a background bulk import batch.
     */
    public function getBulkImportStatus($batchId)
    {
        $filePath = ImportBatchFile::path('cj_imports', (string) $batchId);

        if ($filePath === null) {
            return response()->json([
                'success' => false,
                'message' => 'Batch file not found',
            ], 404);
        }

        $data = json_decode(Storage::disk('local')->get($filePath), true);

        return response()->json([
            'success' => true,
            'data' => $data,
        ])->header('Cache-Control', 'no-cache, no-store, max-age=0, must-revalidate');
    }

    /**
     * Get list of all CJ bulk import batches history.
     */
    public function getBulkImportBatches()
    {
        $currentDb = (string) config('database.connections.mysql.database');
        $files = Storage::disk('local')->files('cj_imports');
        $batches = [];

        foreach ($files as $file) {
            if (str_ends_with($file, '.json')) {
                $content = Storage::disk('local')->get($file);
                $data = json_decode($content, true);
                if ($data && isset($data['batch_id'])) {
                    if (!empty($data['database']) && $data['database'] !== $currentDb) {
                        continue;
                    }
                    $batches[] = $data;
                }
            }
        }

        usort($batches, function ($a, $b) {
            return strcmp($b['created_at'] ?? '', $a['created_at'] ?? '');
        });

        return response()->json([
            'success' => true,
            'data' => array_slice($batches, 0, 50),
        ])->header('Cache-Control', 'no-cache, no-store, max-age=0, must-revalidate');
    }

    /**
     * Manually trigger processing of a pending batch.
     */
    public function processBatch($batchId)
    {
        $filePath = ImportBatchFile::path('cj_imports', (string) $batchId);
        if ($filePath === null) {
            return response()->json([
                'success' => false,
                'message' => 'Batch file not found',
            ], 404);
        }

        try {
            $batchData = json_decode(Storage::disk('local')->get($filePath), true);
            if (empty($batchData['database'])) {
                $batchData['database'] = config('database.connections.mysql.database');
            }
            $batchData['status'] = 'pending';
            unset($batchData['completed_at']);
            unset($batchData['result']);
            Storage::disk('local')->put($filePath, json_encode($batchData, JSON_PRETTY_PRINT));

            $phpBinary = $this->getPhpCliBinary();
            $artisanPath = base_path('artisan');
            $cmd = escapeshellarg($phpBinary) . ' ' . escapeshellarg($artisanPath) . ' cj:process-bulk-import ' . escapeshellarg($batchId);

            $spawned = $this->spawnBackgroundProcess($cmd);

            if (!$spawned) {
                Artisan::call('cj:process-bulk-import', ['batchId' => $batchId]);
            }

            return response()->json([
                'success' => true,
                'message' => "Triggered processing for CJ batch {$batchId}",
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Cross-platform helper to launch asynchronous background CLI command.
     */
    protected function spawnBackgroundProcess(string $cmd): bool
    {
        $disabled = array_map('trim', explode(',', ini_get('disable_functions') ?: ''));

        try {
            if (str_starts_with(strtoupper(PHP_OS), 'WIN')) {
                if (!in_array('popen', $disabled) && function_exists('popen')) {
                    pclose(popen("start \"\" /B {$cmd}", "r"));
                    return true;
                }
            } else {
                if (!in_array('exec', $disabled) && function_exists('exec')) {
                    exec("{$cmd} > /dev/null 2>&1 &");
                    return true;
                } elseif (!in_array('shell_exec', $disabled) && function_exists('shell_exec')) {
                    shell_exec("{$cmd} > /dev/null 2>&1 &");
                    return true;
                } elseif (!in_array('popen', $disabled) && function_exists('popen')) {
                    pclose(popen("{$cmd} > /dev/null 2>&1 &", "r"));
                    return true;
                }
            }
        } catch (Exception $e) {
            Log::warning("spawnBackgroundProcess failed: " . $e->getMessage());
        }

        return false;
    }

    /**
     * Resolve the proper PHP CLI binary executable (fixes PHP-FPM / CGI issues on live servers).
     */
    protected function getPhpCliBinary(): string
    {
        $phpBinary = PHP_BINARY;

        // If running under FPM/CGI/LiteSpeed webserver, PHP_BINARY cannot reliably run artisan CLI commands
        if (preg_match('/fpm|cgi|lsphp/i', $phpBinary)) {
            if (defined('PHP_BINDIR') && file_exists(PHP_BINDIR . '/php') && is_executable(PHP_BINDIR . '/php')) {
                return PHP_BINDIR . '/php';
            }

            $candidates = [
                '/usr/local/bin/php',
                '/usr/bin/php',
                '/usr/local/bin/ea-php83',
                '/usr/local/bin/ea-php82',
                '/usr/local/bin/ea-php81',
                '/usr/local/bin/ea-php80',
                '/usr/bin/env php',
            ];

            foreach ($candidates as $candidate) {
                if (file_exists($candidate) && is_executable($candidate)) {
                    return $candidate;
                }
            }

            return 'php';
        }

        return $phpBinary;
    }

    /**
     * Calculate shipping rate for a variant to a destination country.
     */
    public function calculateShipping(Request $request)
    {
        $request->validate([
            'end_country_code' => 'required|string|size:2',
            'vid' => 'required|string',
            'quantity' => 'nullable|integer|min:1',
        ]);

        try {
            $freight = $this->cjService->calculateShipping(
                strtoupper($request->input('end_country_code')),
                $request->input('vid'),
                (int) $request->input('quantity', 1)
            );

            return response()->json([
                'success' => true,
                'data' => $freight,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Fulfill an order with CJ Dropshipping. One request at a time per order, so a double click cannot send it twice.
     */
    public function fulfillOrder(Request $request, $orderId)
    {
        $request->validate(['logistic_name' => 'nullable|string|max:100']);
        $lock = Cache::lock('cj-fulfill-order-' . \App\Services\TenantDatabaseManager::currentDatabase() . '-' . (int) $orderId, 180);
        if (!$lock->get()) {
            return response()->json(['success' => false, 'message' => 'This order is being sent to CJ Dropshipping right now.'], 409);
        }

        try {
            return $this->sendOrderToCj($orderId, trim((string) $request->input('logistic_name')));
        } finally {
            $lock->release();
        }
    }

    private function sendOrderToCj($orderId, string $logisticName)
    {
        $order = Order::with(['items.product', 'items.variant'])->findOrFail($orderId);
        if (!empty($order->cj_order_id)) {
            return response()->json(['success' => true, 'message' => 'Already submitted to CJ Dropshipping.', 'data' => ['orderId' => $order->cj_order_id, 'status' => $order->cj_order_status]]);
        }
        $isCod = in_array(strtolower((string) $order->payment_method), ['cod','cash_on_delivery','cash'], true);
        if (in_array(strtolower((string) $order->status), ['cancelled','refunded'], true)
            || (!$isCod && !in_array(strtolower((string) $order->payment_status), ['paid','partially_refunded'], true))) {
            return response()->json(['success' => false, 'message' => 'Only paid (or COD) orders can be sent to the supplier.'], 422);
        }

        $cjItems = [];
        $skippedItems = [];
        foreach ($order->items as $item) {
            if ($item->variant && $item->variant->cj_vid) {
                $cjItems[] = [
                    'vid' => $item->variant->cj_vid,
                    'quantity' => $item->quantity,
                ];
            } else {
                $skippedItems[] = [
                    'order_item_id' => $item->id,
                    'product_id' => $item->product_id,
                    'name' => $item->product?->name,
                    'quantity' => $item->quantity,
                ];
            }
        }

        if (empty($cjItems)) {
            return response()->json([
                'success' => false,
                'message' => 'No CJ Dropshipping items found in this order.',
            ], 400);
        }

        $countryCode = CountryCode::fromName($order->shipping_country);
        if (!$countryCode) {
            return response()->json([
                'success' => false,
                'message' => "The country '{$order->shipping_country}' of this order is not known. Please correct the shipping address first.",
            ], 422);
        }

        $orderPayload = [
            'orderNumber' => $order->order_number,
            'shippingZip' => $order->shipping_zip_code ?? '',
            'shippingCountryCode' => $countryCode,
            'shippingCountry' => $order->shipping_country,
            'shippingProvince' => $order->shipping_state ?? '',
            'shippingCity' => $order->shipping_city ?? '',
            'shippingAddress' => $order->shipping_street_address ?? '',
            'shippingCustomerName' => trim(($order->shipping_first_name ?? '') . ' ' . ($order->shipping_last_name ?? '')),
            'shippingPhone' => $order->shipping_phone ?? '',
            'products' => $cjItems,
        ];

        try {
            if ($logisticName === '') {
                // CJ needs one of its own shipping methods; without a choice the cheapest one is used.
                $logisticName = (string) (collect($this->cjService->shippingOptions($countryCode, $cjItems))
                    ->filter(fn ($option) => !empty($option['logisticName']))
                    ->sortBy(fn ($option) => (float) ($option['logisticPrice'] ?? PHP_INT_MAX))
                    ->first()['logisticName'] ?? '');
            }
            if ($logisticName === '') {
                return response()->json([
                    'success' => false,
                    'message' => "CJ Dropshipping has no shipping method to {$order->shipping_country} for these items.",
                ], 422);
            }

            $cjResponse = $this->cjService->createOrder($orderPayload + ['logisticName' => $logisticName]);

            if (isset($cjResponse['code']) && $cjResponse['code'] === 200) {
                $order->update([
                    'cj_order_id' => $cjResponse['data']['orderId'] ?? ('CJ-' . time()),
                    'cj_order_status' => 'Submitted',
                    'fulfillment_status' => 'processing',
                    'supplier_order_status' => 'submitted_cj',
                    'supplier_order_ref' => (string) ($cjResponse['data']['orderId'] ?? ''),
                ]);

                return response()->json([
                    'success' => true,
                    'message' => $skippedItems
                        ? 'Order submitted to CJ Dropshipping, but ' . count($skippedItems) . ' item(s) are not linked to CJ and were not sent.'
                        : 'Order submitted to CJ Dropshipping successfully!',
                    'data' => (array) ($cjResponse['data'] ?? []) + ['logistic_name' => $logisticName, 'skipped_items' => $skippedItems],
                ]);
            }

            return response()->json([
                'success' => false,
                'message' => $cjResponse['message'] ?? 'CJ Order submission failed',
            ], 500);

        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }
}
