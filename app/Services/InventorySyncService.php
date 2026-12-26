<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\InventorySyncLog;
use App\Models\SiteSetting;
use App\Support\SyncClock;
use App\Support\SyncPriceRule;
use AliExpress\Services\AliExpressService;
use CjDropshipping\Services\CjDropshippingService;
use Amazon\Services\AmazonScraperService;
use Walmart\Services\WalmartInventoryService;
use Alibaba\Services\AlibabaInventoryService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Exception;

class InventorySyncService
{
    /** How often, and over how many hours, a supplier must say "nothing here" before a product is hidden. */
    public const MISSING_ANSWERS_LIMIT = 5;
    public const MISSING_ANSWERS_HOURS = 48;

    public const DETAIL_VIEW_COOLDOWN_HOURS = 6;
    public const SETTINGS_GROUP = 'inventory_sync';
    /** site_settings.key is unique across groups and Amazon Sync uses the same names, so ours are prefixed. */
    public const SETTINGS_KEY_PREFIX = 'inventory_sync.';
    protected AliExpressService $aliExpressService;
    protected CjDropshippingService $cjService;
    protected AmazonScraperService $amazonService;
    protected ?WalmartInventoryService $walmartInventoryService;

    public function __construct(
        AliExpressService $aliExpressService,
        CjDropshippingService $cjService,
        AmazonScraperService $amazonService,
        ?WalmartInventoryService $walmartInventoryService = null
    ) {
        $this->aliExpressService = $aliExpressService;
        $this->cjService = $cjService;
        $this->amazonService = $amazonService;
        $this->walmartInventoryService = $walmartInventoryService;
    }

    protected function walmartSync(): WalmartInventoryService
    {
        return $this->walmartInventoryService ??= app(WalmartInventoryService::class);
    }

    protected function alibabaSync(): AlibabaInventoryService
    {
        return app(AlibabaInventoryService::class);
    }

    /**
     * Definitive supplier-removed signal only. Timeouts, auth/credential
     * problems, rate limits, captchas, region/country restrictions and
     * plain out-of-stock ("currently unavailable") must NEVER unpublish a
     * product — they preserve the existing listing.
     */
    public static function isDefinitiveSupplierRemoved(?string $message, ?int $httpStatus = null): bool
    {
        if ($httpStatus === 404 || $httpStatus === 410) {
            return true;
        }
        $msg = str_replace("'", '', strtolower(trim((string) $message)));
        if ($msg === '') {
            return false;
        }
        if (preg_match('/timeout|timed out|rate.?limit|too many requests|captcha|forbidden|unauthori[sz]ed|credential|access token|api key|region|country|destination|shipping to|temporarily|try again|network|connection|currently unavailable|out of stock|\b429\b|\b403\b|\b401\b|\b50[0-9]\b/', $msg)) {
            return false;
        }
        return (bool) preg_match(
            '/\b404\b|\b410\b|not found|does not exist|no longer (available|exists|offered|sold)|removed|delisted|discontinued|product (was )?deleted|listing (has )?ended|item (has )?ended|couldnt find|could not find|could not find/',
            $msg
        );
    }

    /**
     * The supplier answered, but had nothing for this product. One such answer
     * proves nothing; see hasRepeatedMissingAnswers().
     */
    public static function isMissingAnswer(?string $message): bool
    {
        return (bool) preg_match(
            '/no product details found|returned empty (product )?details|removed from shelves|results not found/i',
            (string) $message
        );
    }

    /**
     * True when the supplier kept answering "nothing here" for this product:
     * at least MISSING_ANSWERS_LIMIT times over MISSING_ANSWERS_HOURS since its
     * last good sync, while other products of the same supplier did sync in that
     * period (so the API and its credentials were working).
     */
    public function hasRepeatedMissingAnswers(Product $product, string $supplier): bool
    {
        $lastSuccess = InventorySyncLog::where('product_id', $product->id)
            ->where('supplier', $supplier)->where('status', 'success')->max('created_at');

        $dates = InventorySyncLog::where('product_id', $product->id)
            ->where('supplier', $supplier)->where('status', 'error')
            ->when($lastSuccess, fn ($q) => $q->where('created_at', '>', $lastSuccess))
            ->orderBy('created_at')->get(['error_message', 'created_at'])
            ->filter(fn ($log) => self::isMissingAnswer($log->error_message))
            ->pluck('created_at')->values();

        if ($dates->count() < self::MISSING_ANSWERS_LIMIT) {
            return false;
        }
        $first = \Carbon\Carbon::parse($dates->first());
        $last = \Carbon\Carbon::parse($dates->last());
        if ($first->diffInHours($last) < self::MISSING_ANSWERS_HOURS) {
            return false;
        }

        return InventorySyncLog::where('supplier', $supplier)->where('status', 'success')
            ->where('product_id', '!=', $product->id)
            ->whereBetween('created_at', [$first, $last])->exists();
    }

    /**
     * Auto-unpublish a supplier-removed product (draft + stamp, never
     * delete) and shape the sync result. Already-unavailable products
     * report unavailable without counting as a new transition.
     */
    public function handleSupplierRemoved(Product $product, string $supplier, string $supplierId, string $reason, array $config = []): array
    {
        $transitioned = $product->markSupplierUnavailable($supplier, $reason);
        $product->refresh();
        $unavailable = $product->isSupplierUnavailable();

        InventorySyncLog::create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'supplier' => $supplier,
            'supplier_id' => $supplierId,
            'status' => 'error',
            'changes_detected' => $transitioned,
            'old_stock' => null,
            'new_stock' => 0,
            'details' => [
                'trigger' => $config['_trigger'] ?? 'cron',
                'supplier_removed' => true,
                'auto_unpublished' => $transitioned,
            ],
            'error_message' => 'Supplier removed product; auto-unpublished: ' . $reason,
        ]);

        return [
            'status' => 'failed',
            'product_id' => $product->id,
            'name' => $product->name,
            'error' => $reason,
            'unavailable' => $unavailable,
            'supplier_removed' => true,
            'auto_unpublished' => $transitioned,
        ];
    }

    /**
     * Load inventory sync configuration from database or defaults.
     */
    public function getConfig(): array
    {
        $settings = SiteSetting::where('group', self::SETTINGS_GROUP)->pluck('value', 'key')->toArray();

        $getVal = function ($key, $default) use ($settings) {
            // Rows saved before the prefix existed are still read.
            $val = $settings[self::SETTINGS_KEY_PREFIX . $key] ?? $settings[$key] ?? $default;
            if (is_array($val)) return $val[0] ?? $default;
            return $val;
        };

        return [
            'auto_sync_enabled' => (string)$getVal('auto_sync_enabled', '1') === '1',
            'sync_frequency_hours' => (int)$getVal('sync_frequency_hours', 6),
            'sync_aliexpress' => (string)$getVal('sync_aliexpress', '1') === '1',
            'sync_cjdropshipping' => (string)$getVal('sync_cjdropshipping', '1') === '1',
            'sync_amazon' => (string)$getVal('sync_amazon', '1') === '1',
            'sync_walmart' => (string)$getVal('sync_walmart', '1') === '1',
            'sync_alibaba' => (string)$getVal('sync_alibaba', '1') === '1',
            'batch_limit' => (int)$getVal('batch_limit', 50),
            'request_timeout_seconds' => (int)$getVal('request_timeout_seconds', 20),
            'retry_attempts' => (int)$getVal('retry_attempts', 2),
            'rate_limit_delay_ms' => (int)$getVal('rate_limit_delay_ms', 1200),
            'stock_out_action' => (string)$getVal('stock_out_action', 'variant_zero_keep_visible'), // 'variant_zero_keep_visible' | 'unpublish_product'
            'auto_restock_enabled' => (string)$getVal('auto_restock_enabled', '1') === '1',
            'price_increase_action' => (string)$getVal('price_increase_action', 'auto_update_markup'), // 'auto_update_markup' | 'keep_current_price'
            'price_decrease_action' => (string)$getVal('price_decrease_action', 'keep_higher_margin'), // 'keep_higher_margin' | 'update_lower_price'
            'default_markup_percent' => (float)$getVal('default_markup_percent', 20.0),
            'last_sync_at' => (string)$getVal('last_sync_at', ''),
            'last_sync_summary' => $getVal('last_sync_summary', null),
        ];
    }

    /**
     * Save updated inventory sync configuration.
     */
    public function saveConfig(array $newSettings): array
    {
        foreach ($newSettings as $k => $v) {
            $this->saveSetting($k, $v);
        }
        return $this->getConfig();
    }

    protected function saveSetting(string $key, $value): void
    {
        SiteSetting::setValue(self::SETTINGS_KEY_PREFIX . $key, $value, self::SETTINGS_GROUP);
    }

    /**
     * Run full synchronization across selected or all channels.
     */
    public function syncAll(string $channel = 'all', ?int $limit = null, ?callable $onProgress = null): array
    {
        @set_time_limit(1800); // 30 min maximum execution for large batches
        $config = $this->getConfig();
        $batchLimit = $limit ?: $config['batch_limit'];

        $summary = [
            'total_checked' => 0,
            'successful' => 0,
            'failed' => 0,
            'stock_changes' => 0,
            'price_changes' => 0,
            'out_of_stock_detected' => 0,
            'restocked' => 0,
            'unavailable_detected' => 0,
            'channel' => $channel,
            'started_at' => now()->toDateTimeString(),
            'finished_at' => null,
            'logs' => [],
        ];

        // 1. AliExpress Products
        if (($channel === 'all' || $channel === 'aliexpress') && $config['sync_aliexpress']) {
            $aliProducts = Product::where('is_aliexpress_product', true)
                ->whereNotNull('aliexpress_product_id')
                ->with('variants')
                ->supplierSyncOrder('aliexpress_synced_at')
                ->take($batchLimit)
                ->get();

            foreach ($aliProducts as $idx => $prod) {
                if ($idx > 0 && $config['rate_limit_delay_ms'] > 0) {
                    usleep($config['rate_limit_delay_ms'] * 1000);
                }
                $prod->markSupplierSyncAttempt();
                $result = $this->syncSingleAliExpressProduct($prod, $config);
                $this->accumulateSummary($summary, $result);
                if (is_callable($onProgress)) {
                    $onProgress($summary);
                }
            }
        }

        // 2. CJ Dropshipping Products
        if (($channel === 'all' || $channel === 'cjdropshipping') && $config['sync_cjdropshipping']) {
            $cjProducts = Product::where('is_cj_product', true)
                ->whereNotNull('cj_product_id')
                ->with('variants')
                ->supplierSyncOrder('cj_synced_at')
                ->take($batchLimit)
                ->get();

            foreach ($cjProducts as $idx => $prod) {
                if ($idx > 0 && $config['rate_limit_delay_ms'] > 0) {
                    usleep($config['rate_limit_delay_ms'] * 1000);
                }
                $prod->markSupplierSyncAttempt();
                $result = $this->syncSingleCjProduct($prod, $config);
                $this->accumulateSummary($summary, $result);
                if (is_callable($onProgress)) {
                    $onProgress($summary);
                }
            }
        }

        // 3. Amazon Products
        if (($channel === 'all' || $channel === 'amazon') && $config['sync_amazon']) {
            $amzProducts = Product::where('is_amazon_product', true)
                ->whereNotNull('amazon_asin')
                ->with('variants')
                ->supplierSyncOrder('amazon_synced_at')
                ->take($batchLimit)
                ->get();

            foreach ($amzProducts as $idx => $prod) {
                if ($idx > 0 && $config['rate_limit_delay_ms'] > 0) {
                    usleep($config['rate_limit_delay_ms'] * 1000);
                }
                $prod->markSupplierSyncAttempt();
                $result = $this->syncSingleAmazonProduct($prod, $config);
                $this->accumulateSummary($summary, $result);
                if (is_callable($onProgress)) {
                    $onProgress($summary);
                }
            }
        }

        // 4. Walmart Products
        if (($channel === 'all' || $channel === 'walmart') && !empty($config['sync_walmart']) && app(\Walmart\Services\WalmartApiService::class)->isEnabled()) {
            $walmartProducts = Product::where('is_walmart_product', true)
                ->whereNotNull('walmart_item_id')
                ->with('variants')
                ->supplierSyncOrder('walmart_synced_at')
                ->take($batchLimit)
                ->get();

            foreach ($walmartProducts as $idx => $prod) {
                if ($idx > 0 && $config['rate_limit_delay_ms'] > 0) {
                    usleep($config['rate_limit_delay_ms'] * 1000);
                }
                $prod->markSupplierSyncAttempt();
                $result = $this->syncSingleWalmartProduct($prod, $config);
                $this->accumulateSummary($summary, $result);
                if (is_callable($onProgress)) {
                    $onProgress($summary);
                }
            }
        }

        // 5. Alibaba Products
        if (($channel === 'all' || $channel === 'alibaba') && !empty($config['sync_alibaba'])) {
            $alibabaProducts = Product::where('is_alibaba_product', true)
                ->whereNotNull('alibaba_product_id')
                ->with('variants')
                ->supplierSyncOrder('alibaba_synced_at')
                ->take($batchLimit)
                ->get();

            foreach ($alibabaProducts as $idx => $prod) {
                if ($idx > 0 && $config['rate_limit_delay_ms'] > 0) {
                    usleep($config['rate_limit_delay_ms'] * 1000);
                }
                $prod->markSupplierSyncAttempt();
                $result = $this->alibabaSync()->syncProduct($prod, (float) ($config['default_markup_percent'] ?? 20.0));
                $this->accumulateSummary($summary, $result);
                if (is_callable($onProgress)) {
                    $onProgress($summary);
                }
            }
        }

        $summary['finished_at'] = now()->toDateTimeString();

        // Update site settings with last sync status
        $this->saveSetting('last_sync_at', $summary['finished_at']);
        $this->saveSetting('last_sync_summary', $summary);

        return $summary;
    }

    /**
     * Synchronize a single AliExpress product stock and pricing.
     */
    public function syncSingleAliExpressProduct(Product $product, array $config): array
    {
        $supplierId = (string)$product->aliexpress_product_id;
        $maxRetries = max(1, $config['retry_attempts']);
        $rawDetail = null;
        $lastException = null;

        for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
            try {
                $rawDetail = $this->aliExpressService->getProductDetail($supplierId);
                if (!empty($rawDetail) && isset($rawDetail['productId'])) {
                    break;
                }
            } catch (Exception $e) {
                $lastException = $e;
                if (self::isMissingAnswer($e->getMessage())) {
                    break; // a clear answer: asking again does not change it
                }
                if ($attempt < $maxRetries) {
                    // AliExpress bans for 1 second when called too often.
                    usleep(stripos($e->getMessage(), 'frequency exceeds') !== false ? 1200000 : 500000);
                }
            }
        }

        if ($rawDetail && !empty($rawDetail['productId'])
            && (\App\Services\ProductDuplicateGuard::isPlaceholderName((string) ($rawDetail['title'] ?? ''))
                || str_contains((string) ($rawDetail['mainImage'] ?? ''), 'images.unsplash.com'))) {
            return $this->handleSupplierRemoved(
                $product,
                'aliexpress',
                $supplierId,
                'AliExpress returned placeholder data (product removed)',
                $config
            );
        }

        if (!$rawDetail || empty($rawDetail['productId'])) {
            $errMsg = $lastException ? $lastException->getMessage() : "Could not fetch details from AliExpress for Item ID {$supplierId}";
            if ($lastException && self::isDefinitiveSupplierRemoved($errMsg, (int) $lastException->getCode() ?: null)) {
                return $this->handleSupplierRemoved($product, 'aliexpress', $supplierId, $errMsg, $config);
            }
            InventorySyncLog::create([
                'product_id' => $product->id,
                'product_name' => $product->name,
                'supplier' => 'aliexpress',
                'supplier_id' => $supplierId,
                'status' => 'error',
                'changes_detected' => false,
                'details' => [
                    'trigger' => $config['_trigger'] ?? 'cron',
                    'repaired' => (bool) ($config['_repaired'] ?? false),
                ],
                'error_message' => "Timeout/Error (Preserved existing stock): " . $errMsg,
            ]);
            if (self::isMissingAnswer($errMsg) && $this->hasRepeatedMissingAnswers($product, 'aliexpress')) {
                return $this->handleSupplierRemoved($product, 'aliexpress', $supplierId, 'AliExpress repeatedly has no details for this product (removed or not sold to this country)', $config);
            }

            return [
                'status' => 'failed',
                'product_id' => $product->id,
                'name' => $product->name,
                'error' => $errMsg,
            ];
        }

        return $this->applyStockAndPriceChanges($product, $rawDetail, 'aliexpress', $supplierId, $config);
    }

    /**
     * Detect whether a dropship product is structurally broken (zero price, missing images,
     * multi-variant product missing variant_options, or variant missing combination_label).
     */
    public function isProductStructurallyBroken(Product $product): bool
    {
        $product->loadMissing(['variants', 'images']);

        if ((float) ($product->price ?? 0) <= 0 || (float) ($product->cost_per_item ?? 0) <= 0) {
            return true;
        }

        if (trim(strip_tags((string) ($product->description ?? ''))) === '') {
            return true;
        }

        if ($product->images->isEmpty()) {
            return true;
        }

        if ($product->variants->count() > 1 && empty($product->variant_options)) {
            return true;
        }

        if ($product->variants->contains(fn($v) => trim((string) $v->combination_label) === '')) {
            return true;
        }

        if ($product->is_aliexpress_product && $product->variants->count() > 1) {
            $uniqueLabels = $product->variants->pluck('combination_label')
                ->map(fn($l) => strtolower(trim((string) $l)))
                ->filter()
                ->unique()
                ->count();
            if ($uniqueLabels < $product->variants->count()) {
                return true;
            }
        }

        return false;
    }

    protected function tenantCachePrefix(): string
    {
        return (string) (config('database.connections.mysql.database') ?: 'default');
    }

    /**
     * Check whether a product's detail-view sync is still within the cooldown window.
     * Structurally broken products bypass the 6-hour cooldown (guarded by a 10-minute anti-spam lock).
     */
    protected function isDetailViewSyncFresh(?string $syncedAt, int $productId, bool $isBroken = false): bool
    {
        $tenant = $this->tenantCachePrefix();
        if ($isBroken) {
            return Cache::has("{$tenant}_detail_view_repair_cooldown_{$productId}");
        }
        if (Cache::has("{$tenant}_detail_view_sync_recent_{$productId}")) {
            return true;
        }
        if (SyncClock::isFresh($syncedAt, self::DETAIL_VIEW_COOLDOWN_HOURS)) {
            return true;
        }
        return false;
    }

    /**
     * Single-call sync triggered on storefront product detail page view,
     * gated by each supplier's own detail-view sync toggle in Admin Settings (at most once every 6 hours,
     * or every 10 minutes if the product is structurally broken).
     */
    public function syncProductOnDetailView(Product $product, string $stage = 'full', array $excludeAsins = [], ?int $variantId = null): array
    {
        if ($product->is_amazon_product && !empty($product->amazon_asin)) {
            $amazonRes = app(AmazonSmartSyncService::class)->syncSingleOnDetailView($product, $stage, $excludeAsins, $variantId);
            $product->refresh();
            if ($product->isSupplierUnavailable()) {
                $amazonRes['unavailable'] = true;
                $amazonRes['supplier_removed'] = true;
                $amazonRes['has_remaining'] = false;
            }
            return $amazonRes;
        }

        if (in_array($stage, ['remaining', 'variant', 'unavailable'], true)) {
            return [
                'synced' => false,
                'reason' => 'no_stage_needed',
                'stage' => $stage,
                'has_remaining' => false,
            ];
        }

        $tenant = $this->tenantCachePrefix();

        if ($product->is_cj_product && !empty($product->cj_product_id)) {
            $enabled = in_array((string) SiteSetting::getValue('cj_sync_on_product_view', '0'), ['1', 'true'], true);
            if (!$enabled) {
                return ['synced' => false, 'reason' => 'cj_view_sync_disabled'];
            }

            $isBroken = $this->isProductStructurallyBroken($product);
            if ($this->isDetailViewSyncFresh($product->cj_synced_at ? (string) $product->cj_synced_at : null, $product->id, $isBroken)) {
                return ['synced' => false, 'fresh' => true, 'reason' => 'recently_synced'];
            }

            $lock = Cache::lock("{$tenant}_cj_view_sync_product_{$product->id}", 30);
            if (!$lock->get()) {
                return ['synced' => false, 'reason' => 'sync_in_progress'];
            }

            try {
                $product->refresh();
                $isBroken = $this->isProductStructurallyBroken($product);
                if ($this->isDetailViewSyncFresh($product->cj_synced_at ? (string) $product->cj_synced_at : null, $product->id, $isBroken)) {
                    return ['synced' => false, 'fresh' => true, 'reason' => 'recently_synced'];
                }

                if ($isBroken) {
                    Cache::put("{$tenant}_detail_view_repair_cooldown_{$product->id}", true, now()->addMinutes(AmazonSmartSyncService::DETAIL_VIEW_RETRY_MINUTES));
                }

                $config = $this->getConfig();
                $viewConfig = array_merge($config, [
                    'retry_attempts' => 1,
                    'request_timeout_seconds' => min(12, max(5, (int) ($config['request_timeout_seconds'] ?? 12))),
                    '_trigger' => 'detail_view',
                    '_repaired' => $isBroken,
                ]);
                $product->loadMissing('variants');
                // Set before the call: a failed or broken-off check waits too, before a page view tries again.
                Cache::put("{$tenant}_detail_view_sync_recent_{$product->id}", true, now()->addMinutes(AmazonSmartSyncService::DETAIL_VIEW_RETRY_MINUTES));
                $res = $this->syncSingleCjProduct($product, $viewConfig);

                if (($res['status'] ?? '') === 'success') {
                    Cache::put("{$tenant}_detail_view_sync_recent_{$product->id}", true, now()->addHours(self::DETAIL_VIEW_COOLDOWN_HOURS));
                }

                $product->refresh();
                return [
                    'synced' => ($res['status'] ?? '') === 'success',
                    'unavailable' => $product->isSupplierUnavailable() || !empty($res['unavailable']),
                    'supplier_removed' => !empty($res['supplier_removed']),
                    'repaired' => $isBroken && (($res['status'] ?? '') === 'success'),
                    'supplier' => 'cjdropshipping',
                    'result' => $res,
                ];
            } finally {
                optional($lock)->release();
            }
        }

        if ($product->is_aliexpress_product && !empty($product->aliexpress_product_id)) {
            $enabled = in_array((string) SiteSetting::getValue('aliexpress_sync_on_product_view', '0'), ['1', 'true'], true);
            if (!$enabled) {
                return ['synced' => false, 'reason' => 'aliexpress_view_sync_disabled'];
            }

            $isBroken = $this->isProductStructurallyBroken($product);
            if ($this->isDetailViewSyncFresh($product->aliexpress_synced_at ? (string) $product->aliexpress_synced_at : null, $product->id, $isBroken)) {
                return ['synced' => false, 'fresh' => true, 'reason' => 'recently_synced'];
            }

            $lock = Cache::lock("{$tenant}_aliexpress_view_sync_product_{$product->id}", 30);
            if (!$lock->get()) {
                return ['synced' => false, 'reason' => 'sync_in_progress'];
            }

            try {
                $product->refresh();
                $isBroken = $this->isProductStructurallyBroken($product);
                if ($this->isDetailViewSyncFresh($product->aliexpress_synced_at ? (string) $product->aliexpress_synced_at : null, $product->id, $isBroken)) {
                    return ['synced' => false, 'fresh' => true, 'reason' => 'recently_synced'];
                }

                if ($isBroken) {
                    Cache::put("{$tenant}_detail_view_repair_cooldown_{$product->id}", true, now()->addMinutes(AmazonSmartSyncService::DETAIL_VIEW_RETRY_MINUTES));
                }

                $config = $this->getConfig();
                $viewConfig = array_merge($config, [
                    'retry_attempts' => 1,
                    '_trigger' => 'detail_view',
                    '_repaired' => $isBroken,
                ]);
                $product->loadMissing('variants');
                // Set before the call: a failed or broken-off check waits too, before a page view tries again.
                Cache::put("{$tenant}_detail_view_sync_recent_{$product->id}", true, now()->addMinutes(AmazonSmartSyncService::DETAIL_VIEW_RETRY_MINUTES));
                $res = $this->syncSingleAliExpressProduct($product, $viewConfig);

                if (($res['status'] ?? '') === 'success') {
                    Cache::put("{$tenant}_detail_view_sync_recent_{$product->id}", true, now()->addHours(self::DETAIL_VIEW_COOLDOWN_HOURS));
                }

                $product->refresh();
                return [
                    'synced' => ($res['status'] ?? '') === 'success',
                    'unavailable' => $product->isSupplierUnavailable() || !empty($res['unavailable']),
                    'supplier_removed' => !empty($res['supplier_removed']),
                    'repaired' => $isBroken && (($res['status'] ?? '') === 'success'),
                    'supplier' => 'aliexpress',
                    'result' => $res,
                ];
            } finally {
                optional($lock)->release();
            }
        }

        if ($product->is_walmart_product && !empty($product->walmart_item_id)) {
            $enabled = in_array((string) SiteSetting::getValue('walmart_sync_on_product_view', '0'), ['1', 'true'], true);
            if (!$enabled) {
                return ['synced' => false, 'reason' => 'walmart_view_sync_disabled'];
            }

            if (!app(\Walmart\Services\WalmartApiService::class)->isEnabled()) {
                return ['synced' => false, 'reason' => 'walmart_api_disabled'];
            }

            $isBroken = $this->isProductStructurallyBroken($product);
            if ($this->isDetailViewSyncFresh($product->walmart_synced_at ? (string) $product->walmart_synced_at : null, $product->id, $isBroken)) {
                return ['synced' => false, 'fresh' => true, 'reason' => 'recently_synced'];
            }

            $lock = Cache::lock("{$tenant}_walmart_view_sync_product_{$product->id}", 30);
            if (!$lock->get()) {
                return ['synced' => false, 'reason' => 'sync_in_progress'];
            }

            try {
                $product->refresh();
                $isBroken = $this->isProductStructurallyBroken($product);
                if ($this->isDetailViewSyncFresh($product->walmart_synced_at ? (string) $product->walmart_synced_at : null, $product->id, $isBroken)) {
                    return ['synced' => false, 'fresh' => true, 'reason' => 'recently_synced'];
                }

                if ($isBroken) {
                    Cache::put("{$tenant}_detail_view_repair_cooldown_{$product->id}", true, now()->addMinutes(AmazonSmartSyncService::DETAIL_VIEW_RETRY_MINUTES));
                }

                $config = $this->getConfig();
                $viewConfig = array_merge($config, [
                    'retry_attempts' => 1,
                    'request_timeout_seconds' => min(12, max(5, (int) ($config['request_timeout_seconds'] ?? 12))),
                    '_trigger' => 'detail_view',
                    '_repaired' => $isBroken,
                ]);
                $product->loadMissing('variants');
                // Set before the call: a failed or broken-off check waits too, before a page view tries again.
                Cache::put("{$tenant}_detail_view_sync_recent_{$product->id}", true, now()->addMinutes(AmazonSmartSyncService::DETAIL_VIEW_RETRY_MINUTES));
                $res = $this->syncSingleWalmartProduct($product, $viewConfig);

                if (($res['status'] ?? '') === 'success') {
                    Cache::put("{$tenant}_detail_view_sync_recent_{$product->id}", true, now()->addHours(self::DETAIL_VIEW_COOLDOWN_HOURS));
                }

                $product->refresh();
                return [
                    'synced' => ($res['status'] ?? '') === 'success',
                    'unavailable' => $product->isSupplierUnavailable() || !empty($res['unavailable']),
                    'supplier_removed' => !empty($res['supplier_removed']),
                    'repaired' => $isBroken && (($res['status'] ?? '') === 'success'),
                    'supplier' => 'walmart',
                    'result' => $res,
                ];
            } finally {
                optional($lock)->release();
            }
        }

        if ($product->is_alibaba_product && !empty($product->alibaba_product_id)) {
            $enabled = in_array((string) SiteSetting::getValue('alibaba_sync_on_product_view', '0'), ['1', 'true'], true);
            if (!$enabled) {
                return ['synced' => false, 'reason' => 'alibaba_view_sync_disabled'];
            }

            $isBroken = $this->isProductStructurallyBroken($product);
            if ($this->isDetailViewSyncFresh($product->alibaba_synced_at ? (string) $product->alibaba_synced_at : null, $product->id, $isBroken)) {
                return ['synced' => false, 'fresh' => true, 'reason' => 'recently_synced'];
            }

            $lock = Cache::lock("{$tenant}_alibaba_view_sync_product_{$product->id}", 30);
            if (!$lock->get()) {
                return ['synced' => false, 'reason' => 'sync_in_progress'];
            }

            try {
                $product->refresh();
                $isBroken = $this->isProductStructurallyBroken($product);
                if ($this->isDetailViewSyncFresh($product->alibaba_synced_at ? (string) $product->alibaba_synced_at : null, $product->id, $isBroken)) {
                    return ['synced' => false, 'fresh' => true, 'reason' => 'recently_synced'];
                }

                if ($isBroken) {
                    Cache::put("{$tenant}_detail_view_repair_cooldown_{$product->id}", true, now()->addMinutes(AmazonSmartSyncService::DETAIL_VIEW_RETRY_MINUTES));
                }

                $config = $this->getConfig();
                $product->loadMissing('variants');
                // Set before the call: a failed or broken-off check waits too, before a page view tries again.
                Cache::put("{$tenant}_detail_view_sync_recent_{$product->id}", true, now()->addMinutes(AmazonSmartSyncService::DETAIL_VIEW_RETRY_MINUTES));
                $res = $this->syncSingleAlibabaProduct($product, $config);

                if (($res['status'] ?? '') === 'success') {
                    Cache::put("{$tenant}_detail_view_sync_recent_{$product->id}", true, now()->addHours(self::DETAIL_VIEW_COOLDOWN_HOURS));
                }

                $product->refresh();
                return [
                    'synced' => ($res['status'] ?? '') === 'success',
                    'unavailable' => $product->isSupplierUnavailable() || !empty($res['unavailable']),
                    'supplier_removed' => !empty($res['supplier_removed']),
                    'repaired' => $isBroken && (($res['status'] ?? '') === 'success'),
                    'supplier' => 'alibaba',
                    'result' => $res,
                ];
            } finally {
                optional($lock)->release();
            }
        }

        return ['synced' => false, 'reason' => 'not_dropship_product'];
    }

    /**
     * Synchronize a single Alibaba product's live price and stock.
     */
    public function syncSingleAlibabaProduct(Product $product, array $config): array
    {
        return $this->alibabaSync()->syncProduct($product, (float) ($config['default_markup_percent'] ?? 20.0));
    }

    /**
     * Unified Just-in-Time (JIT) sync for Cart & Checkout across Amazon, CJ Dropshipping, and AliExpress.
     */
    public function jitSyncProduct(int $productId, string $trigger = 'checkout'): array
    {
        $product = Product::with('variants')->find($productId);
        if (!$product) {
            return ['synced' => false, 'reason' => 'product_not_found'];
        }

        // Shoppers trigger this sync: a product they cannot buy is never looked up or changed.
        if ($product->status !== 'published') {
            return ['synced' => false, 'reason' => 'not_published'];
        }

        if ($product->is_amazon_product && !empty($product->amazon_asin)) {
            $res = app(AmazonSmartSyncService::class)->jitSyncProduct($product->id, $trigger);
            $res['supplier'] = 'amazon';
            return $res;
        }

        $supplierSpec = null;
        if ($product->is_cj_product && !empty($product->cj_product_id)) {
            $supplierSpec = [
                'supplier' => 'cjdropshipping',
                'syncedCol' => 'cj_synced_at',
                'enabledKey' => 'sync_cjdropshipping',
                'cartKey' => 'cj_sync_on_add_to_cart',
                'checkoutKey' => 'cj_sync_on_checkout',
                'disabledReason' => 'cj_sync_disabled',
                'lockPrefix' => 'cj_jit_sync_product_',
                'method' => 'syncSingleCjProduct',
            ];
        } elseif ($product->is_aliexpress_product && !empty($product->aliexpress_product_id)) {
            $supplierSpec = [
                'supplier' => 'aliexpress',
                'syncedCol' => 'aliexpress_synced_at',
                'enabledKey' => 'sync_aliexpress',
                'cartKey' => 'aliexpress_sync_on_add_to_cart',
                'checkoutKey' => 'aliexpress_sync_on_checkout',
                'disabledReason' => 'aliexpress_sync_disabled',
                'lockPrefix' => 'aliexpress_jit_sync_product_',
                'method' => 'syncSingleAliExpressProduct',
            ];
        } elseif ($product->is_walmart_product && !empty($product->walmart_item_id)) {
            if (!app(\Walmart\Services\WalmartApiService::class)->isEnabled()) {
                return ['synced' => false, 'reason' => 'walmart_api_disabled', 'supplier' => 'walmart'];
            }
            $supplierSpec = [
                'supplier' => 'walmart',
                'syncedCol' => 'walmart_synced_at',
                'enabledKey' => 'sync_walmart',
                'cartKey' => 'walmart_sync_on_add_to_cart',
                'checkoutKey' => 'walmart_sync_on_checkout',
                'disabledReason' => 'walmart_sync_disabled',
                'lockPrefix' => 'walmart_jit_sync_product_',
                'method' => 'syncSingleWalmartProduct',
            ];
        } elseif ($product->is_alibaba_product && !empty($product->alibaba_product_id)) {
            $supplierSpec = [
                'supplier' => 'alibaba',
                'syncedCol' => 'alibaba_synced_at',
                'enabledKey' => 'sync_alibaba',
                'cartKey' => 'alibaba_sync_on_add_to_cart',
                'checkoutKey' => 'alibaba_sync_on_checkout',
                'disabledReason' => 'alibaba_sync_disabled',
                'lockPrefix' => 'alibaba_jit_sync_product_',
                'method' => 'syncSingleAlibabaProduct',
            ];
        }

        if ($supplierSpec === null) {
            return ['synced' => false, 'reason' => 'not_dropship_product'];
        }

        $triggerKey = $trigger === 'cart'
            ? $supplierSpec['cartKey']
            : ($trigger === 'checkout' ? $supplierSpec['checkoutKey'] : null);
        if ($triggerKey !== null) {
            $explicitSetting = SiteSetting::where('key', $triggerKey)->first();
            if ($explicitSetting !== null && !in_array((string) $explicitSetting->value, ['1', 'true'], true)) {
                return [
                    'synced' => false,
                    'reason' => "{$supplierSpec['supplier']}_{$trigger}_sync_disabled",
                    'supplier' => $supplierSpec['supplier'],
                ];
            }
        }

        $config = $this->getConfig();
        if (empty($config[$supplierSpec['enabledKey']])) {
            return ['synced' => false, 'reason' => $supplierSpec['disabledReason'], 'supplier' => $supplierSpec['supplier']];
        }

        $staleHours = max(1, min(self::DETAIL_VIEW_COOLDOWN_HOURS, (int) ($config['sync_frequency_hours'] ?: self::DETAIL_VIEW_COOLDOWN_HOURS)));
        $rawSyncedAt = $product->{$supplierSpec['syncedCol']};
        if (SyncClock::isFresh($rawSyncedAt, $staleHours)) {
            return [
                'synced' => false,
                'fresh' => true,
                'reason' => 'still_fresh',
                'supplier' => $supplierSpec['supplier'],
                'product_id' => $product->id,
                'price' => (float) $product->price,
                'stock_quantity' => (int) $product->stock_quantity,
            ];
        }

        $tenant = $this->tenantCachePrefix();
        $lock = Cache::lock("{$tenant}_{$supplierSpec['lockPrefix']}{$product->id}", 30);
        if (!$lock->get()) {
            return [
                'synced' => false,
                'reason' => 'sync_in_progress',
                'supplier' => $supplierSpec['supplier'],
                'product_id' => $product->id,
                'price' => (float) $product->price,
                'stock_quantity' => (int) $product->stock_quantity,
            ];
        }

        try {
            $jitConfig = array_merge($config, [
                'retry_attempts' => 1,
                'request_timeout_seconds' => min(10, max(5, (int) ($config['request_timeout_seconds'] ?? 10))),
                '_trigger' => "jit_{$trigger}",
                '_repaired' => false,
            ]);

            $method = $supplierSpec['method'];
            $result = $this->{$method}($product, $jitConfig);
            $product->refresh();

            $isSuccess = ($result['status'] ?? '') === 'success';
            if ($isSuccess) {
                Cache::put("{$tenant}_detail_view_sync_recent_{$product->id}", true, now()->addHours(self::DETAIL_VIEW_COOLDOWN_HOURS));
            }

            return [
                'synced' => $isSuccess,
                'unavailable' => $product->isSupplierUnavailable() || !empty($result['unavailable']),
                'supplier_removed' => !empty($result['supplier_removed']),
                'trigger' => $trigger,
                'supplier' => $supplierSpec['supplier'],
                'product_id' => $product->id,
                'price' => (float) $product->price,
                'stock_quantity' => (int) $product->stock_quantity,
                'status' => $product->status,
                'changes_detected' => $result['changes_detected'] ?? false,
                'error' => $result['error'] ?? null,
            ];
        } finally {
            optional($lock)->release();
        }
    }

    /**
     * Synchronize a single CJ Dropshipping product stock and pricing.
     */
    public function syncSingleCjProduct(Product $product, array $config): array
    {
        $supplierId = (string)$product->cj_product_id;
        $maxRetries = max(1, (int)($config['retry_attempts'] ?? 1));
        $timeout = max(5, min(30, (int)($config['request_timeout_seconds'] ?? 15)));
        $rawDetail = null;
        $lastException = null;

        for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
            try {
                $rawDetail = $this->cjService->getProductDetail($supplierId, 1, $timeout);
                if (!empty($rawDetail) || self::isDefinitiveSupplierRemoved($this->cjService->lastProductError)) {
                    break;
                }
            } catch (Exception $e) {
                $lastException = $e;
                if ($attempt < $maxRetries) {
                    usleep(600000);
                }
            }
        }

        if (!$rawDetail) {
            $errMsg = $this->cjService->lastProductError
                ?: ($lastException ? $lastException->getMessage() : "CJ Dropshipping API returned empty details for PID {$supplierId}");
            if (self::isDefinitiveSupplierRemoved($errMsg, $lastException ? ((int) $lastException->getCode() ?: null) : null)) {
                return $this->handleSupplierRemoved($product, 'cjdropshipping', $supplierId, $errMsg, $config);
            }
            InventorySyncLog::create([
                'product_id' => $product->id,
                'product_name' => $product->name,
                'supplier' => 'cjdropshipping',
                'supplier_id' => $supplierId,
                'status' => 'error',
                'changes_detected' => false,
                'details' => [
                    'trigger' => $config['_trigger'] ?? 'cron',
                    'repaired' => (bool) ($config['_repaired'] ?? false),
                ],
                'error_message' => "Timeout/Error: " . $errMsg,
            ]);
            if (self::isMissingAnswer($errMsg) && $this->hasRepeatedMissingAnswers($product, 'cjdropshipping')) {
                return $this->handleSupplierRemoved($product, 'cjdropshipping', $supplierId, 'CJ repeatedly has no details for this product (removed)', $config);
            }

            return [
                'status' => 'failed',
                'product_id' => $product->id,
                'name' => $product->name,
                'error' => $errMsg,
            ];
        }

        return $this->applyStockAndPriceChanges($product, $rawDetail, 'cjdropshipping', $supplierId, $config);
    }

    /**
     * Synchronize a single Amazon product stock and pricing.
     */
    public function syncSingleAmazonProduct(Product $product, array $config): array
    {
        $supplierId = (string)$product->amazon_asin;
        $maxRetries = max(1, $config['retry_attempts']);
        $rawDetail = null;
        $lastException = null;

        for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
            try {
                $rawDetail = $this->amazonService->getProductDetail($supplierId);
                if (!empty($rawDetail)) {
                    break;
                }
            } catch (Exception $e) {
                $lastException = $e;
                if ($attempt < $maxRetries) {
                    usleep(1000000);
                }
            }
        }

        if (!$rawDetail) {
            $errMsg = $lastException ? $lastException->getMessage() : "Amazon scraper could not retrieve data for ASIN {$supplierId}";
            if ($lastException && self::isDefinitiveSupplierRemoved($errMsg, (int) $lastException->getCode() ?: null)) {
                return $this->handleSupplierRemoved($product, 'amazon', $supplierId, $errMsg, $config);
            }
            InventorySyncLog::create([
                'product_id' => $product->id,
                'product_name' => $product->name,
                'supplier' => 'amazon',
                'supplier_id' => $supplierId,
                'status' => 'error',
                'changes_detected' => false,
                'error_message' => "Timeout/Scraper Error: " . $errMsg,
            ]);

            return [
                'status' => 'failed',
                'product_id' => $product->id,
                'name' => $product->name,
                'error' => $errMsg,
            ];
        }

        return $this->applyStockAndPriceChanges($product, $rawDetail, 'amazon', $supplierId, $config);
    }

    /**
     * Synchronize a single Walmart product availability and pricing via the independent Walmart module.
     */
    public function syncSingleWalmartProduct(Product $product, array $config): array
    {
        return $this->walmartSync()->syncSingleProduct($product, $config);
    }

    /**
     * Parse numeric supplier price or cost strings (e.g. "$12.50", "10.00-15.00").
     */
    protected function parseSupplierPrice($raw): float
    {
        if (is_numeric($raw)) {
            return max(0.0, (float) $raw);
        }
        $raw = is_string($raw) ? str_replace(',', '', $raw) : $raw;
        // A range such as "10.00-15.00" does not say which option costs what, so the higher end counts.
        if (is_string($raw) && preg_match('/\d+(?:\.\d+)?\s*[-–—~]+\D{0,5}(\d+(?:\.\d+)?)/u', $raw, $range)) {
            return (float) $range[1];
        }
        if (is_string($raw) && preg_match('/\d+(?:\.\d+)?/', $raw, $m)) {
            return max(0.0, (float) $m[0]);
        }
        return 0.0;
    }

    /**
     * Resolve target retail price respecting per-product markup or preserved import-time margin.
     */
    protected function resolveTargetRetailPrice(Product $product, float $suppCost, float $oldPrice, string $channel, array $config): float
    {
        if ($suppCost <= 0) {
            return $oldPrice;
        }

        if (!empty($product->sync_markup_type) && $product->sync_markup_value !== null) {
            $val = (float) $product->sync_markup_value;
            return max(0.01, $product->sync_markup_type === 'fixed'
                ? round($suppCost + $val, 2)
                : round($suppCost * (1 + ($val / 100)), 2));
        }

        $baseCost = (float) ($product->cost_per_item ?? 0);
        $basePrice = (float) ($product->price ?? 0);
        if ($baseCost > 0 && $basePrice > 0) {
            $diff = round($basePrice - $baseCost, 2);
            if (abs($diff) < 0.005) {
                return max(0.01, round($suppCost, 2));
            }

            $pct = round(($diff / $baseCost) * 100, 2);

            $isCleanFixed = abs($diff * 2 - round($diff * 2)) < 0.001; // e.g. $5.00, $10.00, $12.50
            $isCleanPct = abs($pct * 2 - round($pct * 2)) < 0.01;      // e.g. 15%, 20%, 25.5%

            if ($isCleanFixed && !$isCleanPct) {
                return max(0.01, round($suppCost + $diff, 2));
            }

            $marginRatio = ($basePrice - $baseCost) / $baseCost;
            return max(0.01, round($suppCost * (1 + $marginRatio), 2));
        }

        // Never inject a default 20% markup during sync when markup/cost metadata is missing.
        return max(0.01, round($suppCost, 2));
    }

    /** Find the supplier's option for ours: by id or SKU first, by label only as a fallback. */
    private function matchSupplierVariant(ProductVariant $lVar, array $supplierVariants): ?array
    {
        $matchedSuppVar = null;
        foreach ($supplierVariants as $sVar) {
            $sSkuId = (string)($sVar['sku_id'] ?? $sVar['vid'] ?? $sVar['asin'] ?? $sVar['id'] ?? '');
            $sVarSku = (string)($sVar['variantSku'] ?? $sVar['sku'] ?? '');
            if (
                ($lVar->aliexpress_sku_id && $sSkuId !== '' && $lVar->aliexpress_sku_id === $sSkuId) ||
                ($lVar->cj_vid && $sSkuId !== '' && $lVar->cj_vid === $sSkuId) ||
                ($lVar->cj_variant_sku && $sVarSku !== '' && $lVar->cj_variant_sku === $sVarSku) ||
                ($lVar->amazon_asin && $sSkuId !== '' && $lVar->amazon_asin === $sSkuId) ||
                ($lVar->sku && $sVarSku !== '' && $lVar->sku === $sVarSku) ||
                ($lVar->sku && $sSkuId !== '' && str_ends_with($lVar->sku, $sSkuId))
            ) {
                $matchedSuppVar = $sVar;
                break;
            }
        }

        if (!$matchedSuppVar && trim((string) $lVar->combination_label) !== '') {
            $localLabel = strtolower(trim((string) $lVar->combination_label));
            foreach ($supplierVariants as $sVar) {
                $sVarTitle = (string)($sVar['name'] ?? $sVar['title'] ?? $sVar['variantNameEn'] ?? $sVar['variantKeyEn'] ?? $sVar['variantKey'] ?? '');
                if ($sVarTitle !== '' && $localLabel === strtolower(trim($sVarTitle))) {
                    $matchedSuppVar = $sVar;
                    break;
                }
            }
        }

        return $matchedSuppVar;
    }

    private function supplierVariantCost(?array $supplierVariant, string $channel): float
    {
        return $this->parseSupplierPrice(
            $supplierVariant['cost_price']
            ?? $supplierVariant['costPrice']
            ?? $supplierVariant['variantSellPrice']
            ?? ($channel === 'amazon' ? ($supplierVariant['price'] ?? 0) : 0)
        );
    }

    /**
     * Apply variant-level and parent-level stock and price comparisons and updates.
     */
    protected function applyStockAndPriceChanges(Product $product, array $supplierData, string $channel, string $supplierId, array $config): array
    {
        return DB::transaction(function () use ($product, $supplierData, $channel, $supplierId, $config) {
            $oldProductStock = (int)($product->stock_quantity ?? $product->stock ?? 0);
            $oldProductPrice = (float)($product->price ?? 0);
            $oldProductStatus = (string)$product->status;
            $wasSupplierUnavailable = !empty($product->supplier_unavailable_at);

            $variantLogs = [];
            $stockChanged = false;
            $priceChanged = false;
            $totalNewStock = 0;
            $newProductPrice = $oldProductPrice;
            $minInStockVariantPrice = null;
            $minVariantPrice = null;
            $minVariantCost = 0.0;
            $minInStockVariantCost = 0.0;
            $suppCost = 0.0;

            $supplierVariants = $supplierData['variants'] ?? [];
            $localVariants = $product->variants()->get();
            $cjImporter = ($channel === 'cjdropshipping')
                ? app(\CjDropshipping\Services\CjImportService::class)
                : null;
            $cjKeyNames = [];
            if ($cjImporter) {
                $rawKeys = $supplierData['variantKeyEn'] ?? $supplierData['productKeyEn'] ?? $supplierData['variantKey'] ?? $supplierData['productKey'] ?? null;
                if ($rawKeys && is_string($rawKeys)) {
                    $cjKeyNames = array_values(array_filter(array_map('trim', preg_split('/[,;\/-]+/', $rawKeys))));
                }
            }

            $hasCollapsedAliVariants = $channel === 'aliexpress'
                && $localVariants->count() > 1
                && $localVariants->pluck('combination_label')
                    ->map(fn($l) => strtolower(trim((string) $l)))
                    ->filter()
                    ->unique()
                    ->count() < $localVariants->count();

            $priceRule = null;
            if ($localVariants->isNotEmpty() && !empty($supplierVariants)) {
                $matches = [];
                $optionPrices = [];
                foreach ($localVariants as $lVar) {
                    $matches[$lVar->id] = $this->matchSupplierVariant($lVar, $supplierVariants);
                    $optionPrices[] = [
                        'price' => (float) $lVar->price,
                        'effective' => (float) $lVar->discount_price > 0 ? (float) $lVar->discount_price : (float) $lVar->price,
                        'cost' => $this->supplierVariantCost($matches[$lVar->id], $channel),
                    ];
                }
                $priceRule = SyncPriceRule::start($product, $optionPrices);

                foreach ($localVariants as $lVar) {
                    $matchedSuppVar = $matches[$lVar->id];

                    $oldVarStock = (int)($lVar->stock ?? $lVar->available_quantity ?? 0);
                    $oldVarPrice = (float)($lVar->price ?? 0);

                    if ($matchedSuppVar) {
                        if (array_key_exists('stock', $matchedSuppVar) && is_numeric($matchedSuppVar['stock'])) {
                            $newVarStock = max(0, (int)$matchedSuppVar['stock']);
                        } elseif (array_key_exists('variantStandardQuantity', $matchedSuppVar) && is_numeric($matchedSuppVar['variantStandardQuantity'])) {
                            $newVarStock = max(0, (int)$matchedSuppVar['variantStandardQuantity']);
                        } elseif (array_key_exists('storageNum', $matchedSuppVar) && is_numeric($matchedSuppVar['storageNum'])) {
                            $newVarStock = max(0, (int)$matchedSuppVar['storageNum']);
                        } elseif (array_key_exists('inventoryNum', $matchedSuppVar) && is_numeric($matchedSuppVar['inventoryNum'])) {
                            $newVarStock = max(0, (int)$matchedSuppVar['inventoryNum']);
                        } elseif (array_key_exists('available', $matchedSuppVar)) {
                            $newVarStock = $matchedSuppVar['available'] ? 20 : 0;
                        } else {
                            $newVarStock = $oldVarStock;
                        }

                        $suppCostPrice = $this->supplierVariantCost($matchedSuppVar, $channel);
                    } else {
                        // Variant was removed by supplier -> 0 stock
                        $newVarStock = 0;
                        $suppCostPrice = 0.0;
                    }

                    $totalNewStock += $newVarStock;

                    // Calculate updated retail price if cost exists
                    $newVarPrice = $oldVarPrice;
                    if ($suppCostPrice > 0) {
                        $calcPrice = $this->resolveTargetRetailPrice($product, $suppCostPrice, $oldVarPrice, $channel, $config);
                        $calcPrice = $priceRule->check($oldVarPrice, $calcPrice, $suppCostPrice, (string) $lVar->combination_label);
                        if ($oldVarPrice <= 0) {
                            $newVarPrice = $calcPrice;
                            $priceChanged = true;
                        } elseif ($hasCollapsedAliVariants && $matchedSuppVar && abs($calcPrice - $oldVarPrice) > 0.001) {
                            $newVarPrice = $calcPrice;
                            $priceChanged = true;
                        } elseif ($calcPrice > $oldVarPrice && $config['price_increase_action'] === 'auto_update_markup') {
                            $newVarPrice = $calcPrice;
                            $priceChanged = true;
                        } elseif ($calcPrice < $oldVarPrice && $config['price_decrease_action'] === 'update_lower_price') {
                            $newVarPrice = $calcPrice;
                            $priceChanged = true;
                        }
                    }

                    $lVar->price = $newVarPrice;
                    $priceRule->dropSaleBelowCost($lVar, 'discount_price', $suppCostPrice, (string) $lVar->combination_label);
                    $effectiveVarPrice = (float) $lVar->discount_price > 0 ? (float) $lVar->discount_price : $newVarPrice;
                    if ($effectiveVarPrice > 0) {
                        // The product shows the price and the cost of the same option.
                        if ($minVariantPrice === null || $effectiveVarPrice < $minVariantPrice) {
                            $minVariantPrice = $effectiveVarPrice;
                            $minVariantCost = $suppCostPrice;
                        }
                        if ($newVarStock > 0 && ($minInStockVariantPrice === null || $effectiveVarPrice < $minInStockVariantPrice)) {
                            $minInStockVariantPrice = $effectiveVarPrice;
                            $minInStockVariantCost = $suppCostPrice;
                        }
                    }

                    if ($newVarStock !== $oldVarStock) {
                        $stockChanged = true;
                    }

                    // Auto-repair missing CJ / AliExpress variant label / color / size
                    if ($cjImporter && $matchedSuppVar && (trim((string) $lVar->combination_label) === '' || ($lVar->color === null && $lVar->size === null))) {
                        $resolvedLabel = $cjImporter->resolveVariantLabel($matchedSuppVar, (string) $product->name);
                        $parsedAttr = $cjImporter->parseVariantAttributes($resolvedLabel, $cjKeyNames);
                        if (trim((string) $lVar->combination_label) === '') {
                            $lVar->combination_label = $parsedAttr['combination_label'];
                        }
                        if ($lVar->color === null && $parsedAttr['color'] !== null) {
                            $lVar->color = $parsedAttr['color'];
                        }
                        if ($lVar->size === null && $parsedAttr['size'] !== null) {
                            $lVar->size = $parsedAttr['size'];
                        }
                    } elseif ($channel === 'aliexpress' && $matchedSuppVar && ($hasCollapsedAliVariants || trim((string) $lVar->combination_label) === '' || ($lVar->color === null && $lVar->size === null))) {
                        $suppLabel = trim((string) ($matchedSuppVar['name'] ?? ''));
                        if ($hasCollapsedAliVariants && $suppLabel !== '') {
                            $lVar->combination_label = $suppLabel;
                        } elseif (trim((string) $lVar->combination_label) === '') {
                            $lVar->combination_label = $suppLabel ?: ('Option ' . $lVar->id);
                        }
                        $attrs = is_array($matchedSuppVar['attributes'] ?? null) ? $matchedSuppVar['attributes'] : [];
                        if ($hasCollapsedAliVariants || $lVar->color === null) {
                            $lVar->color = $attrs['Color'] ?? $attrs['Colour'] ?? $lVar->color;
                        }
                        if ($hasCollapsedAliVariants || $lVar->size === null) {
                            $lVar->size = $attrs['Size'] ?? $lVar->size;
                        }
                    }

                    // Save updated variant record
                    $lVar->stock = $newVarStock;
                    $lVar->available_quantity = $newVarStock;
                    $suppVarImage = $matchedSuppVar['image'] ?? $matchedSuppVar['variantImage'] ?? null;
                    if (is_string($suppVarImage) && str_starts_with(trim($suppVarImage), 'http')) {
                        $lVar->image = trim($suppVarImage);
                    }
                    $lVar->save();

                    $variantLogs[] = [
                        'variant_id' => $lVar->id,
                        'label' => $lVar->combination_label,
                        'old_stock' => $oldVarStock,
                        'new_stock' => $newVarStock,
                        'old_price' => $oldVarPrice,
                        'new_price' => $newVarPrice,
                        'is_out_of_stock' => $newVarStock <= 0,
                    ];
                }

                $targetParentPrice = $minInStockVariantPrice ?? $minVariantPrice;
                if ($targetParentPrice !== null && ($priceChanged || $oldProductPrice <= 0 || abs($targetParentPrice - $oldProductPrice) > 0.001)) {
                    $newProductPrice = round($targetParentPrice, 2);
                    if (abs($newProductPrice - $oldProductPrice) > 0.001) {
                        $priceChanged = true;
                    }
                }
                $suppCost = $minInStockVariantPrice !== null ? $minInStockVariantCost : $minVariantCost;
            } else {
                // Single/Non-variant product
                if (array_key_exists('stock', $supplierData) && is_numeric($supplierData['stock'])) {
                    $suppStock = max(0, (int)$supplierData['stock']);
                } elseif (array_key_exists('productStock', $supplierData) && is_numeric($supplierData['productStock'])) {
                    $suppStock = max(0, (int)$supplierData['productStock']);
                } elseif (array_key_exists('storageNum', $supplierData) && is_numeric($supplierData['storageNum'])) {
                    $suppStock = max(0, (int)$supplierData['storageNum']);
                } elseif (array_key_exists('inventoryNum', $supplierData) && is_numeric($supplierData['inventoryNum'])) {
                    $suppStock = max(0, (int)$supplierData['inventoryNum']);
                } elseif (array_key_exists('available', $supplierData)) {
                    $suppStock = $supplierData['available'] ? 20 : 0;
                } else {
                    $suppStock = $oldProductStock;
                }

                $suppCost = $this->parseSupplierPrice(
                    $supplierData['costPrice']
                    ?? $supplierData['cost_price']
                    ?? $supplierData['sellPrice']
                    ?? ($channel === 'amazon' ? ($supplierData['price'] ?? 0) : 0)
                );

                $totalNewStock = $suppStock;
                if ($suppStock !== $oldProductStock) {
                    $stockChanged = true;
                }

                $priceRule = SyncPriceRule::start($product, [], $suppCost);
                $newProductPrice = $oldProductPrice;
                if ($suppCost > 0) {
                    $calcPrice = $this->resolveTargetRetailPrice($product, $suppCost, $oldProductPrice, $channel, $config);
                    $calcPrice = $priceRule->check($oldProductPrice, $calcPrice, $suppCost, 'product');
                    if ($oldProductPrice <= 0) {
                        $newProductPrice = $calcPrice;
                        $priceChanged = true;
                    } elseif ($calcPrice > $oldProductPrice && $config['price_increase_action'] === 'auto_update_markup') {
                        $newProductPrice = $calcPrice;
                        $priceChanged = true;
                    } elseif ($calcPrice < $oldProductPrice && $config['price_decrease_action'] === 'update_lower_price') {
                        $newProductPrice = $calcPrice;
                        $priceChanged = true;
                    }
                }

                // The supplier has no options: our single "Default" option is the product itself.
                $onlyVariant = $localVariants->count() === 1 ? $localVariants->first() : null;
                if ($onlyVariant && $onlyVariant->combination_label === 'Default') {
                    $onlyVariant->stock = $suppStock;
                    $onlyVariant->available_quantity = $suppStock;
                    if ($newProductPrice > 0) {
                        $onlyVariant->price = $newProductPrice;
                    }
                    $priceRule->dropSaleBelowCost($onlyVariant, 'discount_price', $suppCost, 'Default');
                    $onlyVariant->save();
                }
            }

            // Status decision (Out of Stock vs Published)
            $isOutOfStock = $totalNewStock <= 0;
            $isPlaceholder = \App\Services\ProductDuplicateGuard::isPlaceholderName((string) $product->name);
            $newProductStatus = $product->statusAfterSync(
                !$isOutOfStock,
                $config['stock_out_action'] === 'unpublish_product' || $isPlaceholder,
                (bool) $config['auto_restock_enabled'],
                !$isPlaceholder
            );
            if ($wasSupplierUnavailable && Product::hasSupplierUnavailableColumns()) {
                // Supplier has it again: the unavailable stamp is stale.
                $product->supplier_unavailable_at = null;
                $product->supplier_unavailable_supplier = null;
                $product->supplier_unavailable_reason = null;
            }

            // Update Parent Product
            $product->stock_quantity = $totalNewStock;
            $product->price = $newProductPrice;
            $priceRule->dropSaleBelowCost($product, 'sale_price', $suppCost, 'product');
            if ($product->sale_price === null && $product->original_price !== null && (float) $product->original_price < $newProductPrice) {
                $product->original_price = $newProductPrice;
            }
            if ($suppCost > 0) {
                $product->cost_per_item = $suppCost;
            }
            $priceNotes = $priceRule->finish();
            $product->status = $newProductStatus;

            if ($cjImporter) {
                if (empty($product->variant_options) && !empty($supplierVariants)) {
                    $product->variant_options = $cjImporter->buildVariantOptions($supplierData);
                }
                if (trim(strip_tags((string) $product->description)) === '' && !empty($supplierData['description'])) {
                    $product->description = HtmlSanitizer::clean((string) $supplierData['description'], (string) $product->name);
                }
                if (trim((string) $product->short_description) === '' && !empty($supplierData['description'])) {
                    $product->short_description = $cjImporter->extractCleanShortDescription($supplierData['description']);
                }
            } elseif ($channel === 'aliexpress') {
                if ((empty($product->variant_options) || $hasCollapsedAliVariants) && !empty($supplierVariants)) {
                    $optionsCollector = [];
                    foreach ($supplierVariants as $sv) {
                        if (empty($sv['attributes']) || !is_array($sv['attributes'])) {
                            continue;
                        }
                        foreach ($sv['attributes'] as $optName => $optVal) {
                            $cleanOpt = trim((string) $optName);
                            $cleanVal = trim((string) $optVal);
                            if ($cleanOpt !== '' && $cleanVal !== '') {
                                $optionsCollector[$cleanOpt][$cleanVal] = true;
                            }
                        }
                    }
                    if (!empty($optionsCollector)) {
                        $aliOpts = [];
                        foreach ($optionsCollector as $optName => $valsMap) {
                            $aliOpts[] = [
                                'name' => $optName,
                                'values' => array_values(array_keys($valsMap)),
                            ];
                        }
                        $product->variant_options = $aliOpts;
                    }
                }
                $aliRawDesc = (string) ($supplierData['detail'] ?? $supplierData['description'] ?? '');
                if (trim(strip_tags((string) $product->description)) === '' && trim(strip_tags($aliRawDesc)) !== '') {
                    $product->description = HtmlSanitizer::clean($aliRawDesc, (string) $product->name);
                }
                if (trim((string) $product->short_description) === '' && trim(strip_tags($aliRawDesc)) !== '') {
                    $product->short_description = \Illuminate\Support\Str::limit(trim(strip_tags($aliRawDesc)), 160);
                }
            }

            if ($channel === 'aliexpress') {
                $product->aliexpress_synced_at = SyncClock::nowForDb();
            } elseif ($channel === 'cjdropshipping') {
                $product->cj_synced_at = SyncClock::nowForDb();
            } elseif ($channel === 'amazon') {
                $product->amazon_synced_at = SyncClock::nowForDb();
            }

            $product->save();

            // Backfill missing product images for CJ / AliExpress broken products
            if ($product->images()->count() === 0) {
                if ($cjImporter) {
                    $rawMainImg = $supplierData['productImage'] ?? $supplierData['bigImage'] ?? null;
                    $rawGalleryImgs = $supplierData['productImageSet'] ?? [];
                    $parsedImages = array_values(array_unique(array_filter(array_merge(
                        $cjImporter->parseImageUrls($rawMainImg),
                        $cjImporter->parseImageUrls($rawGalleryImgs)
                    ))));
                    foreach ($parsedImages as $index => $imgUrl) {
                        ProductImage::create([
                            'product_id' => $product->id,
                            'image_path' => $imgUrl,
                            'is_primary' => $index === 0,
                            'sort_order' => $index,
                        ]);
                    }
                } elseif ($channel === 'aliexpress') {
                    $mainImage = $supplierData['mainImage'] ?? null;
                    $galleryImages = is_array($supplierData['images'] ?? null) ? $supplierData['images'] : [];
                    $allAliImgs = [];
                    if (is_string($mainImage) && trim($mainImage) !== '') {
                        $allAliImgs[] = trim($mainImage);
                    }
                    foreach ($galleryImages as $img) {
                        if (is_string($img) && trim($img) !== '' && !in_array(trim($img), $allAliImgs, true)) {
                            $allAliImgs[] = trim($img);
                        }
                    }
                    foreach ($allAliImgs as $index => $imgUrl) {
                        ProductImage::create([
                            'product_id' => $product->id,
                            'image_path' => $imgUrl,
                            'is_primary' => $index === 0,
                            'sort_order' => $index,
                        ]);
                    }
                }
            }

            $changesDetected = $stockChanged || $priceChanged || $priceNotes !== [] || ($oldProductStatus !== $newProductStatus);

            // Create Log entry
            InventorySyncLog::create([
                'product_id' => $product->id,
                'product_name' => $product->name,
                'supplier' => $channel,
                'supplier_id' => $supplierId,
                'status' => 'success',
                'changes_detected' => $changesDetected,
                'old_stock' => $oldProductStock,
                'new_stock' => $totalNewStock,
                'old_price' => $oldProductPrice,
                'new_price' => $product->price,
                'details' => [
                    'trigger' => $config['_trigger'] ?? 'cron',
                    'repaired' => (bool) ($config['_repaired'] ?? false),
                    'old_status' => $oldProductStatus,
                    'new_status' => $newProductStatus,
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
                'repaired' => (bool) ($config['_repaired'] ?? false),
                'is_out_of_stock' => $isOutOfStock,
                'restocked' => ($oldProductStatus === 'out_of_stock' && $newProductStatus === 'published'),
                'old_stock' => $oldProductStock,
                'new_stock' => $totalNewStock,
                'old_price' => $oldProductPrice,
                'new_price' => (float) $product->price,
            ];
        });
    }

    /**
     * Helper to accumulate results into global sync summary.
     */
    protected function accumulateSummary(array &$summary, array $itemResult): void
    {
        $summary['total_checked']++;
        if ($itemResult['status'] === 'success') {
            $summary['successful']++;
            if (!empty($itemResult['stock_changed'])) $summary['stock_changes']++;
            if (!empty($itemResult['price_changed'])) $summary['price_changes']++;
            if (!empty($itemResult['is_out_of_stock'])) $summary['out_of_stock_detected']++;
            if (!empty($itemResult['restocked'])) $summary['restocked']++;
        } else {
            $summary['failed']++;
            if (!empty($itemResult['supplier_removed'])) $summary['unavailable_detected'] = ($summary['unavailable_detected'] ?? 0) + 1;
        }
        $summary['logs'][] = $itemResult;
    }

    /**
     * Get real-time health and statistics of the inventory sync system.
     */
    public function getSystemStatus(): array
    {
        $config = $this->getConfig();

        $totalAli = Product::where('is_aliexpress_product', true)->count();
        $totalCj = Product::where('is_cj_product', true)->count();
        $totalAmazon = Product::where('is_amazon_product', true)->count();
        $totalWalmart = Product::where('is_walmart_product', true)->count();
        $totalAlibaba = Product::where('is_alibaba_product', true)->count();

        $outOfStockCount = Product::where(function ($q) {
            $q->where('is_aliexpress_product', true)
              ->orWhere('is_cj_product', true)
              ->orWhere('is_amazon_product', true)
              ->orWhere('is_walmart_product', true)
              ->orWhere('is_alibaba_product', true);
        })->where(function ($q) {
            $q->where('stock_quantity', '<=', 0)
              ->orWhere('status', 'out_of_stock');
        })->count();

        $recentLogs = InventorySyncLog::latest()->take(15)->get();

        return [
            'config' => $config,
            'statistics' => [
                'total_dropship_products' => $totalAli + $totalCj + $totalAmazon + $totalWalmart + $totalAlibaba,
                'aliexpress_products' => $totalAli,
                'cjdropshipping_products' => $totalCj,
                'amazon_products' => $totalAmazon,
                'walmart_products' => $totalWalmart,
                'alibaba_products' => $totalAlibaba,
                'out_of_stock_products' => $outOfStockCount,
            ],
            'recent_logs' => $recentLogs,
            'server_environment' => [
                'php_binary' => PHP_BINARY,
                'base_path' => base_path(),
                'cron_command' => "* * * * * cd " . base_path() . " && " . PHP_BINARY . " artisan schedule:run >> /dev/null 2>&1",
                'cpanel_cron_minute' => "*",
                'cpanel_cron_command' => PHP_BINARY . " " . base_path('artisan') . " schedule:run >> /dev/null 2>&1",
            ],
        ];
    }

    /**
     * Resynchronize a single product by its database ID.
     */
    public function syncProductById(int $productId): array
    {
        $product = Product::with('variants')->findOrFail($productId);
        $config = $this->getConfig();
        $isBroken = $this->isProductStructurallyBroken($product);
        $config['_trigger'] = 'manual';
        $config['_repaired'] = $isBroken;
        $tenant = $this->tenantCachePrefix();

        if ($product->is_aliexpress_product && $product->aliexpress_product_id) {
            $res = $this->syncSingleAliExpressProduct($product, $config);
            if (($res['status'] ?? '') === 'success') {
                Cache::put("{$tenant}_detail_view_sync_recent_{$product->id}", true, now()->addHours(self::DETAIL_VIEW_COOLDOWN_HOURS));
            }
            return $res;
        } elseif ($product->is_cj_product && $product->cj_product_id) {
            $res = $this->syncSingleCjProduct($product, $config);
            if (($res['status'] ?? '') === 'success') {
                Cache::put("{$tenant}_detail_view_sync_recent_{$product->id}", true, now()->addHours(self::DETAIL_VIEW_COOLDOWN_HOURS));
            }
            return $res;
        } elseif ($product->is_amazon_product && $product->amazon_asin) {
            return app(AmazonSmartSyncService::class)->syncSingleManualProduct($product);
        } elseif ($product->is_walmart_product && $product->walmart_item_id) {
            $res = $this->syncSingleWalmartProduct($product, $config);
            if (($res['status'] ?? '') === 'success') {
                Cache::put("{$tenant}_detail_view_sync_recent_{$product->id}", true, now()->addHours(self::DETAIL_VIEW_COOLDOWN_HOURS));
            }
            return $res;
        } elseif ($product->is_alibaba_product && $product->alibaba_product_id) {
            $res = $this->syncSingleAlibabaProduct($product, $config);
            if (($res['status'] ?? '') === 'success') {
                Cache::put("{$tenant}_detail_view_sync_recent_{$product->id}", true, now()->addHours(self::DETAIL_VIEW_COOLDOWN_HOURS));
            }
            return $res;
        }

        throw new Exception("Product #{$productId} is not associated with AliExpress, CJ Dropshipping, Amazon, Walmart, or Alibaba.");
    }

    /**
     * Retry syncing all products that recently encountered errors or timeouts.
     */
    public function retryFailedProducts(int $limit = 20): array
    {
        $failedProductIds = InventorySyncLog::where('status', 'error')
            ->whereNotNull('product_id')
            ->latest('id')
            ->take($limit * 3)
            ->pluck('product_id')
            ->unique()
            ->take($limit)
            ->toArray();

        $summary = [
            'retried_count' => count($failedProductIds),
            'successful' => 0,
            'failed' => 0,
            'results' => [],
        ];

        $config = $this->getConfig();
        foreach ($failedProductIds as $id) {
            try {
                $product = Product::with('variants')->find($id);
                if (!$product) continue;

                if ($product->is_aliexpress_product && $product->aliexpress_product_id) {
                    $res = $this->syncSingleAliExpressProduct($product, $config);
                } elseif ($product->is_cj_product && $product->cj_product_id) {
                    $res = $this->syncSingleCjProduct($product, $config);
                } elseif ($product->is_amazon_product && $product->amazon_asin) {
                    $res = $this->syncSingleAmazonProduct($product, $config);
                } elseif ($product->is_walmart_product && $product->walmart_item_id) {
                    $res = $this->syncSingleWalmartProduct($product, $config);
                } elseif ($product->is_alibaba_product && $product->alibaba_product_id) {
                    $res = $this->syncSingleAlibabaProduct($product, $config);
                } else {
                    continue;
                }

                if (($res['status'] ?? '') === 'failed') {
                    $summary['failed']++;
                } else {
                    $summary['successful']++;
                }
                $summary['results'][] = $res;
            } catch (Exception $e) {
                $summary['failed']++;
            }
        }

        return $summary;
    }
}
