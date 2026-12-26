<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SiteSetting;
use App\Services\AmazonManualSmartSyncJobService;
use App\Services\AmazonSmartSyncService;
use Exception;
use Illuminate\Http\Request;

class AmazonSyncSettingsController extends Controller
{
    protected AmazonSmartSyncService $smartSyncService;
    protected AmazonManualSmartSyncJobService $manualJobService;

    public function __construct(
        AmazonSmartSyncService $smartSyncService,
        AmazonManualSmartSyncJobService $manualJobService
    ) {
        $this->smartSyncService = $smartSyncService;
        $this->manualJobService = $manualJobService;
    }

    /** Keys that are saved but never sent back to a browser. */
    private const SECRET_KEYS = ['paapi_access_key', 'paapi_secret_key', 'keepa_api_key'];

    /** The answer only says whether a key is saved: has_<key> true or false. */
    private function withoutSecrets(array $config): array
    {
        foreach (self::SECRET_KEYS as $key) {
            $config['has_' . $key] = trim((string) ($config[$key] ?? '')) !== '';
            unset($config[$key]);
        }

        return $config;
    }

    /**
     * Get Amazon Smart Sync settings, usage analytics, tier breakdown, and cron instructions.
     */
    public function status()
    {
        try {
            $status = $this->smartSyncService->getSystemStatus();
            $status['config'] = $this->withoutSecrets($status['config']);
            // Server paths are only for the person who sets up the cron job.
            if (!auth('admin')->user()?->hasRole('super_admin')) {
                $status['server_environment'] = null;
            }

            return response()->json([
                'success' => true,
                'data' => $status,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to load Amazon Sync status: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Save switchable Amazon Sync settings.
     */
    public function updateSettings(Request $request)
    {
        $validated = $request->validate([
            'enabled' => 'nullable|in:0,1,true,false',
            'sync_provider' => 'nullable|string|in:custom_scraper_api,brightdata_lightweight,paapi,keepa,brightdata_dataset,direct_http',
            'detail_view_primary_provider' => 'nullable|string|in:,custom_scraper_api,brightdata_lightweight,paapi,keepa,brightdata_dataset,direct_http',
            'detail_view_secondary_provider' => 'nullable|string|in:,custom_scraper_api,brightdata_lightweight,paapi,keepa,brightdata_dataset,direct_http',
            'custom_scraper_api_url' => 'nullable|string|max:255',
            'sync_frequency_hours' => 'nullable|integer|min:1|max:720',
            'batch_limit' => 'nullable|integer|min:1|max:500',
            'rate_limit_delay_ms' => 'nullable|integer|min:0|max:10000',

            // Phase 1
            'lightweight_mode' => 'nullable|in:0,1,true,false',
            'sync_variant_stock' => 'nullable|in:0,1,true,false',
            'force_us_location' => 'nullable|in:0,1,true,false',
            'us_zip_code' => 'nullable|string|max:15',
            'published_only' => 'nullable|in:0,1,true,false',
            'smart_retry_enabled' => 'nullable|in:0,1,true,false',
            'max_consecutive_failures' => 'nullable|integer|min:1|max:20',
            'direct_http_first' => 'nullable|in:0,1,true,false',

            // Phase 2
            'tiered_sync_enabled' => 'nullable|in:0,1,true,false',
            'hot_product_days' => 'nullable|integer|min:1|max:90',
            'hot_min_views' => 'nullable|integer|min:1|max:1000',
            'hot_sync_hours' => 'nullable|integer|min:1|max:720',
            'active_sync_hours' => 'nullable|integer|min:1|max:720',
            'skip_cold_products' => 'nullable|in:0,1,true,false',
            'cold_threshold_days' => 'nullable|integer|min:1|max:365',

            'jit_sync_enabled' => 'nullable|in:0,1,true,false',
            'jit_on_product_view' => 'nullable|in:0,1,true,false',
            'jit_on_add_to_cart' => 'nullable|in:0,1,true,false',
            'jit_on_checkout' => 'nullable|in:0,1,true,false',
            'jit_stale_hours' => 'nullable|integer|min:1|max:168',

            // Phase 3 Credentials
            'paapi_access_key' => 'nullable|string|max:255',
            'paapi_secret_key' => 'nullable|string|max:255',
            'paapi_partner_tag' => 'nullable|string|max:120',
            'paapi_region' => 'nullable|string|max:60',
            'paapi_host' => 'nullable|string|max:120',

            'keepa_api_key' => 'nullable|string|max:255',
            'keepa_domain' => 'nullable|integer|min:1|max:12',

            'brightdata_dataset_id' => 'nullable|string|max:120',

            // Phase 4 Guardrails & Pricing
            'daily_request_cap_enabled' => 'nullable|in:0,1,true,false',
            'daily_request_cap' => 'nullable|integer|min:0|max:1000000',
            'detail_view_daily_cap' => 'nullable|integer|min:0|max:1000000',
            'monthly_budget_usd' => 'nullable|numeric|min:0|max:10000',
            'estimated_cost_per_1k_requests' => 'nullable|numeric|min:0|max:100',

            'default_markup_percent' => 'nullable|numeric|min:-99|max:500',
            'markup_mode' => 'nullable|string|in:product_field_or_preserve,cost_only_keep_price,global_markup',
            'default_stock' => 'nullable|integer|min:1|max:10000',
            'stock_out_action' => 'nullable|string|in:variant_zero_keep_visible,unpublish_product',
            'auto_restock_enabled' => 'nullable|in:0,1,true,false',
            'price_increase_action' => 'nullable|string|in:auto_update_markup,keep_current_price',
            'price_decrease_action' => 'nullable|string|in:keep_higher_margin,update_lower_price',

            'clear_secrets' => 'nullable|array',
            'clear_secrets.*' => 'string|in:' . implode(',', self::SECRET_KEYS),
        ]);

        // The page cannot show a saved key, so an empty field means "keep the old one".
        // A key is only removed when it is named in clear_secrets.
        $clearSecrets = $validated['clear_secrets'] ?? [];
        unset($validated['clear_secrets']);
        foreach (self::SECRET_KEYS as $key) {
            if (trim((string) ($validated[$key] ?? '')) !== '') {
                continue;
            }
            unset($validated[$key]);
            if (in_array($key, $clearSecrets, true)) {
                $validated[$key] = '';
            }
        }

        // Normalize booleans to '1' / '0' for SiteSetting consistency
        $boolKeys = [
            'enabled', 'lightweight_mode', 'sync_variant_stock', 'force_us_location', 'published_only', 'smart_retry_enabled', 'direct_http_first',
            'tiered_sync_enabled', 'skip_cold_products', 'jit_sync_enabled', 'jit_on_product_view',
            'jit_on_add_to_cart', 'jit_on_checkout', 'daily_request_cap_enabled', 'auto_restock_enabled',
        ];
        foreach ($boolKeys as $bk) {
            if (array_key_exists($bk, $validated)) {
                $validated[$bk] = in_array((string) $validated[$bk], ['1', 'true'], true) ? '1' : '0';
            }
        }

        try {
            $updated = $this->smartSyncService->saveConfig($validated);
            if (array_key_exists('jit_on_product_view', $validated)) {
                SiteSetting::setValue('amazon_sync_on_product_view', $validated['jit_on_product_view'], 'amazon');
            }
            return response()->json([
                'success' => true,
                'message' => 'Amazon Sync settings saved successfully!',
                'data' => $this->withoutSecrets($updated),
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to save settings: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Trigger a manual Amazon Smart Sync batch in the background queue.
     */
    public function triggerSync(Request $request)
    {
        $config = $this->smartSyncService->getConfig();
        $limit = $request->input('limit') ? (int) $request->input('limit') : (int) ($config['batch_limit'] ?? 20);
        $tier = (string) $request->input('tier', 'all');
        $force = (bool) $request->input('force', true);
        $mode = in_array((string) $request->input('mode', 'full'), ['full', 'price_stock'], true)
            ? (string) $request->input('mode', 'full')
            : 'full';

        try {
            $result = $this->manualJobService->enqueue($limit, $tier, $force, null, $mode);
            $job = $result['job'];
            $alreadyRunning = (bool) ($result['already_running'] ?? false);

            return response()->json([
                'success' => true,
                'queued' => true,
                'already_running' => $alreadyRunning,
                'message' => $alreadyRunning
                    ? 'A manual Amazon Smart Sync batch is already running in the background.'
                    : "Amazon Smart Sync queued in background (limit: {$job['limit']}, tier: {$job['tier']}).",
                'data' => $job,
            ], 202);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to queue manual sync: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get the latest Manual Amazon Smart Sync background job status & progress.
     */
    public function manualJobStatus()
    {
        try {
            return response()->json([
                'success' => true,
                'data' => $this->manualJobService->getLatestJobState(),
            ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
              ->header('Pragma', 'no-cache');
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to load manual sync job status: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function controlManualJob(Request $request)
    {
        $action = strtolower(trim((string) $request->input('action', '')));
        if (!in_array($action, ['pause', 'resume', 'cancel'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid action. Allowed: pause, resume, cancel.',
            ], 422);
        }

        try {
            $job = match ($action) {
                'pause' => $this->manualJobService->pause(),
                'resume' => $this->manualJobService->resume(),
                'cancel' => $this->manualJobService->cancel(),
            };

            return response()->json([
                'success' => true,
                'message' => $job['message'] ?? "Manual sync {$action}d.",
                'data' => $job,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => "Failed to {$action} manual sync job: " . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Test a sync provider with a sample ASIN.
     */
    public function testProvider(Request $request)
    {
        $provider = (string) $request->input('provider', 'brightdata_lightweight');
        $asin = $request->input('asin');

        try {
            $result = $this->smartSyncService->testProvider($provider, $asin);
            return response()->json([
                'success' => true,
                'message' => "Provider '{$provider}' connected successfully!",
                'data' => $result,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Reset daily or monthly API request usage counters.
     */
    public function resetUsage(Request $request)
    {
        $scope = (string) $request->input('scope', 'daily');
        try {
            $usage = $this->smartSyncService->resetUsage($scope);
            return response()->json([
                'success' => true,
                'message' => 'Usage counter reset successfully.',
                'data' => $usage,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Unpause one or all auto-paused ASINs.
     */
    public function unpauseAsins(Request $request)
    {
        $asin = $request->input('asin');
        try {
            $usage = $this->smartSyncService->unpauseAsins($asin);
            return response()->json([
                'success' => true,
                'message' => $asin ? "ASIN {$asin} unpaused." : 'All paused ASINs cleared.',
                'data' => $usage,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * List all Amazon products with pagination, search & filter for manual sync.
     */
    public function listProducts(Request $request)
    {
        try {
            $data = $this->smartSyncService->listAmazonProducts([
                'search' => $request->query('search', ''),
                'status' => $request->query('status', 'all'),
                'per_page' => $request->query('per_page', 20),
            ]);

            $runHistory = json_decode((string) SiteSetting::getValue('auto_sync_run_history', '[]', 'amazon_sync'), true);
            if (!is_array($runHistory)) {
                $runHistory = [];
            }

            return response()->json([
                'success' => true,
                'data' => $data,
                'run_history' => $runHistory,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to load Amazon products: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get all matching Amazon product IDs for chunked Sync All.
     */
    public function productIds(Request $request)
    {
        try {
            $ids = $this->smartSyncService->getAllAmazonProductIds(
                (string) $request->query('status', 'all'),
                (string) $request->query('search', '')
            );

            return response()->json([
                'success' => true,
                'data' => [
                    'ids' => $ids,
                    'total' => count($ids),
                ],
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch Amazon product IDs: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Manually sync specific Amazon product IDs (single, selected, or a chunk of Sync All).
     */
    public function syncProducts(Request $request)
    {
        $isBackground = $request->boolean('background', false);
        $skipRecentHours = max(0, min(720, (int) $request->input('skip_recent_hours', 0)));
        $validated = $request->validate([
            'product_ids' => $isBackground ? 'required|array|min:1|max:500' : 'required|array|min:1|max:50',
            'product_ids.*' => 'integer',
        ]);

        try {
            if ($isBackground) {
                $ids = array_values(array_unique(array_map('intval', $validated['product_ids'])));
                $skippedCount = 0;
                if ($skipRecentHours > 0 && !empty($ids)) {
                    $cutoff = now()->subHours($skipRecentHours);
                    $recentIds = \App\Models\Product::whereIn('id', $ids)
                        ->whereNotNull('amazon_synced_at')
                        ->where('amazon_synced_at', '>', $cutoff)
                        ->pluck('id')
                        ->map(fn($id) => (int) $id)
                        ->all();
                    if (!empty($recentIds)) {
                        $recentSet = array_flip($recentIds);
                        $ids = array_values(array_filter($ids, fn($id) => !isset($recentSet[$id])));
                        $skippedCount = count($recentIds);
                    }
                }

                if (empty($ids)) {
                    return response()->json([
                        'success' => true,
                        'queued' => false,
                        'skipped' => $skippedCount,
                        'message' => "All {$skippedCount} product(s) were already synced within the last {$skipRecentHours}h — nothing queued.",
                        'data' => null,
                    ]);
                }

                $result = $this->manualJobService->enqueue(count($ids), 'all', true, null, 'full', $ids);
                $job = $result['job'];
                $alreadyRunning = (bool) ($result['already_running'] ?? false);
                $skipSuffix = $skippedCount > 0 ? " (skipped {$skippedCount} synced within {$skipRecentHours}h)" : "";

                return response()->json([
                    'success' => true,
                    'queued' => true,
                    'already_running' => $alreadyRunning,
                    'skipped' => $skippedCount,
                    'message' => $alreadyRunning
                        ? 'A background Amazon sync batch is already running. Pause or cancel it first.'
                        : "Queued " . count($ids) . " Amazon product(s) for background full resync{$skipSuffix} — safe to reload or close tab.",
                    'data' => $job,
                ], 202);
            }

            $summary = $this->smartSyncService->syncSpecificProducts($validated['product_ids']);
            return response()->json([
                'success' => true,
                'message' => "Synced {$summary['successful']}/{$summary['total_checked']} Amazon product(s).",
                'data' => $summary,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Sync failed: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Save per-product markup override (percentage / fixed / auto).
     */
    public function updateProductMarkup(Request $request)
    {
        $validated = $request->validate([
            'product_id' => 'required|integer',
            'sync_markup_type' => 'nullable|string|in:auto,percentage,fixed',
            'sync_markup_value' => 'nullable|numeric|gt:0|max:10000',
        ]);

        try {
            $data = $this->smartSyncService->updateProductMarkup(
                (int) $validated['product_id'],
                $validated['sync_markup_type'] ?? null,
                isset($validated['sync_markup_value']) ? (float) $validated['sync_markup_value'] : null
            );

            return response()->json([
                'success' => true,
                'message' => 'Product sync markup updated.',
                'data' => $data,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update product markup: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Paginated Amazon sync history logs (what changed, when synced, how long ago, store & Amazon links).
     */
    public function syncLogs(Request $request)
    {
        try {
            $data = $this->smartSyncService->listSyncHistory([
                'search' => $request->query('search', ''),
                'status' => $request->query('status', 'all'),
                'changes_only' => $request->query('changes_only', '0'),
                'per_page' => $request->query('per_page', 20),
            ]);

            $runHistory = json_decode((string) SiteSetting::getValue('auto_sync_run_history', '[]', 'amazon_sync'), true);
            if (!is_array($runHistory)) {
                $runHistory = [];
            }

            return response()->json([
                'success' => true,
                'data' => $data,
                'run_history' => $runHistory,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to load sync history: ' . $e->getMessage(),
            ], 500);
        }
    }
}
