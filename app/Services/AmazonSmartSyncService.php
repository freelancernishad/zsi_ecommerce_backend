<?php

namespace App\Services;

use Amazon\Services\AmazonMarketplace;
use App\Models\InventorySyncLog;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\SiteSetting;
use App\Models\UserActivity;
use App\Support\SyncClock;
use App\Support\SyncPriceRule;
use Carbon\Carbon;
use DOMDocument;
use DOMXPath;
use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Dedicated, cost-optimized Amazon Sync Engine.
 * Completely independent from legacy AmazonImportService / AmazonScraperService / InventorySyncService.
 */
class AmazonSmartSyncService
{
    public const SETTINGS_GROUP = 'amazon_sync';
    public const USAGE_GROUP = 'amazon_sync_usage';
    public const DETAIL_VIEW_COOLDOWN_HOURS = 6;
    public const DETAIL_VIEW_VARIANT_GROUP_SIZE = 10;
    /** After a page view asked the supplier about an option, no page view asks again for this long, whatever the answer was. */
    public const DETAIL_VIEW_RETRY_MINUTES = 15;
    /** Share of the daily request cap that only the stock check at checkout may use. */
    public const CHECKOUT_CAP_RESERVE = 0.2;

    /** True while a page view is being served: its supplier requests also count towards the page view cap. */
    private bool $servingDetailView = false;

    /** First per-ASIN error of the last custom scraper batch: the scraper answers 200 even when its proxy fails. */
    private ?string $lastScraperError = null;

    /** True for errors that hit every product alike: bad key, no permission, unpaid plan. */
    public static function isProviderAccountError(?string $message): bool
    {
        return (bool) preg_match('/(HTTP|response|status)[ :]+(401|402|403)\b/i', (string) $message);
    }

    /**
     * Load all switchable Amazon Smart Sync settings with sensible cost-saving defaults.
     */
    public function getConfig(): array
    {
        $settings = SiteSetting::where('group', self::SETTINGS_GROUP)->pluck('value', 'key')->toArray();

        $val = function (string $key, $default) use ($settings) {
            $v = $settings[$key] ?? $default;
            if (is_array($v)) {
                return $v[0] ?? $default;
            }
            return $v;
        };

        $bool = fn(string $key, bool $default) => in_array((string) $val($key, $default ? '1' : '0'), ['1', 'true'], true);

        return [
            // Master & Independent Schedule
            'enabled' => $bool('enabled', false),
            'sync_provider' => (string) $val('sync_provider', 'brightdata_lightweight'), // brightdata_lightweight | paapi | keepa | brightdata_dataset | direct_http
            'sync_frequency_hours' => max(1, (int) $val('sync_frequency_hours', 24)),
            'batch_limit' => max(1, (int) $val('batch_limit', 50)),
            'rate_limit_delay_ms' => max(0, (int) $val('rate_limit_delay_ms', 800)),

            // Phase 1: Code Optimization Switches
            'lightweight_mode' => $bool('lightweight_mode', true),
            'sync_variant_stock' => $bool('sync_variant_stock', true),
            'force_us_location' => $bool('force_us_location', true),
            'us_zip_code' => (string) $val('us_zip_code', '10001'),
            'published_only' => $bool('published_only', true),
            'smart_retry_enabled' => $bool('smart_retry_enabled', true),
            'max_consecutive_failures' => max(1, (int) $val('max_consecutive_failures', 3)),
            'direct_http_first' => $bool('direct_http_first', false),

            // Phase 2: Tiered & JIT (On-Demand) Sync Switches
            'tiered_sync_enabled' => $bool('tiered_sync_enabled', true),
            'hot_product_days' => max(1, (int) $val('hot_product_days', 7)),
            'hot_min_views' => max(1, (int) $val('hot_min_views', 5)),
            'hot_sync_hours' => max(1, (int) $val('hot_sync_hours', 24)),
            'active_sync_hours' => max(1, (int) $val('active_sync_hours', 72)),
            'skip_cold_products' => $bool('skip_cold_products', true),
            'cold_threshold_days' => max(1, (int) $val('cold_threshold_days', 30)),

            'jit_sync_enabled' => $bool('jit_sync_enabled', true),
            'jit_on_product_view' => $bool('jit_on_product_view', true),
            'jit_on_add_to_cart' => $bool('jit_on_add_to_cart', true),
            'jit_on_checkout' => $bool('jit_on_checkout', true),
            'jit_stale_hours' => max(1, (int) $val('jit_stale_hours', 12)),

            // Single Details Page Sync: Primary & Secondary (Fallback) Providers
            'detail_view_primary_provider' => (string) $val('detail_view_primary_provider', ''),
            'detail_view_secondary_provider' => (string) $val('detail_view_secondary_provider', ''),

            // Phase 3: Provider Credentials
            // If SiteSetting saved an empty string '', fall back to config/default URL (matches AmazonCustomScraperService::getBaseUrl())
            'custom_scraper_api_url' => trim((string) $val('custom_scraper_api_url', '')) !== ''
                ? trim((string) $val('custom_scraper_api_url', ''))
                : trim((string) config('amazon.custom_scraper_api_url', 'https://amazon-scraper-api.goldenmarkstore.com')),
            'paapi_access_key' => (string) $val('paapi_access_key', ''),
            'paapi_secret_key' => (string) $val('paapi_secret_key', ''),
            'paapi_partner_tag' => (string) $val('paapi_partner_tag', ''),
            'paapi_region' => (string) $val('paapi_region', 'us-east-1'),
            'paapi_host' => (string) $val('paapi_host', 'webservices.amazon.com'),

            'keepa_api_key' => (string) $val('keepa_api_key', ''),
            'keepa_domain' => (int) $val('keepa_domain', 1), // 1 = amazon.com

            'brightdata_dataset_id' => (string) $val('brightdata_dataset_id', 'gd_l7q7dkf244hwjntr0'),

            // Phase 4: Cost Guardrails & Pricing Rules
            'daily_request_cap_enabled' => $bool('daily_request_cap_enabled', false),
            'daily_request_cap' => max(0, (int) $val('daily_request_cap', 0)),
            // Always on, because visitors cause these requests; 0 = no limit
            'detail_view_daily_cap' => max(0, (int) $val('detail_view_daily_cap', 1000)),
            'monthly_budget_usd' => max(0.0, (float) $val('monthly_budget_usd', 15.0)),
            'estimated_cost_per_1k_requests' => max(0.0, (float) $val('estimated_cost_per_1k_requests', 1.50)),

            'default_markup_percent' => max(0.0, (float) $val('default_markup_percent', 20.0)),
            'markup_mode' => (string) $val('markup_mode', 'product_field_or_preserve'), // product_field_or_preserve | cost_only_keep_price | global_markup
            'default_stock' => max(1, (int) $val('default_stock', 20)),
            'stock_out_action' => (string) $val('stock_out_action', 'variant_zero_keep_visible'),
            'auto_restock_enabled' => $bool('auto_restock_enabled', true),
            'price_increase_action' => (string) $val('price_increase_action', 'auto_update_markup'),
            'price_decrease_action' => (string) $val('price_decrease_action', 'keep_higher_margin'),

            // Runtime Metadata
            'last_sync_at' => (string) $val('last_sync_at', ''),
            'last_sync_summary' => $settings['last_sync_summary'] ?? null,
        ];
    }

    /**
     * Save updated Amazon Smart Sync settings.
     */
    public function saveConfig(array $newSettings): array
    {
        foreach ($newSettings as $key => $value) {
            if ($value === null) {
                continue;
            }
            SiteSetting::setValue($key, $value, self::SETTINGS_GROUP);
        }

        return $this->getConfig();
    }

    /**
     * Get daily/monthly API usage stats and paused ASINs.
     */
    public function getUsageStats(?array $config = null): array
    {
        $config = $config ?? $this->getConfig();
        $today = now()->format('Y-m-d');
        $month = now()->format('Y-m');

        $usage = SiteSetting::where('group', self::USAGE_GROUP)->pluck('value', 'key')->toArray();

        $dailyDate = (string) ($usage['amazon_sync_daily_date'] ?? $today);
        $dailyCount = ($dailyDate === $today) ? (int) ($usage['amazon_sync_daily_count'] ?? 0) : 0;

        $monthlyKey = (string) ($usage['amazon_sync_monthly_key'] ?? $month);
        $monthlyCount = ($monthlyKey === $month) ? (int) ($usage['amazon_sync_monthly_count'] ?? 0) : 0;

        $pausedAsins = is_array($usage['amazon_sync_paused_asins'] ?? null)
            ? $usage['amazon_sync_paused_asins']
            : [];

        $costPer1k = $this->resolveEffectiveCostPer1k($config);
        $estDailyCost = round(($dailyCount / 1000) * $costPer1k, 4);
        $estMonthlyCost = round(($monthlyCount / 1000) * $costPer1k, 4);

        return [
            'today' => $today,
            'month' => $month,
            'daily_requests' => $dailyCount,
            'daily_cap' => $config['daily_request_cap'],
            'daily_cap_enabled' => $config['daily_request_cap_enabled'],
            'daily_remaining' => ($config['daily_request_cap_enabled'] && $config['daily_request_cap'] > 0)
                ? max(0, $config['daily_request_cap'] - $dailyCount)
                : null,
            'monthly_requests' => $monthlyCount,
            'estimated_daily_cost_usd' => $estDailyCost,
            'estimated_monthly_cost_usd' => $estMonthlyCost,
            'monthly_budget_usd' => $config['monthly_budget_usd'],
            'effective_cost_per_1k' => $costPer1k,
            'paused_asins' => $pausedAsins,
            'paused_count' => count($pausedAsins),
        ];
    }

    protected function resolveEffectiveCostPer1k(array $config): float
    {
        return match ($config['sync_provider']) {
            'paapi', 'direct_http' => 0.0,
            'keepa' => 0.05,
            default => (float) $config['estimated_cost_per_1k_requests'],
        };
    }

    /**
     * Increment daily and monthly API request counters.
     */
    protected function recordApiRequests(int $count = 1): void
    {
        if ($count <= 0) {
            return;
        }

        if ($this->servingDetailView) {
            Cache::add($this->detailViewUsageKey(), 0, now()->addDay());
            Cache::increment($this->detailViewUsageKey(), $count);
        }

        $today = now()->format('Y-m-d');
        $month = now()->format('Y-m');
        $usage = SiteSetting::where('group', self::USAGE_GROUP)->pluck('value', 'key')->toArray();

        $dailyDate = (string) ($usage['amazon_sync_daily_date'] ?? '');
        $dailyCount = ($dailyDate === $today) ? (int) ($usage['amazon_sync_daily_count'] ?? 0) : 0;

        $monthlyKey = (string) ($usage['amazon_sync_monthly_key'] ?? '');
        $monthlyCount = ($monthlyKey === $month) ? (int) ($usage['amazon_sync_monthly_count'] ?? 0) : 0;

        SiteSetting::setValue('amazon_sync_daily_date', $today, self::USAGE_GROUP);
        SiteSetting::setValue('amazon_sync_daily_count', $dailyCount + $count, self::USAGE_GROUP);
        SiteSetting::setValue('amazon_sync_monthly_key', $month, self::USAGE_GROUP);
        SiteSetting::setValue('amazon_sync_monthly_count', $monthlyCount + $count, self::USAGE_GROUP);
    }

    /**
     * Reset daily and/or monthly usage counters.
     */
    public function resetUsage(string $scope = 'daily'): array
    {
        $today = now()->format('Y-m-d');
        $month = now()->format('Y-m');

        if ($scope === 'daily' || $scope === 'all') {
            SiteSetting::setValue('amazon_sync_daily_date', $today, self::USAGE_GROUP);
            SiteSetting::setValue('amazon_sync_daily_count', 0, self::USAGE_GROUP);
            Cache::forget($this->detailViewUsageKey());
        }
        if ($scope === 'monthly' || $scope === 'all') {
            SiteSetting::setValue('amazon_sync_monthly_key', $month, self::USAGE_GROUP);
            SiteSetting::setValue('amazon_sync_monthly_count', 0, self::USAGE_GROUP);
        }

        return $this->getUsageStats();
    }

    /**
     * Check if daily request cap has been reached. Everything except the checkout
     * stops a little earlier, so visitors and scheduled syncs cannot use up the
     * requests that check the stock of a paying customer.
     */
    public function isDailyCapReached(?array $config = null, bool $forCheckout = false): bool
    {
        $config = $config ?? $this->getConfig();
        if (!$config['daily_request_cap_enabled'] || $config['daily_request_cap'] <= 0) {
            return false;
        }
        $usage = $this->getUsageStats($config);
        $reserve = $forCheckout ? 0 : (int) floor($config['daily_request_cap'] * self::CHECKOUT_CAP_RESERVE);

        return $usage['daily_requests'] >= $config['daily_request_cap'] - $reserve;
    }

    protected function detailViewUsageKey(): string
    {
        return $this->tenantCachePrefix() . '_detail_view_requests_' . now()->format('Y-m-d');
    }

    protected function isDetailViewCapReached(array $config): bool
    {
        $cap = (int) ($config['detail_view_daily_cap'] ?? 0);

        return $cap > 0 && (int) Cache::get($this->detailViewUsageKey(), 0) >= $cap;
    }

    protected function detailViewCheckedKey(int $productId, string $asin): string
    {
        return $this->tenantCachePrefix() . "_detail_view_checked_{$productId}_{$asin}";
    }

    /** Set before the supplier is asked, so a failed, empty or sold-out answer also waits. */
    protected function markDetailViewChecked(int $productId, array $asins): void
    {
        foreach ($asins as $asin) {
            Cache::put($this->detailViewCheckedKey($productId, $asin), true, now()->addMinutes(self::DETAIL_VIEW_RETRY_MINUTES));
        }
    }

    /**
     * Record consecutive failure for an ASIN and auto-pause if threshold reached.
     */
    protected function recordAsinFailure(string $asin, string $reason, array $config): void
    {
        if (!$config['smart_retry_enabled']) {
            return;
        }

        $failureMap = SiteSetting::getValue('amazon_sync_failure_counts', []);
        if (!is_array($failureMap)) {
            $failureMap = [];
        }

        $count = ((int) ($failureMap[$asin] ?? 0)) + 1;
        $failureMap[$asin] = $count;
        SiteSetting::setValue('amazon_sync_failure_counts', $failureMap, self::USAGE_GROUP);

        if ($count >= $config['max_consecutive_failures']) {
            $paused = SiteSetting::getValue('amazon_sync_paused_asins', []);
            if (!is_array($paused)) {
                $paused = [];
            }
            $paused[$asin] = [
                'asin' => $asin,
                'failures' => $count,
                'reason' => substr($reason, 0, 200),
                'paused_at' => now()->toDateTimeString(),
            ];
            SiteSetting::setValue('amazon_sync_paused_asins', $paused, self::USAGE_GROUP);
        }
    }

    /**
     * Clear consecutive failure count for an ASIN on success.
     */
    protected function clearAsinFailure(string $asin): void
    {
        $failureMap = SiteSetting::getValue('amazon_sync_failure_counts', []);
        if (is_array($failureMap) && isset($failureMap[$asin])) {
            unset($failureMap[$asin]);
            SiteSetting::setValue('amazon_sync_failure_counts', $failureMap, self::USAGE_GROUP);
        }
    }

    /**
     * Unpause one or all paused ASINs.
     */
    public function unpauseAsins(?string $asin = null): array
    {
        $paused = SiteSetting::getValue('amazon_sync_paused_asins', []);
        $failures = SiteSetting::getValue('amazon_sync_failure_counts', []);
        if (!is_array($paused)) {
            $paused = [];
        }
        if (!is_array($failures)) {
            $failures = [];
        }

        if ($asin) {
            unset($paused[$asin], $failures[$asin]);
        } else {
            $paused = [];
            $failures = [];
        }

        SiteSetting::setValue('amazon_sync_paused_asins', $paused, self::USAGE_GROUP);
        SiteSetting::setValue('amazon_sync_failure_counts', $failures, self::USAGE_GROUP);

        return $this->getUsageStats();
    }

    /**
     * Dashboard status payload for Admin UI.
     */
    public function getSystemStatus(): array
    {
        $config = $this->getConfig();
        $usage = $this->getUsageStats($config);
        $tiers = $this->getTierBreakdown($config);

        $brightDataSettings = SiteSetting::where('group', 'amazon')->pluck('value', 'key')->toArray();
        $hasBrightData = !empty($brightDataSettings['amazon_brightdata_api_key']) && !empty($brightDataSettings['amazon_brightdata_zone']);

        $recentLogs = InventorySyncLog::where('supplier', 'amazon')
            ->latest()
            ->take(20)
            ->get();

        return [
            'config' => $config,
            'usage' => $usage,
            'tiers' => $tiers,
            'provider_readiness' => [
                'custom_scraper_api' => !empty(trim((string) ($config['custom_scraper_api_url'] ?? config('amazon.custom_scraper_api_url', '')))),
                'brightdata_lightweight' => $hasBrightData,
                'brightdata_dataset' => !empty($brightDataSettings['amazon_brightdata_api_key']) && !empty($config['brightdata_dataset_id']),
                'paapi' => !empty($config['paapi_access_key']) && !empty($config['paapi_secret_key']) && !empty($config['paapi_partner_tag']),
                'keepa' => !empty($config['keepa_api_key']),
                'direct_http' => true,
            ],
            'recent_logs' => $recentLogs,
            'server_environment' => [
                'php_binary' => PHP_BINARY,
                'base_path' => base_path(),
                'cron_command' => '0 * * * * cd ' . base_path() . ' && ' . PHP_BINARY . ' artisan amazon:smart-sync >> /dev/null 2>&1',
                'cpanel_cron_command' => PHP_BINARY . ' ' . base_path('artisan') . ' amazon:smart-sync >> /dev/null 2>&1',
                'laravel_scheduler_command' => '* * * * * cd ' . base_path() . ' && ' . PHP_BINARY . ' artisan schedule:run >> /dev/null 2>&1',
                'artisan_command' => 'php artisan amazon:smart-sync',
            ],
        ];
    }

    /**
     * Calculate Hot / Active / Cold / Draft counts for Amazon products.
     */
    public function getTierBreakdown(array $config): array
    {
        $base = Product::where('is_amazon_product', true)->whereNotNull('amazon_asin');
        $total = (clone $base)->count();
        $published = (clone $base)->where('status', 'published')->count();
        $draft = max(0, $total - $published);

        $hotProductIds = $this->getHotAmazonProductIds($config['hot_product_days'], $config['hot_min_views']);
        $hotCount = count($hotProductIds);

        $coldCutoff = now()->subDays($config['cold_threshold_days']);
        $recentlyViewedIds = $this->getRecentlyViewedAmazonProductIds($config['cold_threshold_days']);
        $nonColdIds = array_values(array_unique(array_merge($hotProductIds, $recentlyViewedIds)));

        $coldCount = (clone $base)
            ->where('status', 'published')
            ->whereNotIn('id', $nonColdIds ?: [0])
            ->where('created_at', '<', $coldCutoff)
            ->whereDoesntHave('orderItems', function ($q) use ($coldCutoff) {
                $q->where('created_at', '>=', $coldCutoff);
            })
            ->count();

        $activeCount = max(0, $published - $hotCount - $coldCount);

        return [
            'total_amazon_products' => $total,
            'published' => $published,
            'draft_or_inactive' => $draft,
            'tier1_hot' => $hotCount,
            'tier2_active' => $activeCount,
            'tier3_cold' => $coldCount,
        ];
    }

    protected function getRecentlyViewedAmazonProductIds(int $days): array
    {
        $since = now()->subDays($days);

        return UserActivity::query()
            ->where('activity_type', 'view_product')
            ->whereIn('entity_type', ['Product', 'product', Product::class])
            ->where('created_at', '>=', $since)
            ->whereNotNull('entity_id')
            ->distinct()
            ->pluck('entity_id')
            ->map(fn($id) => (int) $id)
            ->toArray();
    }

    protected function getHotAmazonProductIds(int $days, int $minViews = 5): array
    {
        $since = now()->subDays($days);

        // 1. Amazon products ordered within last N days
        $orderedIds = OrderItem::query()
            ->where('created_at', '>=', $since)
            ->whereHas('product', function ($q) {
                $q->where('is_amazon_product', true)
                  ->whereNotNull('amazon_asin')
                  ->where('status', 'published');
            })
            ->distinct()
            ->pluck('product_id')
            ->map(fn($id) => (int) $id)
            ->toArray();

        // 2. Most visited Amazon products (>= $minViews views within last N days)
        $mostVisitedCandidateIds = UserActivity::query()
            ->select('entity_id')
            ->where('activity_type', 'view_product')
            ->whereIn('entity_type', ['Product', 'product', Product::class])
            ->where('created_at', '>=', $since)
            ->whereNotNull('entity_id')
            ->groupBy('entity_id')
            ->havingRaw('COUNT(*) >= ?', [max(1, $minViews)])
            ->pluck('entity_id')
            ->map(fn($id) => (int) $id)
            ->toArray();

        $mostVisitedAmazonIds = empty($mostVisitedCandidateIds)
            ? []
            : Product::whereIn('id', $mostVisitedCandidateIds)
                ->where('is_amazon_product', true)
                ->whereNotNull('amazon_asin')
                ->where('status', 'published')
                ->pluck('id')
                ->map(fn($id) => (int) $id)
                ->toArray();

        return array_values(array_unique(array_merge($orderedIds, $mostVisitedAmazonIds)));
    }

    /**
     * Select eligible Amazon products based on Phase 1 & Phase 2 switches.
     */
    protected function selectEligibleProducts(array $config, int $limit, string $tier = 'all', bool $ignoreStaleness = false)
    {
        $pausedAsins = array_keys(SiteSetting::getValue('amazon_sync_paused_asins', []) ?: []);

        $query = Product::where('is_amazon_product', true)
            ->whereNotNull('amazon_asin')
            ->with('variants');

        if ($config['published_only']) {
            $query->where('status', 'published');
        }

        if (!empty($pausedAsins) && $config['smart_retry_enabled']) {
            $query->whereNotIn('amazon_asin', $pausedAsins);
        }

        if (!$config['tiered_sync_enabled'] && $tier === 'all') {
            if (!$ignoreStaleness) {
                $cutoff = SyncClock::cutoffForDb($config['sync_frequency_hours']);
                $query->where(function ($q) use ($cutoff) {
                    $q->whereNull('amazon_synced_at')->orWhere('amazon_synced_at', '<=', $cutoff);
                });
            }

            return $query->orderBy('amazon_synced_at', 'asc')->take($limit)->get();
        }

        $hotIds = $this->getHotAmazonProductIds($config['hot_product_days'], $config['hot_min_views']);
        $hotCutoff = SyncClock::cutoffForDb($config['hot_sync_hours']);
        $activeCutoff = SyncClock::cutoffForDb($config['active_sync_hours']);
        $coldCutoff = now()->subDays($config['cold_threshold_days']);
        $recentlyViewedIds = $this->getRecentlyViewedAmazonProductIds($config['cold_threshold_days']);

        if ($tier === 'hot') {
            if (empty($hotIds)) {
                return collect();
            }
            $query->whereIn('id', $hotIds);
            if (!$ignoreStaleness) {
                $query->where(function ($q) use ($hotCutoff) {
                    $q->whereNull('amazon_synced_at')->orWhere('amazon_synced_at', '<=', $hotCutoff);
                });
            }
            return $query->orderBy('amazon_synced_at', 'asc')->take($limit)->get();
        }

        // Priority 1: Hot products due for sync
        $selected = collect();
        if (!empty($hotIds) && ($tier === 'all')) {
            $hotQuery = (clone $query)->whereIn('id', $hotIds);
            if (!$ignoreStaleness) {
                $hotQuery->where(function ($q) use ($hotCutoff) {
                    $q->whereNull('amazon_synced_at')->orWhere('amazon_synced_at', '<=', $hotCutoff);
                });
            }
            $selected = $hotQuery->orderBy('amazon_synced_at', 'asc')->take($limit)->get();
        }

        $remaining = $limit - $selected->count();
        if ($remaining <= 0) {
            return $selected;
        }

        // Priority 2: Active products due for sync (excluding cold if skip_cold_products is ON)
        $activeQuery = (clone $query);
        if (!empty($hotIds)) {
            $activeQuery->whereNotIn('id', $hotIds);
        }
        if ($config['skip_cold_products']) {
            $activeQuery->where(function ($q) use ($coldCutoff, $recentlyViewedIds) {
                $q->where('created_at', '>=', $coldCutoff)
                  ->orWhereHas('orderItems', function ($oq) use ($coldCutoff) {
                      $oq->where('created_at', '>=', $coldCutoff);
                  });
                if (!empty($recentlyViewedIds)) {
                    $q->orWhereIn('id', $recentlyViewedIds);
                }
            });
        }
        if (!$ignoreStaleness) {
            $activeQuery->where(function ($q) use ($activeCutoff) {
                $q->whereNull('amazon_synced_at')->orWhere('amazon_synced_at', '<=', $activeCutoff);
            });
        }

        $activeProducts = $activeQuery->orderBy('amazon_synced_at', 'asc')->take($remaining)->get();

        return $selected->concat($activeProducts);
    }

    /**
     * Run Smart Sync batch using configured provider and switches.
     */
    /**
     * Random 2–5 second anti-block delay between automated Amazon API calls.
     */
    protected function throttleAutoSyncGap(int $minSeconds = 8, int $maxSeconds = 12): void
    {
        if (app()->runningUnitTests()) {
            return;
        }
        $minUs = max(1, $minSeconds) * 1_000_000;
        $maxUs = max($minSeconds, $maxSeconds) * 1_000_000;
        usleep(random_int($minUs, $maxUs));
    }

    /**
     * Scheduled 2-tier Auto-Sync (per tenant DB):
     * - Phase 1 (every 12 hours): Fast Price & Stock sync using the tenant's
     *   "Single Product Details Page Sync — Primary & Secondary (Fallback)" chain,
     *   with a 2–5s random gap between API calls.
     * - Phase 2 (every 3 days / 72 hours): Full Product Resync (same flow as Products -> Sync Now)
     *   in small controlled batches (up to 10 products per hourly tick) with a 2–5s gap.
     *
     * Every checked product and every run summary is recorded in the active tenant DB
     * (`inventory_sync_logs` + `site_settings` group `amazon_sync`).
     */
    public function runScheduledAutoSync(?int $limit = null, string $tier = 'all', bool $force = false): array
    {
        @set_time_limit(900);
        $config = $this->getConfig();
        $providers = $this->resolveDetailViewProviders($config);
        $primaryProvider = $providers['primary'];
        $secondaryProvider = $providers['secondary'];
        $startedAt = now()->toIso8601String();

        $summary = [
            'provider' => $primaryProvider,
            'secondary_provider' => $secondaryProvider,
            'tier' => $tier,
            'total_checked' => 0,
            'successful' => 0,
            'failed' => 0,
            'skipped_cap' => 0,
            'api_requests_made' => 0,
            'stock_changes' => 0,
            'price_changes' => 0,
            'out_of_stock_detected' => 0,
            'unavailable_detected' => 0,
            'price_stock_12h' => ['checked' => 0, 'synced' => 0, 'failed' => 0, 'price_changes' => 0, 'stock_changes' => 0],
            'full_resync_3d' => ['checked' => 0, 'synced' => 0, 'failed' => 0, 'price_changes' => 0, 'stock_changes' => 0],
            'started_at' => $startedAt,
            'finished_at' => null,
            'message' => null,
        ];

        if ($this->isDailyCapReached($config)) {
            $summary['finished_at'] = now()->toIso8601String();
            $summary['message'] = "Daily request cap ({$config['daily_request_cap']}) reached. Auto-sync skipped.";
            return $summary;
        }

        $accountProblem = null;

        // =====================================================================
        // PHASE 1: Fast Price & Stock Sync (every 12 hours per product)
        // =====================================================================
        $priceStockLimit = $limit ? max(1, $limit) : max(30, (int) ($config['batch_limit'] ?? 30));
        $cutoff12h = now()->subHours(12);
        $dueForPriceStock = Product::with('variants')
            ->where('is_amazon_product', true)
            ->where('status', 'published')
            ->whereNotNull('amazon_asin')
            ->where('amazon_asin', '!=', '')
            ->when(!$force, function ($q) use ($cutoff12h) {
                $q->where(function ($sub) use ($cutoff12h) {
                    $sub->whereNull('amazon_synced_at')
                        ->orWhere('amazon_synced_at', '<=', $cutoff12h);
                });
            })
            ->orderByRaw('amazon_synced_at IS NULL DESC, amazon_synced_at ASC')
            ->limit($priceStockLimit)
            ->get();

        if ($dueForPriceStock->isNotEmpty()) {
            $batchIdx = 0;
            foreach ($dueForPriceStock->chunk(30) as $chunk) {
                if ($accountProblem) {
                    break;
                }
                if ($this->isDailyCapReached($config)) {
                    $summary['skipped_cap'] += $chunk->count();
                    break;
                }
                if ($batchIdx > 0) {
                    $this->throttleAutoSyncGap();
                }
                $batchIdx++;

                $asins = $chunk->pluck('amazon_asin')->filter()->map(fn($a) => strtoupper((string) $a))->unique()->values()->all();
                if ($config['sync_variant_stock']) {
                    $vAsins = $chunk->flatMap(fn($p) => $p->variants->pluck('amazon_asin'))
                        ->filter()
                        ->map(fn($a) => strtoupper((string) $a))
                        ->unique()
                        ->values()
                        ->all();
                    $asins = array_values(array_unique(array_merge($asins, $vAsins)));
                }

                $batchData = [];
                $this->lastScraperError = null;
                $usedProvider = $primaryProvider;
                $fallbackUsed = false;

                // Try Primary provider first (Custom Scraper API batch /products/price-stock)
                if ($primaryProvider === 'custom_scraper_api' && $this->hasCustomScraperApi($config)) {
                    try {
                        foreach (array_chunk($asins, 30) as $subIdx => $subAsins) {
                            if ($subIdx > 0) {
                                $this->throttleAutoSyncGap();
                            }
                            $subRes = $this->fetchBatchViaCustomScraperApi($subAsins, $config, true);
                            $batchData = array_merge($batchData, $subRes);
                            $this->recordApiRequests(1);
                            $summary['api_requests_made']++;
                        }
                    } catch (\Throwable $e) {
                        Log::warning("Auto-sync 12h primary ({$primaryProvider}) failed, trying fallback ({$secondaryProvider}): " . $e->getMessage());
                        $batchData = [];
                    }
                }

                // Apply results per product (or fall back to Secondary provider per product with 2–5s gap)
                foreach ($chunk as $pIdx => $product) {
                    $asin = strtoupper((string) $product->amazon_asin);
                    $itemData = $batchData[$asin] ?? null;

                    if ($itemData && $config['sync_variant_stock'] && $product->variants->isNotEmpty()) {
                        $variantMap = [];
                        foreach ($product->variants as $v) {
                            $vAsin = strtoupper((string) ($v->amazon_asin ?: $asin));
                            if (isset($batchData[$vAsin])) {
                                $variantMap[$vAsin] = $batchData[$vAsin];
                            }
                        }
                        $itemData['variants'] = $variantMap;
                    }

                    if ($itemData) {
                        $res = $this->applyProductUpdate($product, $itemData, $config, $usedProvider, [
                            'sync_mode' => 'auto_price_stock_12h',
                            'fallback_used' => $fallbackUsed,
                        ]);
                        $summary['total_checked']++;
                        $summary['price_stock_12h']['checked']++;
                        if (!empty($res['success']) || ($res['status'] ?? '') === 'success') {
                            $summary['successful']++;
                            $summary['price_stock_12h']['synced']++;
                            if (!empty($res['stock_changed'])) {
                                $summary['stock_changes']++;
                                $summary['price_stock_12h']['stock_changes']++;
                            }
                            if (!empty($res['price_changed'])) {
                                $summary['price_changes']++;
                                $summary['price_stock_12h']['price_changes']++;
                            }
                            if (!empty($res['went_oos']) || !empty($res['out_of_stock'])) {
                                $summary['out_of_stock_detected']++;
                            }
                        } else {
                            $summary['failed']++;
                            $summary['price_stock_12h']['failed']++;
                        }
                        continue;
                    }

                    // Secondary fallback (e.g. brightdata_lightweight) with 2–5s gap
                    if ($secondaryProvider && $secondaryProvider !== $primaryProvider) {
                        if ($pIdx > 0) {
                            $this->throttleAutoSyncGap();
                        }
                        $fallbackConfig = array_merge($config, ['sync_provider' => $secondaryProvider]);
                        $fbRes = $this->syncSingleProductWithProvider($product, $fallbackConfig, [
                            'sync_mode' => 'auto_price_stock_12h',
                            'fallback_used' => true,
                        ]);
                        $summary['api_requests_made'] += (int) ($fbRes['api_requests_made'] ?? 0);
                        $summary['total_checked']++;
                        $summary['price_stock_12h']['checked']++;
                        if (!empty($fbRes['success'])) {
                            $summary['successful']++;
                            $summary['price_stock_12h']['synced']++;
                            if (!empty($fbRes['stock_changed'])) {
                                $summary['stock_changes']++;
                                $summary['price_stock_12h']['stock_changes']++;
                            }
                            if (!empty($fbRes['price_changed'])) {
                                $summary['price_changes']++;
                                $summary['price_stock_12h']['price_changes']++;
                            }
                        } else {
                            $summary['failed']++;
                            $summary['price_stock_12h']['failed']++;
                            // Both providers refuse the account: the next products would fail the same way.
                            if (self::isProviderAccountError($fbRes['error'] ?? null)
                                && !$batchData && self::isProviderAccountError($this->lastScraperError)) {
                                $accountProblem = "{$primaryProvider}: {$this->lastScraperError}; {$secondaryProvider}: {$fbRes['error']}";
                                break;
                            }
                        }
                    } else {
                        $this->logSyncError($product, "No data returned by {$primaryProvider} for ASIN {$asin}", $primaryProvider, [
                            'sync_mode' => 'auto_price_stock_12h',
                        ]);
                        $summary['total_checked']++;
                        $summary['failed']++;
                        $summary['price_stock_12h']['checked']++;
                        $summary['price_stock_12h']['failed']++;
                    }
                }
            }
        }

        // =====================================================================
        // PHASE 2: Full Product Resync (every 3 days / 72 hours per product)
        // Small controlled batch (up to 10/hour) with 2–5s random gap
        // =====================================================================
        $fullResyncBatchLimit = $limit ? min(15, max(1, $limit)) : 10;
        $cutoff72h = now()->subHours(72);

        $recentlyFullSyncedIds = InventorySyncLog::where('supplier', 'amazon')
            ->where('status', 'success')
            ->where('created_at', '>=', $cutoff72h)
            ->where(function ($q) {
                $q->where('details->engine', 'amazon_direct_import_sync')
                  ->orWhere('details->sync_mode', 'auto_full_resync_3d');
            })
            ->distinct()
            ->pluck('product_id')
            ->filter()
            ->map(fn($id) => (int) $id)
            ->all();

        $dueForFullResync = Product::with('variants')
            ->where('is_amazon_product', true)
            ->where('status', 'published')
            ->whereNotNull('amazon_asin')
            ->where('amazon_asin', '!=', '')
            ->when(!$force && !empty($recentlyFullSyncedIds), fn($q) => $q->whereNotIn('id', $recentlyFullSyncedIds))
            ->orderByRaw('amazon_synced_at IS NULL DESC, amazon_synced_at ASC')
            ->limit($fullResyncBatchLimit)
            ->get();

        foreach ($accountProblem ? [] : $dueForFullResync as $fIdx => $product) {
            if ($this->isDailyCapReached($config)) {
                $summary['skipped_cap']++;
                break;
            }
            if ($fIdx > 0 || $summary['price_stock_12h']['checked'] > 0) {
                $this->throttleAutoSyncGap();
            }

            $oldPrice = (float) ($product->price ?? 0);
            $oldStock = (int) ($product->stock_quantity ?? 0);

            try {
                $res = $this->syncSingleManualProduct($product);
                $this->recordApiRequests(1);
                $summary['api_requests_made']++;
                $summary['total_checked']++;
                $summary['full_resync_3d']['checked']++;

                $isOk = (!empty($res['synced']) || in_array(($res['status'] ?? ''), ['success', 'partial'], true))
                    && empty($res['fallback_mode'])
                    && ($res['source'] ?? '') !== 'stored_snapshot';

                if ($isOk) {
                    $summary['successful']++;
                    $summary['full_resync_3d']['synced']++;
                    $product->refresh();
                    if (abs($oldPrice - (float) ($product->price ?? 0)) > 0.001) {
                        $summary['price_changes']++;
                        $summary['full_resync_3d']['price_changes']++;
                    }
                    if ($oldStock !== (int) ($product->stock_quantity ?? 0)) {
                        $summary['stock_changes']++;
                        $summary['full_resync_3d']['stock_changes']++;
                    }
                } else {
                    $summary['failed']++;
                    $summary['full_resync_3d']['failed']++;
                }
            } catch (\Throwable $e) {
                $summary['total_checked']++;
                $summary['failed']++;
                $summary['full_resync_3d']['checked']++;
                $summary['full_resync_3d']['failed']++;
                $this->logSyncError($product, $e->getMessage(), $primaryProvider, [
                    'sync_mode' => 'auto_full_resync_3d',
                ]);
            }
        }

        $summary['finished_at'] = now()->toIso8601String();
        $summary['message'] = sprintf(
            'Auto-Sync finished — 12h Price/Stock: %d/%d synced · 3d Full Resync: %d/%d synced.',
            $summary['price_stock_12h']['synced'],
            $summary['price_stock_12h']['checked'],
            $summary['full_resync_3d']['synced'],
            $summary['full_resync_3d']['checked']
        );

        if ($accountProblem) {
            $summary['message'] = 'Auto-Sync stopped: the Amazon data providers refuse the account (key or payment). ' . \Illuminate\Support\Str::limit($accountProblem, 400);
            Log::error($summary['message']);
        }

        // Persist per-tenant run history & timestamps in tenant DB `site_settings`
        if ($summary['total_checked'] > 0) {
            SiteSetting::setValue('last_sync_at', now()->toDateTimeString(), 'amazon_sync');
            if ($summary['price_stock_12h']['checked'] > 0) {
                SiteSetting::setValue('last_auto_price_stock_sync_at', now()->toDateTimeString(), 'amazon_sync');
            }
            if ($summary['full_resync_3d']['checked'] > 0) {
                SiteSetting::setValue('last_auto_full_resync_at', now()->toDateTimeString(), 'amazon_sync');
            }

            $existingHistory = json_decode((string) SiteSetting::getValue('auto_sync_run_history', '[]', 'amazon_sync'), true);
            if (!is_array($existingHistory)) {
                $existingHistory = [];
            }
            array_unshift($existingHistory, [
                'started_at' => $summary['started_at'],
                'finished_at' => $summary['finished_at'],
                'provider' => $summary['provider'],
                'secondary_provider' => $summary['secondary_provider'],
                'total_checked' => $summary['total_checked'],
                'successful' => $summary['successful'],
                'failed' => $summary['failed'],
                'api_requests_made' => $summary['api_requests_made'],
                'price_changes' => $summary['price_changes'],
                'stock_changes' => $summary['stock_changes'],
                'price_stock_12h' => $summary['price_stock_12h'],
                'full_resync_3d' => $summary['full_resync_3d'],
                'message' => $summary['message'],
            ]);
            SiteSetting::setValue(
                'auto_sync_run_history',
                json_encode(array_slice($existingHistory, 0, 30), JSON_UNESCAPED_SLASHES),
                'amazon_sync'
            );
        }

        return $summary;
    }

    /**
     * Background Full Product Resync batch — uses the EXACT same full resync flow
     * (`syncProductViaImportFlow`) as Products -> "Sync Now" (price, stock, variants,
     * per-variant descriptions, titles, galleries, ratings, weight/dimensions, $0 cleanup,
     * and orphan option pruning) on the active tenant database.
     */
    public function runBulkFullResync(
        ?int $limit = null,
        string $tier = 'all',
        bool $ignoreStaleness = false,
        ?callable $onProgress = null,
        ?callable $controlCheck = null,
        array $excludeProductIds = [],
        array $targetProductIds = []
    ): array {
        @set_time_limit(900);
        $config = $this->getConfig();
        $batchLimit = $limit ? max(1, $limit) : $config['batch_limit'];
        $preferredProvider = $this->hasCustomScraperApi($config)
            ? 'custom_scraper_api'
            : ($config['sync_provider'] ?? 'custom_scraper_api');

        $summary = [
            'provider' => $preferredProvider,
            'tier' => $tier,
            'total_target' => 0,
            'total_checked' => 0,
            'successful' => 0,
            'failed' => 0,
            'skipped_cap' => 0,
            'api_requests_made' => 0,
            'stock_changes' => 0,
            'price_changes' => 0,
            'out_of_stock_detected' => 0,
            'unavailable_detected' => 0,
            'processed_product_ids' => [],
            'stopped_reason' => null,
            'started_at' => now()->toDateTimeString(),
            'finished_at' => null,
            'message' => null,
            'items' => [],
        ];

        // Respect daily budget cap for scheduled/non-forced runs; explicit Admin "Force" runs bypass it
        if (!$ignoreStaleness && $this->isDailyCapReached($config)) {
            $summary['stopped_reason'] = 'daily_cap_reached';
            $summary['skipped_cap'] = $batchLimit;
            $summary['finished_at'] = now()->toDateTimeString();
            $summary['message'] = "Daily request cap ({$config['daily_request_cap']}) reached. Sync skipped to protect budget.";
            return $summary;
        }

        if (!empty($targetProductIds)) {
            $cleanTargetIds = array_values(array_unique(array_filter(array_map('intval', $targetProductIds))));
            if (!empty($excludeProductIds)) {
                $excludeSet = array_flip(array_map('intval', $excludeProductIds));
                $cleanTargetIds = array_values(array_filter($cleanTargetIds, fn($id) => !isset($excludeSet[$id])));
            }
            $products = Product::whereIn('id', $cleanTargetIds)
                ->where('is_amazon_product', true)
                ->whereNotNull('amazon_asin')
                ->where('amazon_asin', '!=', '')
                ->with('variants')
                ->get()
                ->sortBy(fn($p) => array_search((int) $p->id, $cleanTargetIds, true))
                ->values();
        } else {
            $fetchCount = $batchLimit + count($excludeProductIds);
            $products = $this->selectEligibleProducts($config, $fetchCount, $tier, $ignoreStaleness);
            if (!empty($excludeProductIds)) {
                $excludeSet = array_flip(array_map('intval', $excludeProductIds));
                $products = $products->reject(fn($p) => isset($excludeSet[(int) $p->id]))->take($batchLimit)->values();
            } else {
                $products = $products->take($batchLimit)->values();
            }
        }

        $summary['total_target'] = $products->count();
        if ($products->isEmpty()) {
            $summary['finished_at'] = now()->toDateTimeString();
            $summary['message'] = 'No eligible Amazon products need syncing right now.';
            return $summary;
        }

        if ($onProgress) {
            $onProgress($summary);
        }

        foreach ($products as $pIdx => $product) {
            if ($pIdx > 0) {
                $this->throttleAutoSyncGap();
            }
            if ($controlCheck) {
                $signal = $controlCheck();
                if ($signal === 'cancelled' || $signal === 'paused') {
                    $summary['stopped_reason'] = $signal;
                    $summary['finished_at'] = now()->toDateTimeString();
                    $summary['message'] = $signal === 'cancelled'
                        ? "Full Amazon Resync cancelled ({$summary['successful']}/{$summary['total_checked']} synced)."
                        : "Full Amazon Resync paused ({$summary['successful']}/{$summary['total_checked']} synced).";
                    return $summary;
                }
            }

            if (!$ignoreStaleness && $this->isDailyCapReached($config)) {
                $summary['skipped_cap']++;
                continue;
            }

            $oldPrice = (float) ($product->price ?? 0);
            $oldStock = (int) ($product->stock_quantity ?? 0);

            if ($onProgress) {
                $summary['current_product'] = (string) ($product->name ?: $product->amazon_asin ?: ('#' . $product->id));
                $onProgress($summary);
            }

            try {
                $res = $this->syncSingleManualProduct($product);
                $this->recordApiRequests(1);
                $summary['api_requests_made']++;
                $summary['total_checked']++;
                $summary['processed_product_ids'][] = (int) $product->id;

                $isOk = (!empty($res['synced']) || in_array(($res['status'] ?? ''), ['success', 'partial'], true))
                    && empty($res['fallback_mode'])
                    && ($res['source'] ?? '') !== 'stored_snapshot';
                if ($isOk) {
                    $summary['successful']++;
                    if (!empty($res['provider'])) {
                        $summary['provider'] = (string) $res['provider'];
                    }
                    $product->refresh();
                    $newPrice = (float) ($product->price ?? 0);
                    $newStock = (int) ($product->stock_quantity ?? 0);
                    if (abs($oldPrice - $newPrice) > 0.001) {
                        $summary['price_changes']++;
                    }
                    if ($oldStock !== $newStock) {
                        $summary['stock_changes']++;
                    }
                    if ($oldStock > 0 && $newStock <= 0) {
                        $summary['out_of_stock_detected']++;
                    }
                } else {
                    $summary['failed']++;
                }
            } catch (\Throwable $e) {
                $summary['total_checked']++;
                $summary['failed']++;
                $summary['processed_product_ids'][] = (int) $product->id;
                Log::warning("runBulkFullResync failed for product #{$product->id}: " . $e->getMessage());
            }

            if ($onProgress) {
                $onProgress($summary);
            }
        }

        $summary['finished_at'] = now()->toDateTimeString();
        $summary['message'] = "Full Amazon Resync completed ({$summary['successful']}/{$summary['total_checked']} synced).";

        return $summary;
    }

    public function runSmartSync(?int $limit = null, string $tier = 'all', bool $ignoreStaleness = false, ?callable $onProgress = null): array
    {
        @set_time_limit(900);
        $config = $this->getConfig();
        $batchLimit = $limit ? max(1, $limit) : $config['batch_limit'];

        $summary = [
            'provider' => $config['sync_provider'],
            'tier' => $tier,
            'total_target' => 0,
            'total_checked' => 0,
            'successful' => 0,
            'failed' => 0,
            'skipped_cap' => 0,
            'api_requests_made' => 0,
            'stock_changes' => 0,
            'price_changes' => 0,
            'out_of_stock_detected' => 0,
            'unavailable_detected' => 0,
            'started_at' => now()->toDateTimeString(),
            'finished_at' => null,
            'message' => null,
            'items' => [],
        ];

        // Respect daily budget cap for scheduled/non-forced runs; explicit Admin "Force" runs bypass it
        if (!$ignoreStaleness && $this->isDailyCapReached($config)) {
            $summary['stopped_reason'] = 'daily_cap_reached';
            $summary['skipped_cap'] = $batchLimit;
            $summary['finished_at'] = now()->toDateTimeString();
            $summary['message'] = "Daily request cap ({$config['daily_request_cap']}) reached. Sync skipped to protect budget.";
            return $summary;
        }

        $products = $this->selectEligibleProducts($config, $batchLimit, $tier, $ignoreStaleness);
        $summary['total_target'] = $products->count();
        if ($products->isEmpty()) {
            $summary['finished_at'] = now()->toDateTimeString();
            $summary['message'] = 'No eligible Amazon products need syncing right now.';
            return $summary;
        }

        if ($onProgress) {
            $onProgress($summary);
        }

        $provider = $config['sync_provider'];

        // Batch-capable providers (Custom Scraper API: 30/call, PA-API 5.0: 10/call, Keepa: 100/call, BrightData Dataset: 25/call)
        if (in_array($provider, ['custom_scraper_api', 'paapi', 'keepa', 'brightdata_dataset'], true)) {
            $chunkSize = match ($provider) {
                'custom_scraper_api' => 30,
                'paapi' => 10,
                'keepa' => 100,
                'brightdata_dataset' => 25,
                default => 10,
            };

            foreach ($products->chunk($chunkSize) as $chunk) {
                if ($this->isDailyCapReached($config)) {
                    $summary['skipped_cap'] += $chunk->count();
                    continue;
                }

                $asins = $chunk->pluck('amazon_asin')->filter()->map(fn($a) => strtoupper((string) $a))->unique()->values()->toArray();
                if ($config['sync_variant_stock']) {
                    $variantAsins = $chunk->flatMap(fn($p) => $p->variants->pluck('amazon_asin'))
                        ->filter()
                        ->map(fn($a) => strtoupper((string) $a))
                        ->unique()
                        ->values()
                        ->toArray();
                    $asins = array_values(array_unique(array_merge($asins, $variantAsins)));
                }
                if (empty($asins)) {
                    continue;
                }

                try {
                    $batchData = [];
                    foreach (array_chunk($asins, $chunkSize) as $subIdx => $asinSubChunk) {
                        if ($subIdx > 0) {
                            $this->throttleAutoSyncGap();
                        }
                        $subRes = match ($provider) {
                            'custom_scraper_api' => $this->fetchBatchViaCustomScraperApi($asinSubChunk, $config, true),
                            'paapi' => $this->fetchBatchViaPaApi($asinSubChunk, $config),
                            'keepa' => $this->fetchBatchViaKeepa($asinSubChunk, $config),
                            'brightdata_dataset' => $this->fetchBatchViaBrightDataDataset($asinSubChunk, $config),
                        };
                        $batchData = array_merge($batchData, $subRes);
                        $this->recordApiRequests(1);
                        $summary['api_requests_made'] += 1;
                    }

                    foreach ($chunk as $product) {
                        $asin = strtoupper((string) $product->amazon_asin);
                        $itemData = $batchData[$asin] ?? null;

                        if ($itemData && $config['sync_variant_stock'] && $product->variants->isNotEmpty()) {
                            $variantMap = [];
                            foreach ($product->variants as $v) {
                                $vAsin = strtoupper((string) ($v->amazon_asin ?: $asin));
                                if (isset($batchData[$vAsin])) {
                                    $variantMap[$vAsin] = $batchData[$vAsin];
                                }
                            }
                            $itemData['variants'] = $variantMap;
                        }

                        if (!$itemData) {
                            $err = "No data returned by {$provider} for ASIN {$asin}";
                            $this->logSyncError($product, $err, $provider);
                            $this->recordAsinFailure($asin, $err, $config);
                            $summary['total_checked']++;
                            $summary['failed']++;
                            $summary['items'][] = ['product_id' => $product->id, 'asin' => $asin, 'status' => 'failed', 'error' => $err];
                            continue;
                        }

                        $res = $this->applyProductUpdate($product, $itemData, $config, $provider);
                        $this->clearAsinFailure($asin);
                        $this->accumulate($summary, $res);
                    }
                    if ($onProgress) {
                        $onProgress($summary);
                    }
                } catch (Exception $e) {
                    $this->recordApiRequests(1);
                    $summary['api_requests_made'] += 1;
                    foreach ($chunk as $product) {
                        $this->logSyncError($product, $e->getMessage(), $provider);
                        $summary['total_checked']++;
                        $summary['failed']++;
                        $summary['items'][] = [
                            'product_id' => $product->id,
                            'asin' => $product->amazon_asin,
                            'status' => 'failed',
                            'error' => $e->getMessage(),
                        ];
                    }
                    if ($onProgress) {
                        $onProgress($summary);
                    }
                }

                if ($config['rate_limit_delay_ms'] > 0) {
                    usleep($config['rate_limit_delay_ms'] * 1000);
                }
            }
        } else {
            // Single-ASIN providers: brightdata_lightweight | direct_http
            foreach ($products as $idx => $product) {
                if ($this->isDailyCapReached($config)) {
                    $summary['skipped_cap']++;
                    continue;
                }

                if ($idx > 0 && $config['rate_limit_delay_ms'] > 0) {
                    usleep($config['rate_limit_delay_ms'] * 1000);
                }

                $res = $this->syncSingleProductWithProvider($product, $config);
                $summary['api_requests_made'] += (int) ($res['api_requests_made'] ?? 0);
                $this->accumulate($summary, $res);
                if ($onProgress) {
                    $onProgress($summary);
                }
            }
        }

        $summary['finished_at'] = now()->toDateTimeString();
        SiteSetting::setValue('last_sync_at', $summary['finished_at'], self::SETTINGS_GROUP);
        SiteSetting::setValue('last_sync_summary', [
            'provider' => $summary['provider'],
            'total_checked' => $summary['total_checked'],
            'successful' => $summary['successful'],
            'failed' => $summary['failed'],
            'api_requests_made' => $summary['api_requests_made'],
            'stock_changes' => $summary['stock_changes'],
            'price_changes' => $summary['price_changes'],
            'finished_at' => $summary['finished_at'],
        ], self::SETTINGS_GROUP);

        return $summary;
    }

    /**
     * Phase 2: Just-in-Time (On-Demand) Sync for Product View / Add to Cart / Checkout.
     */
    public function jitSyncProduct(int $productId, string $trigger = 'checkout'): array
    {
        $config = $this->getConfig();

        $explicitKey = match ($trigger) {
            'view' => 'amazon_sync_on_product_view',
            'cart' => 'amazon_sync_on_add_to_cart',
            'checkout' => 'amazon_sync_on_checkout',
            default => null,
        };
        $explicitSetting = $explicitKey ? SiteSetting::where('key', $explicitKey)->first() : null;

        if ($explicitSetting !== null) {
            if (!in_array((string) $explicitSetting->value, ['1', 'true'], true)) {
                return ['synced' => false, 'reason' => "amazon_{$trigger}_sync_disabled"];
            }
        } else {
            if (!$config['jit_sync_enabled']) {
                return ['synced' => false, 'reason' => 'jit_disabled'];
            }

            $triggerAllowed = match ($trigger) {
                'view' => $config['jit_on_product_view'],
                'cart' => $config['jit_on_add_to_cart'],
                'checkout' => $config['jit_on_checkout'],
                default => false,
            };

            if (!$triggerAllowed) {
                return ['synced' => false, 'reason' => "jit_trigger_{$trigger}_disabled"];
            }
        }

        $product = Product::with('variants')->find($productId);
        if (!$product || !$product->is_amazon_product || empty($product->amazon_asin)) {
            return ['synced' => false, 'reason' => 'not_amazon_product'];
        }

        // Shoppers trigger this sync: a product they cannot buy is never looked up or changed.
        if ($product->status !== 'published') {
            return ['synced' => false, 'reason' => 'not_published'];
        }

        // Only call API if last sync is older than jit_stale_hours
        if (SyncClock::isFresh($product->amazon_synced_at, (int) $config['jit_stale_hours'])) {
            return [
                'synced' => false,
                'fresh' => true,
                'reason' => 'still_fresh',
                'product_id' => $product->id,
                'price' => (float) $product->price,
                'stock_quantity' => (int) $product->stock_quantity,
                'amazon_synced_at' => SyncClock::toIsoUtc($product->amazon_synced_at),
            ];
        }

        if ($this->isDailyCapReached($config, $trigger === 'checkout')) {
            return ['synced' => false, 'reason' => 'daily_cap_reached'];
        }

        $tenant = $this->tenantCachePrefix();

        // A failed check leaves the product stale: without a pause every add to cart would ask again. Checkout always asks.
        $failedKey = "{$tenant}_jit_failed_recent_{$product->id}";
        if ($trigger !== 'checkout' && Cache::has($failedKey)) {
            return ['synced' => false, 'reason' => 'recently_failed', 'product_id' => $product->id];
        }

        // Prevent duplicate simultaneous API calls if multiple customers open the same stale product at once
        $lock = Cache::lock("{$tenant}_amazon_jit_sync_product_{$product->id}", 30);
        if (!$lock->get()) {
            return [
                'synced' => false,
                'reason' => 'sync_in_progress',
                'product_id' => $product->id,
                'price' => (float) $product->price,
                'stock_quantity' => (int) $product->stock_quantity,
            ];
        }

        try {
            $result = $this->syncSingleProductWithProvider($product, $config, [
                'trigger' => $trigger === 'view' ? 'detail_view' : "jit_{$trigger}",
            ]);
            $product->refresh();
            if (($result['status'] ?? '') !== 'success') {
                Cache::put($failedKey, true, now()->addMinutes(self::DETAIL_VIEW_RETRY_MINUTES));
            }

            return [
                'synced' => ($result['status'] ?? '') === 'success',
                'trigger' => $trigger,
                'product_id' => $product->id,
                'price' => (float) $product->price,
                'stock_quantity' => (int) $product->stock_quantity,
                'status' => $product->status,
                'unavailable' => $product->isSupplierUnavailable() || !empty($result['unavailable']),
                'supplier_removed' => !empty($result['supplier_removed']),
                'changes_detected' => $result['changes_detected'] ?? false,
                'error' => $result['error'] ?? null,
            ];
        } finally {
            optional($lock)->release();
        }
    }

    protected function tenantCachePrefix(): string
    {
        return (string) (config('database.connections.mysql.database') ?: 'default');
    }

    /**
     * Single-call or 2-stage sync on storefront product detail view controlled by the Amazon settings toggle.
     */
    public function syncSingleOnDetailView(Product $product, string $stage = 'full', array $excludeAsins = [], ?int $variantId = null): array
    {
        $this->servingDetailView = true;
        try {
            return $this->runDetailViewSync($product, $stage, $excludeAsins, $variantId);
        } finally {
            $this->servingDetailView = false;
        }
    }

    protected function runDetailViewSync(Product $product, string $stage, array $excludeAsins, ?int $variantId): array
    {
        $config = $this->getConfig();
        $setting = SiteSetting::where('key', 'amazon_sync_on_product_view')->first();
        $enabled = $setting !== null
            ? in_array((string) $setting->value, ['1', 'true'], true)
            : ($config['jit_sync_enabled'] && $config['jit_on_product_view']);

        if (!$enabled) {
            return ['synced' => false, 'reason' => 'amazon_view_sync_disabled', 'stage' => $stage, 'has_remaining' => false];
        }

        if (!$product->is_amazon_product || empty($product->amazon_asin)) {
            return ['synced' => false, 'reason' => 'not_amazon_product', 'stage' => $stage, 'has_remaining' => false];
        }

        if ($this->isDailyCapReached($config) || $this->isDetailViewCapReached($config)) {
            return ['synced' => false, 'reason' => 'daily_cap_reached', 'stage' => $stage, 'has_remaining' => false];
        }

        if ($stage === 'unavailable') {
            return $this->syncUnavailableVariantsOnDetailView($product, $config, $excludeAsins);
        }

        if ($stage === 'remaining') {
            return $this->syncRemainingVariantsOnDetailView($product, $config, $excludeAsins);
        }

        if (($stage === 'variant' || $stage === 'primary') && $variantId !== null) {
            $syncHelper = app(InventorySyncService::class);
            if (!$syncHelper->isProductStructurallyBroken($product)) {
                return $this->syncSingleVariantOnDetailView($product, $config, $variantId);
            }
        }

        $tenant = $this->tenantCachePrefix();
        $cooldownHours = $this->resolveDetailViewCooldownHours($config);

        $isRecentlySynced = function (Product $prod, bool $broken = false) use ($tenant, $cooldownHours): bool {
            if ($broken) {
                return Cache::has("{$tenant}_detail_view_repair_cooldown_{$prod->id}");
            }
            if (Cache::has("{$tenant}_detail_view_sync_recent_{$prod->id}")) {
                return true;
            }
            if (SyncClock::isFresh($prod->amazon_synced_at, $cooldownHours)) {
                return true;
            }
            return false;
        };

        $syncHelper = app(InventorySyncService::class);
        $isBroken = $syncHelper->isProductStructurallyBroken($product);

        if ($isRecentlySynced($product, $isBroken)) {
            return ['synced' => false, 'fresh' => true, 'reason' => 'recently_synced', 'stage' => $stage, 'has_remaining' => false];
        }

        if ($stage === 'primary' && !$isBroken && Cache::has("{$tenant}_detail_view_primary_recent_{$product->id}")) {
            return ['synced' => false, 'fresh' => true, 'reason' => 'primary_recently_synced', 'stage' => 'primary', 'has_remaining' => false];
        }

        $lock = Cache::lock("{$tenant}_amazon_jit_sync_product_{$product->id}", 30);
        if (!$lock->get()) {
            return [
                'synced' => false,
                'reason' => 'sync_in_progress',
                'stage' => $stage,
                'has_remaining' => false,
                'product_id' => $product->id,
            ];
        }

        try {
            $product->refresh();
            $isBroken = $syncHelper->isProductStructurallyBroken($product);
            if ($isRecentlySynced($product, $isBroken)) {
                return ['synced' => false, 'fresh' => true, 'reason' => 'recently_synced', 'stage' => $stage, 'has_remaining' => false];
            }

            if ($stage === 'primary' && !$isBroken && Cache::has("{$tenant}_detail_view_primary_recent_{$product->id}")) {
                return ['synced' => false, 'fresh' => true, 'reason' => 'primary_recently_synced', 'stage' => 'primary', 'has_remaining' => false];
            }

            if ($isBroken || $stage === 'full') {
                if ($isBroken) {
                    Cache::put("{$tenant}_detail_view_repair_cooldown_{$product->id}", true, now()->addMinutes(self::DETAIL_VIEW_RETRY_MINUTES));
                }

                $syncRes = $this->syncViaDirectImport($product, $config, $isBroken, 'detail_view');
                $syncRes['stage'] = 'full';
                $syncRes['has_remaining'] = false;

                if ($syncRes['synced']) {
                    Cache::put("{$tenant}_detail_view_sync_recent_{$product->id}", true, now()->addHours(self::DETAIL_VIEW_COOLDOWN_HOURS));
                } elseif (!$isBroken) {
                    Cache::put("{$tenant}_detail_view_sync_recent_{$product->id}", true, now()->addMinutes(self::DETAIL_VIEW_RETRY_MINUTES));
                }

                return $syncRes;
            }

            $syncRes = $this->syncPrimaryVariantOnDetailView($product, $config);
            // On-demand lazy variant sync: primary stage syncs ONLY the initial variant;
            // other variants sync individually only when a shopper selects them (with per-variant cooldown).
            $syncRes['has_remaining'] = false;
            if (!empty($syncRes['synced'])) {
                Cache::put("{$tenant}_detail_view_primary_recent_{$product->id}", true, now()->addHours($cooldownHours));
                foreach (($syncRes['synced_asins'] ?? []) as $sAsin) {
                    Cache::put("{$tenant}_detail_view_asin_recent_{$product->id}_{$sAsin}", true, now()->addHours($cooldownHours));
                }
            } else {
                Cache::put("{$tenant}_detail_view_primary_recent_{$product->id}", true, now()->addMinutes(self::DETAIL_VIEW_RETRY_MINUTES));
            }

            return $syncRes;
        } finally {
            optional($lock)->release();
        }
    }

    protected function resolveDetailViewCooldownHours(array $config): int
    {
        $raw = (int) ($config['detail_view_cooldown_hours'] ?? self::DETAIL_VIEW_COOLDOWN_HOURS);
        return max(1, min(48, $raw > 0 ? $raw : self::DETAIL_VIEW_COOLDOWN_HOURS));
    }

    /**
     * Pick the lowest-priced in-stock variant (matching frontend's default selected variant).
     */
    protected function resolvePrimaryVariant(Product $product)
    {
        $product->loadMissing('variants');
        $variants = $product->variants;
        if ($variants->isEmpty()) {
            return null;
        }

        $inStock = $variants->filter(function ($v) {
            $avail = (int) ($v->available_quantity ?? 0);
            $stock = (int) ($v->stock ?? 0);
            return ($avail > 0 ? $avail : $stock) > 0;
        });

        $candidates = ($inStock->isNotEmpty() ? $inStock : $variants)->values();
        $normalizePrice = function ($v): float {
            $discount = (float) ($v->discount_price ?? 0);
            if ($discount > 0) {
                return $discount;
            }
            $price = (float) ($v->price ?? 0);
            return $price > 0 ? $price : INF;
        };

        $best = $candidates[0];
        $bestPrice = $normalizePrice($best);
        for ($i = 1; $i < $candidates->count(); $i++) {
            $candidate = $candidates[$i];
            $candidatePrice = $normalizePrice($candidate);
            if ($candidatePrice < $bestPrice) {
                $best = $candidate;
                $bestPrice = $candidatePrice;
            }
        }

        return $best;
    }

    /**
     * Resolve Primary and Secondary (Fallback) providers for single product detail-view sync.
     */
    protected function resolveDetailViewProviders(array $config): array
    {
        $valid = ['custom_scraper_api', 'brightdata_lightweight', 'brightdata_dataset', 'paapi', 'keepa', 'direct_http'];
        $globalProvider = (string) ($config['sync_provider'] ?? 'brightdata_lightweight');
        $primary = trim((string) ($config['detail_view_primary_provider'] ?? ''));
        $secondary = trim((string) ($config['detail_view_secondary_provider'] ?? ''));

        if ($primary === '' || !in_array($primary, $valid, true)) {
            $primary = in_array($globalProvider, $valid, true) ? $globalProvider : 'brightdata_lightweight';
        }
        if ($secondary === '' || !in_array($secondary, $valid, true) || $secondary === $primary) {
            $secondary = null;
        }

        return [
            'primary' => $primary,
            'secondary' => $secondary,
        ];
    }

    /**
     * Fetch live price & stock for a single ASIN on detail-view using Primary provider
     * with automatic fallback to Secondary provider when Primary fails or returns empty.
     */
    protected function fetchSingleAsinPriceStockWithFallback(string $asin, ?string $existingUrl, array $config): array
    {
        $providers = $this->resolveDetailViewProviders($config);
        $primary = $providers['primary'];
        $secondary = $providers['secondary'];

        $totalApiCalls = 0;
        $primaryError = null;

        try {
            $primaryRes = $this->fetchSingleAsinPriceStock($asin, $existingUrl, array_merge($config, [
                'sync_provider' => $primary,
            ]));
            $totalApiCalls += (int) ($primaryRes['api_calls'] ?? 0);
            if (!empty($primaryRes['data'])) {
                return [
                    'data' => $primaryRes['data'],
                    'api_calls' => $totalApiCalls,
                    'provider' => $primary,
                    'fallback_used' => false,
                    'primary_provider' => $primary,
                ];
            }
            $primaryError = "Primary provider '{$primary}' returned no data for ASIN {$asin}.";
        } catch (Exception $e) {
            $primaryError = $e->getMessage();
            $totalApiCalls += $primary === 'direct_http' ? 0 : 1; // a failed request is paid for too
        }

        if ($secondary !== null) {
            Log::warning("Amazon detail-view sync primary provider ({$primary}) failed for {$asin}: {$primaryError}. Falling back to secondary ({$secondary}).");
            try {
                $secondaryRes = $this->fetchSingleAsinPriceStock($asin, $existingUrl, array_merge($config, [
                    'sync_provider' => $secondary,
                ]));
                $totalApiCalls += (int) ($secondaryRes['api_calls'] ?? 0);
                if (!empty($secondaryRes['data'])) {
                    return [
                        'data' => $secondaryRes['data'],
                        'api_calls' => $totalApiCalls,
                        'provider' => $secondary,
                        'fallback_used' => true,
                        'primary_provider' => $primary,
                        'primary_error' => $primaryError,
                    ];
                }
            } catch (Exception $e2) {
                $totalApiCalls += $secondary === 'direct_http' ? 0 : 1;
                Log::warning("Amazon detail-view sync secondary provider ({$secondary}) also failed for {$asin}: " . $e2->getMessage());
                if (InventorySyncService::isDefinitiveSupplierRemoved($primaryError)
                    && InventorySyncService::isDefinitiveSupplierRemoved($e2->getMessage(), (int) $e2->getCode() ?: null)) {
                    return [
                        'data' => ['price' => 0.0, 'available' => false, 'stock' => 0, 'supplier_removed' => true, 'explicitly_out_of_stock' => true],
                        'api_calls' => $totalApiCalls,
                        'provider' => $secondary,
                        'fallback_used' => true,
                        'primary_provider' => $primary,
                        'primary_error' => $primaryError,
                    ];
                }
                $this->recordApiRequests($totalApiCalls);
                throw new Exception("Primary ({$primary}) failed: {$primaryError}; Secondary ({$secondary}) failed: " . $e2->getMessage());
            }
        }

        if (InventorySyncService::isDefinitiveSupplierRemoved($primaryError)) {
            return [
                'data' => ['price' => 0.0, 'available' => false, 'stock' => 0, 'supplier_removed' => true, 'explicitly_out_of_stock' => true],
                'api_calls' => $totalApiCalls,
                'provider' => $primary,
                'fallback_used' => false,
                'primary_provider' => $primary,
            ];
        }

        throw new Exception($primaryError ?: "Unable to fetch price/stock for ASIN {$asin} via {$primary}.");
    }

    /**
     * Fetch batch of ASINs via Self-Hosted Amazon Scraper API (GET /products/price-stock)
     * in parallel 10-ASIN chunks over a persistent Keep-Alive HTTP client.
     * Omits `fresh=true` on normal detail-view syncs so cached hits return in ~0.3s;
     * passes `fresh=true` only for scheduled jobs or explicit manual refreshes.
     */
    protected function fetchBatchViaCustomScraperApi(array $asins, array $config, bool $fresh = false): array
    {
        $customScraper = app(\Amazon\Services\AmazonCustomScraperService::class);
        $postalCode = trim((string) ($config['us_zip_code'] ?? '11372')) ?: '11372';
        $defaultStock = max(1, (int) ($config['default_stock'] ?? 20));

        $options = [
            'postal_code' => $postalCode,
        ];
        if ($fresh) {
            $options['fresh'] = true;
        }

        $bulk = $customScraper->fetchPriceStock($asins, 'US', $options);

        $map = [];
        foreach (($bulk['results'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            if (!empty($raw['error'])) {
                $errText = is_array($raw['error'])
                    ? (string) ($raw['error']['message'] ?? json_encode($raw['error']))
                    : (string) $raw['error'];
                $this->lastScraperError ??= Str::limit($errText, 200);
                $errAsin = strtoupper(trim((string) ($raw['asin'] ?? '')));
                if ($errAsin !== '' && InventorySyncService::isDefinitiveSupplierRemoved($errText)) {
                    $map[$errAsin] = ['asin' => $errAsin, 'price' => 0.0, 'available' => false, 'stock' => 0, 'supplier_removed' => true, 'explicitly_out_of_stock' => true, 'provider' => 'custom_scraper_api'];
                }
                continue;
            }
            $asin = strtoupper(trim((string) ($raw['asin'] ?? '')));
            if ($asin === '') {
                continue;
            }

            $price = $customScraper->extractCurrentPrice($raw) ?? 0.0;
            $availText = trim((string) (
                $raw['availability']['text']
                ?? $raw['stock_summary']['status_text']
                ?? $raw['stock_status']
                ?? ''
            ));
            $rawInStock = array_key_exists('is_in_stock', $raw) ? $raw['is_in_stock'] : null;
            $rawHasBuybox = array_key_exists('has_buybox', $raw) ? $raw['has_buybox'] : null;

            // Guard against silent/soft-blocked empty payloads (e.g. price=null, is_in_stock=null,
            // has_buybox=null, stock_status="") — NEVER overwrite existing price/stock to 0 on an error/empty parse.
            if ($price <= 0 && $rawInStock === null && $rawHasBuybox === null && $availText === '') {
                continue;
            }

            $hasBuybox = $customScraper->detectHasBuybox($raw, $price > 0 ? $price : null);
            $isDelayedOrUnavailable = $customScraper->isDelayedOrUnavailableAvailability($availText);
            $isInStock = is_bool($rawInStock)
                ? $rawInStock
                : ($price > 0);
            $qtyLeft = $raw['max_quantity']
                ?? $raw['stock_summary']['quantity_left']
                ?? $raw['availability']['quantity_left']
                ?? null;

            // Treat "See All Buying Options" (no direct Buy Box) or delayed shipping ("Usually ships within...") as unavailable
            $available = $isInStock && $hasBuybox && !$isDelayedOrUnavailable && $price > 0;
            $stock = $available
                ? (is_numeric($qtyLeft) && (int) $qtyLeft > 0 ? (int) $qtyLeft : $defaultStock)
                : 0;

            $map[$asin] = [
                'asin' => $asin,
                'price' => $price,
                'list_price' => is_numeric($raw['price']['list_price'] ?? null) ? (float) $raw['price']['list_price'] : 0.0,
                'available' => $available,
                'availability_text' => $availText !== '' ? $availText : ($available ? 'In Stock' : 'Out of Stock'),
                'is_delayed' => $isDelayedOrUnavailable,
                'stock' => $stock,
                'has_buybox' => $hasBuybox,
                'title' => !empty($raw['title']) ? trim((string) $raw['title']) : null,
                'provider' => 'custom_scraper_api',
            ];
        }

        return $map;
    }

    /**
     * Fetch live price & stock for a single ASIN using the configured sync provider.
     */
    protected function fetchSingleAsinPriceStock(string $asin, ?string $existingUrl, array $config): array
    {
        $asin = strtoupper(trim($asin));
        $provider = (string) ($config['sync_provider'] ?? 'brightdata_lightweight');
        $url = !empty($existingUrl) ? (string) $existingUrl : "https://www.amazon.com/dp/{$asin}?th=1&psc=1";
        $apiCalls = 0;
        $data = null;

        if (in_array($provider, ['custom_scraper_api', 'paapi', 'keepa', 'brightdata_dataset'], true)) {
            $apiCalls = 1;
            $batch = match ($provider) {
                'custom_scraper_api' => $this->fetchBatchViaCustomScraperApi([$asin], $config),
                'paapi' => $this->fetchBatchViaPaApi([$asin], $config),
                'keepa' => $this->fetchBatchViaKeepa([$asin], $config),
                'brightdata_dataset' => $this->fetchBatchViaBrightDataDataset([$asin], $config),
            };
            $data = $batch[$asin] ?? null;
        } elseif ($provider === 'direct_http') {
            $data = $this->fetchViaDirectHttp($asin, $url, $config);
        } else {
            if (!empty($config['direct_http_first'])) {
                $data = $this->fetchViaDirectHttp($asin, $url, $config);
            }
            if (!$data) {
                $data = $this->fetchViaBrightDataLightweight($asin, $url, $config);
                $apiCalls = 1;
            }
        }

        return [
            'data' => $data,
            'api_calls' => $apiCalls,
            'provider' => $provider,
        ];
    }

    /**
     * Update ONLY price & stock for variants present in $asinDataMap while strictly preserving import-time profit margin.
     */
    protected function applyVariantPriceStockMap(Product $product, array $asinDataMap, array $config, bool $markSyncedAt = false): array
    {
        return DB::transaction(function () use ($product, $asinDataMap, $config, $markSyncedAt) {
            $product->load('variants');
            $product->refreshVisibility();
            $oldStock = (int) ($product->stock_quantity ?? 0);
            $oldPrice = (float) ($product->price ?? 0);
            $oldStatus = (string) $product->status;
            $parentAsin = strtoupper(trim((string) $product->amazon_asin));

            $stockChanged = false;
            $priceChanged = false;
            $newStock = $oldStock;
            $newPrice = $oldPrice;
            $suppCost = 0.0;
            $priceRule = null;
            $variantLogs = [];

            $titleResolver = app(AmazonVariantTitleResolver::class);
            $siblingDims = $titleResolver->extractSiblingOptionsByDimension($product);
            $hasVariantLastSyncedCol = \Illuminate\Support\Facades\Schema::hasColumn('product_variants', 'last_synced_at');
            $hasVariantAvailTextCol = \Illuminate\Support\Facades\Schema::hasColumn('product_variants', 'availability_text');

            if ($product->variants->isNotEmpty()) {
                $totalStock = 0;
                $minInStockPrice = null;
                $minAnyPrice = null;
                $minVariantOriginalPrice = null;
                $minAnyVariantOriginalPrice = null;
                $minAnyCost = 0.0;
                $minInStockCost = 0.0;
                $priceRule = $this->startPriceRule($product, $asinDataMap, 0.0, $config);

                foreach ($product->variants as $variant) {
                    $vAsin = strtoupper(trim((string) ($variant->amazon_asin ?: $parentAsin)));
                    $oldVarAvail = (int) ($variant->available_quantity ?? 0);
                    $oldVarStockCol = (int) ($variant->stock ?? 0);
                    $oldVarStock = $oldVarAvail > 0 ? $oldVarAvail : max(0, $oldVarStockCol);
                    $oldVarPrice = (float) ($variant->price ?? 0);
                    $newVarStock = $oldVarStock;
                    $newVarPrice = $oldVarPrice;

                    if (isset($asinDataMap[$vAsin])) {
                        $vInfo = $asinDataMap[$vAsin];
                        if (empty($vInfo['preserve_stock'])) {
                            $newVarStock = max(0, (int) ($vInfo['stock'] ?? (!empty($vInfo['available']) ? $config['default_stock'] : 0)));
                            if ($newVarStock !== $oldVarStock) {
                                $stockChanged = true;
                            }
                        }

                        $vCost = (float) ($vInfo['price'] ?? 0);
                        if ($vCost > 0) {
                            if (($config['markup_mode'] ?? 'product_field_or_preserve') !== 'cost_only_keep_price') {
                                $vCalc = $this->calculateTargetRetailPrice($product, $vCost, $oldVarPrice, $config);
                                $vCalc = $priceRule->check($oldVarPrice, $vCalc, $vCost, $vAsin);
                                // Detect bogus fallback price copied from a larger sibling pack (e.g. Pack of 2 == Pack of 12 == $33.23 vs real $5.97)
                                $hasSiblingWithSamePrice = $oldVarPrice > 0 && $product->variants->contains(
                                    fn($sv) => $sv->id !== $variant->id && abs((float) ($sv->price ?? 0) - $oldVarPrice) < 0.01
                                );
                                $isStaleFallbackCopy = $hasSiblingWithSamePrice && $vCalc > 0 && $vCalc < ($oldVarPrice * 0.75);

                                $isFixedPriceTracking = (string) ($product->amazon_markup_type ?? '') === 'fixed'
                                    && is_numeric($product->amazon_markup_value ?? null);
                                if ($oldVarPrice <= 0) {
                                    $newVarPrice = $vCalc;
                                    $priceChanged = true;
                                } elseif ($vCalc > $oldVarPrice && ($config['price_increase_action'] === 'auto_update_markup' || $isFixedPriceTracking)) {
                                    $newVarPrice = $vCalc;
                                    $priceChanged = true;
                                } elseif ($vCalc < $oldVarPrice && ($config['price_decrease_action'] === 'update_lower_price' || $isStaleFallbackCopy || $isFixedPriceTracking)) {
                                    $newVarPrice = $vCalc;
                                    $priceChanged = true;
                                }
                            }
                        }

                        $variant->stock = $newVarStock;
                        $variant->available_quantity = $newVarStock;
                        $variant->price = $newVarPrice;
                        $priceRule->dropSaleBelowCost($variant, 'discount_price', $vCost, $vAsin);
                        if ($hasVariantAvailTextCol && !empty($vInfo['availability_text'])) {
                            $variant->availability_text = \Illuminate\Support\Str::limit(trim((string) $vInfo['availability_text']), 255, '');
                        }
                        if ($hasVariantLastSyncedCol) {
                            $variant->last_synced_at = SyncClock::nowForDb();
                        }
                        $optVals = $titleResolver->extractVariantOptionValues($variant);
                        $resolvedTitle = $titleResolver->resolve(
                            !empty($vInfo['title']) ? (string) $vInfo['title'] : ($variant->title ?: null),
                            (string) ($product->name ?? ''),
                            $optVals,
                            $siblingDims
                        );
                        if ($resolvedTitle['title'] !== '') {
                            $variant->title = Str::limit($resolvedTitle['title'], 500, '');
                        }
                        $variant->save();

                        $variantLogs[] = [
                            'variant_id' => $variant->id,
                            'asin' => $vAsin,
                            'label' => $variant->combination_label,
                            'title' => $variant->title,
                            'title_source' => $resolvedTitle['source'],
                            'status' => !empty($vInfo['title']) ? 'ok' : 'fallback',
                            'old_stock' => $oldVarStock,
                            'new_stock' => $newVarStock,
                            'old_price' => $oldVarPrice,
                            'new_price' => $newVarPrice,
                        ];
                    }

                    $totalStock += $newVarStock;
                    $optionCost = (float) ($asinDataMap[$vAsin]['price'] ?? 0);
                    $effectiveVarPrice = ((float) ($variant->discount_price ?? 0) > 0)
                        ? (float) $variant->discount_price
                        : $newVarPrice;
                    if ($effectiveVarPrice > 0) {
                        if ($minAnyPrice === null || $effectiveVarPrice < $minAnyPrice) {
                            $minAnyPrice = $effectiveVarPrice;
                            $minAnyCost = $optionCost;
                            $minAnyVariantOriginalPrice = max($newVarPrice, $effectiveVarPrice);
                        }
                        if ($newVarStock > 0 && ($minInStockPrice === null || $effectiveVarPrice < $minInStockPrice)) {
                            $minInStockPrice = $effectiveVarPrice;
                            $minInStockCost = $optionCost;
                            $minVariantOriginalPrice = max($newVarPrice, $effectiveVarPrice);
                        }
                    }
                }

                $newStock = $totalStock;
                $targetParentPrice = $minInStockPrice ?? $minAnyPrice;
                if ($targetParentPrice !== null && ($priceChanged || $oldPrice <= 0 || abs($targetParentPrice - $oldPrice) > 0.001)) {
                    $newPrice = round($targetParentPrice, 2);
                    if (abs($newPrice - $oldPrice) > 0.001) {
                        $priceChanged = true;
                    }
                }
                $suppCost = $minInStockPrice !== null ? $minInStockCost : $minAnyCost;
            } elseif (isset($asinDataMap[$parentAsin])) {
                $pInfo = $asinDataMap[$parentAsin];
                $priceRule = $this->startPriceRule($product, [], (float) ($pInfo['price'] ?? 0), $config);
                $newStock = max(0, (int) ($pInfo['stock'] ?? (!empty($pInfo['available']) ? $config['default_stock'] : 0)));
                if ($newStock !== $oldStock) {
                    $stockChanged = true;
                }
                $suppCost = (float) ($pInfo['price'] ?? 0);
                if ($suppCost > 0 && ($config['markup_mode'] ?? 'product_field_or_preserve') !== 'cost_only_keep_price') {
                    $calcPrice = $this->calculateTargetRetailPrice($product, $suppCost, $oldPrice, $config);
                    $calcPrice = $priceRule->check($oldPrice, $calcPrice, $suppCost, $parentAsin);
                    if ($oldPrice <= 0) {
                        $newPrice = $calcPrice;
                        $priceChanged = true;
                    } elseif ($calcPrice > $oldPrice && $config['price_increase_action'] === 'auto_update_markup') {
                        $newPrice = $calcPrice;
                        $priceChanged = true;
                    } elseif ($calcPrice < $oldPrice && $config['price_decrease_action'] === 'update_lower_price') {
                        $newPrice = $calcPrice;
                        $priceChanged = true;
                    }
                }
            }

            if ($newStock !== $oldStock) {
                $stockChanged = true;
            }

            // Supplier-removed: parent ASIN definitively gone, or every
            // variant ASIN covered by this sync is definitively gone and
            // no variant has stock left. One removed variant among live
            // siblings only zeroes that variant (handled above).
            $removedAsins = [];
            $liveAsins = [];
            foreach ($asinDataMap as $mapAsin => $mapInfo) {
                if (!empty($mapInfo['supplier_removed'])) {
                    $removedAsins[] = strtoupper((string) $mapAsin);
                } else {
                    $liveAsins[] = strtoupper((string) $mapAsin);
                }
            }
            $variantAsins = $product->variants->map(
                fn ($v) => strtoupper(trim((string) ($v->amazon_asin ?: $parentAsin)))
            )->unique()->values()->all();
            $allVariantsRemoved = $variantAsins !== []
                && array_diff($variantAsins, $removedAsins) === [];
            $supplierRemoved = $liveAsins === []
                && $newStock <= 0
                && (in_array($parentAsin, $removedAsins, true) || $allVariantsRemoved);
            $wasSupplierUnavailable = !empty($product->supplier_unavailable_at);

            $isOutOfStock = $newStock <= 0;
            $newStatus = $oldStatus;
            if ($supplierRemoved) {
                $newStatus = $oldStatus === 'published' ? 'draft' : $oldStatus;
                $newStock = 0;
                if (Product::hasSupplierUnavailableColumns()
                    && ($oldStatus === 'published' || $wasSupplierUnavailable)) {
                    $product->supplier_unavailable_at = now();
                    $product->supplier_unavailable_supplier = 'amazon';
                    $product->supplier_unavailable_reason = 'Amazon product page not found for ASIN ' . $parentAsin;
                }
            } else {
                $newStatus = $product->statusAfterSync(!$isOutOfStock, $config['stock_out_action'] === 'unpublish_product', (bool) $config['auto_restock_enabled'], $liveAsins !== []);
                if ($wasSupplierUnavailable && $liveAsins !== [] && Product::hasSupplierUnavailableColumns()) {
                    $product->supplier_unavailable_at = null;
                    $product->supplier_unavailable_supplier = null;
                    $product->supplier_unavailable_reason = null;
                }
            }

            $sanitizedParentName = app(AmazonVariantTitleResolver::class)->sanitizeAmazonTitle((string) ($product->name ?? ''));
            if ($sanitizedParentName !== '' && $sanitizedParentName !== (string) ($product->name ?? '')) {
                $product->name = $sanitizedParentName;
            }

            $product->stock_quantity = $newStock;
            $product->price = $newPrice;
            $chosenVariantOriginalPrice = $minVariantOriginalPrice ?? $minAnyVariantOriginalPrice ?? null;
            if ($chosenVariantOriginalPrice !== null) {
                $product->original_price = max(round($chosenVariantOriginalPrice, 2), $newPrice);
            } elseif ((float) ($product->original_price ?? 0) < $newPrice) {
                $product->original_price = $newPrice;
            }
            if ((float) ($product->original_price ?? 0) > 0 && $newPrice / (float) $product->original_price < 0.3) {
                Log::warning('Suspicious discount after Amazon sync', [
                    'product_id' => $product->id,
                    'price' => $newPrice,
                    'original_price' => $product->original_price,
                ]);
            }
            $priceRule?->dropSaleBelowCost($product, 'sale_price', $suppCost, 'product');
            if ($suppCost > 0) {
                $product->cost_per_item = $suppCost;
            }
            $priceNotes = $priceRule?->finish() ?? [];
            $product->status = $newStatus;
            if ($markSyncedAt) {
                $product->amazon_synced_at = SyncClock::nowForDb();
            }
            $product->save();

            return [
                'old_stock' => $oldStock,
                'new_stock' => $newStock,
                'old_price' => $oldPrice,
                'new_price' => $newPrice,
                'changes_detected' => $stockChanged || $priceChanged || $priceNotes !== [] || ($oldStatus !== $newStatus),
                'variant_logs' => $variantLogs,
                'price_notes' => $priceNotes,
                'supplier_removed' => $supplierRemoved,
                'unavailable' => $supplierRemoved && $newStatus === 'draft',
            ];
        });
    }

    /**
     * Build a group of up to $groupSize unsynced variant ASINs with $leaderAsin first
     * so storefront detail-view sync fetches 10 variants per single /products/price-stock call
     * (e.g. 27 variants -> Group 1: 10 on load, Group 2: 10 on click outside G1, Group 3: 7 on click outside G1+G2).
     *
     * @return array{group_asins: array<int, string>, remaining_after: int}
     */
    protected function resolveDetailViewVariantGroup(
        Product $product,
        string $leaderAsin,
        string $tenant,
        int $groupSize = self::DETAIL_VIEW_VARIANT_GROUP_SIZE
    ): array {
        $leader = strtoupper(trim($leaderAsin));
        $allValid = $product->variants
            ->pluck('amazon_asin')
            ->map(fn($a) => strtoupper(trim((string) $a)))
            ->filter(fn($a) => strlen($a) === 10 && preg_match('/^[A-Z0-9]{10}$/', $a))
            ->unique()
            ->values()
            ->all();

        $cooldownHours = $this->resolveDetailViewCooldownHours($this->getConfig());
        $syncedByAsin = [];
        foreach ($product->variants as $v) {
            $va = strtoupper(trim((string) ($v->amazon_asin ?? '')));
            if ($va !== '' && !empty($v->last_synced_at) && SyncClock::isFresh($v->last_synced_at, $cooldownHours)) {
                $syncedByAsin[$va] = true;
            }
        }

        $unsynced = [];
        if ($leader !== '') {
            $unsynced[] = $leader;
        }
        foreach ($allValid as $asin) {
            if ($asin === $leader) {
                continue;
            }
            if (
                !Cache::has("{$tenant}_detail_view_asin_recent_{$product->id}_{$asin}")
                && !Cache::has($this->detailViewCheckedKey($product->id, $asin))
                && empty($syncedByAsin[$asin])
            ) {
                $unsynced[] = $asin;
            }
        }

        $groupAsins = array_slice($unsynced, 0, max(1, $groupSize));
        $remainingAfter = max(0, count($unsynced) - count($groupAsins));

        return [
            'group_asins' => $groupAsins,
            'remaining_after' => $remainingAfter,
        ];
    }

    /**
     * Stage 1 detail-view sync: fetch ONLY the single active/primary variant (~1.0s live, ~1ms cached)
     * so initial page load is ultra-fast; frontend then silently prefetches the next 9 variants in background.
     */
    protected function syncPrimaryVariantOnDetailView(Product $product, array $config): array
    {
        $primaryVariant = $this->resolvePrimaryVariant($product);
        $parentAsin = strtoupper(trim((string) $product->amazon_asin));
        $primaryAsin = strtoupper(trim((string) ($primaryVariant?->amazon_asin ?: $parentAsin)));
        $providers = $this->resolveDetailViewProviders($config);
        $provider = $providers['primary'];
        $tenant = $this->tenantCachePrefix();
        $cooldownHours = $this->resolveDetailViewCooldownHours($config);

        try {
            $asinDataMap = [];
            $this->markDetailViewChecked($product->id, [$primaryAsin]);

            if ($this->hasCustomScraperApi($config) && $primaryAsin !== '') {
                $this->recordApiRequests(1);
                $batchMap = $this->fetchBatchViaCustomScraperApi([$primaryAsin], $config, false);
                if (!empty($batchMap)) {
                    $provider = 'custom_scraper_api';
                    $asinDataMap = $batchMap;
                }
            }

            if (empty($asinDataMap)) {
                $fetchRes = $this->fetchSingleAsinPriceStockWithFallback($primaryAsin, $product->amazon_url, $config);
                if (($fetchRes['api_calls'] ?? 0) > 0) {
                    $this->recordApiRequests((int) $fetchRes['api_calls']);
                }
                $provider = (string) ($fetchRes['provider'] ?? $provider);
                $data = $fetchRes['data'] ?? null;
                if (!$data) {
                    throw new Exception("Unable to fetch primary price/stock for ASIN {$primaryAsin} via {$provider}.");
                }

                $asinDataMap = [
                    $primaryAsin => [
                        'price' => (float) ($data['price'] ?? 0),
                        'stock' => (int) ($data['stock'] ?? 0),
                        'available' => !empty($data['available']),
                        'title' => $data['title'] ?? null,
                    ],
                ];

                if (!empty($data['variants']) && is_array($data['variants'])) {
                    foreach ($data['variants'] as $vAsin => $vInfo) {
                        $cleanAsin = strtoupper(trim((string) $vAsin));
                        $vPrice = (float) ($vInfo['price'] ?? 0);
                        if (strlen($cleanAsin) === 10 && $cleanAsin !== $primaryAsin && $vPrice > 0) {
                            $asinDataMap[$cleanAsin] = $vInfo;
                        }
                    }
                }
            }

            $allValidAsins = $product->variants
                ->pluck('amazon_asin')
                ->map(fn($a) => strtoupper(trim((string) $a)))
                ->filter(fn($a) => strlen($a) === 10 && preg_match('/^[A-Z0-9]{10}$/', $a))
                ->unique()
                ->values()
                ->all();
            $remainingAfter = count(array_diff($allValidAsins, array_keys($asinDataMap)));

            $allDone = $remainingAfter === 0;
            $updateRes = $this->applyVariantPriceStockMap($product, $asinDataMap, $config, $allDone);
            $this->clearAsinFailure($primaryAsin);

            $syncedAsins = array_keys($asinDataMap);
            $syncedVariantIds = $this->resolveSyncedVariantIds($product, $syncedAsins);
            foreach ($syncedAsins as $sAsin) {
                Cache::put("{$tenant}_detail_view_asin_recent_{$product->id}_{$sAsin}", true, now()->addHours($cooldownHours));
            }
            if ($allDone) {
                Cache::put("{$tenant}_detail_view_sync_recent_{$product->id}", true, now()->addHours($cooldownHours));
            }

            InventorySyncLog::create([
                'product_id' => $product->id,
                'product_name' => $product->name,
                'supplier' => 'amazon',
                'supplier_id' => $primaryAsin,
                'status' => 'success',
                'changes_detected' => $updateRes['changes_detected'],
                'old_stock' => $updateRes['old_stock'],
                'new_stock' => $updateRes['new_stock'],
                'old_price' => $updateRes['old_price'],
                'new_price' => $updateRes['new_price'],
                'details' => [
                    'engine' => 'amazon_detail_view_primary',
                    'provider' => $provider,
                    'trigger' => 'detail_view',
                    'stage' => 'primary',
                    'group_size' => count($syncedAsins),
                    'remaining_count' => $remainingAfter,
                    'variants' => $updateRes['variant_logs'],
                    ...$updateRes['price_notes'],
                ],
            ]);

            return [
                'synced' => true,
                'repaired' => false,
                'supplier' => 'amazon',
                'stage' => 'primary',
                'has_remaining' => $remainingAfter > 0,
                'synced_asins' => $syncedAsins,
                'synced_variant_ids' => $syncedVariantIds,
                'product_id' => $product->id,
                'changes_detected' => $updateRes['changes_detected'],
                'error' => null,
            ];
        } catch (\Throwable $e) {
            $this->logSyncError($product, $e->getMessage(), $provider, [
                'trigger' => 'detail_view',
                'stage' => 'primary',
            ]);
            return [
                'synced' => false,
                'repaired' => false,
                'supplier' => 'amazon',
                'stage' => 'primary',
                'has_remaining' => false,
                'product_id' => $product->id,
                'changes_detected' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Background detail-view sync specifically for currently unavailable variants (stock <= 0 or price <= 0).
     * Processes 1 group of up to DETAIL_VIEW_VARIANT_GROUP_SIZE (10) unavailable ASINs per call
     * and returns has_remaining=true when more groups are needed so the storefront can chain 2nd/3rd groups silently.
     */
    protected function syncUnavailableVariantsOnDetailView(Product $product, array $config, array $excludeAsins = []): array
    {
        $tenant = $this->tenantCachePrefix();
        $cooldownHours = $this->resolveDetailViewCooldownHours($config);
        $lock = Cache::lock("{$tenant}_amazon_detail_unavail_{$product->id}", 45);
        if (!$lock->get()) {
            return [
                'synced' => false,
                'reason' => 'unavailable_sync_in_progress',
                'stage' => 'unavailable',
                'has_remaining' => false,
            ];
        }

        $providers = $this->resolveDetailViewProviders($config);
        $provider = $providers['primary'];

        try {
            $product->refresh();
            $product->loadMissing('variants');

            $excludedMap = array_flip(array_values(array_filter(array_map(
                fn($a) => strtoupper(trim((string) $a)),
                $excludeAsins
            ))));

            $allUnavailableAsins = $product->variants
                ->filter(function ($v) {
                    $stock = (int) ($v->stock ?? 0);
                    $availQty = (int) ($v->available_quantity ?? 0);
                    $price = (float) ($v->price ?? 0);
                    return ($stock <= 0 && $availQty <= 0) || $price <= 0;
                })
                ->pluck('amazon_asin')
                ->map(fn($a) => strtoupper(trim((string) $a)))
                ->filter(fn($a) => strlen($a) === 10
                    && preg_match('/^[A-Z0-9]{10}$/', $a)
                    && !isset($excludedMap[$a])
                    && !Cache::has($this->detailViewCheckedKey($product->id, $a)))
                ->unique()
                ->values()
                ->all();

            if (empty($allUnavailableAsins)) {
                return [
                    'synced' => false,
                    'reason' => 'no_unavailable_variants',
                    'stage' => 'unavailable',
                    'has_remaining' => false,
                    'checked_asins' => [],
                    'synced_asins' => [],
                    'synced_variant_ids' => [],
                ];
            }

            $groupAsins = array_slice($allUnavailableAsins, 0, self::DETAIL_VIEW_VARIANT_GROUP_SIZE);
            $stillRemaining = max(0, count($allUnavailableAsins) - count($groupAsins));

            $asinDataMap = [];
            $this->markDetailViewChecked($product->id, $groupAsins);
            if ($this->hasCustomScraperApi($config)) {
                $provider = 'custom_scraper_api';
                $this->recordApiRequests(1);
                $batchMap = $this->fetchBatchViaCustomScraperApi($groupAsins, $config, false);
                if (!empty($batchMap)) {
                    $asinDataMap = $batchMap;
                }
            } else {
                foreach ($groupAsins as $uAsin) {
                    $fetchRes = $this->fetchSingleAsinPriceStockWithFallback($uAsin, $product->amazon_url, $config);
                    if (($fetchRes['api_calls'] ?? 0) > 0) {
                        $this->recordApiRequests((int) $fetchRes['api_calls']);
                    }
                    if (!empty($fetchRes['data'])) {
                        $d = $fetchRes['data'];
                        $asinDataMap[$uAsin] = [
                            'price' => (float) ($d['price'] ?? 0),
                            'stock' => (int) ($d['stock'] ?? 0),
                            'available' => !empty($d['available']),
                            'availability_text' => $d['availability_text'] ?? (!empty($d['available']) ? 'In Stock' : 'Out of Stock'),
                            'title' => $d['title'] ?? null,
                        ];
                    }
                }
            }

            if (empty($asinDataMap)) {
                return [
                    'synced' => false,
                    'reason' => 'unavailable_batch_empty',
                    'stage' => 'unavailable',
                    'has_remaining' => $stillRemaining > 0,
                    'checked_asins' => $groupAsins,
                    'synced_asins' => [],
                    'synced_variant_ids' => [],
                ];
            }

            $updateRes = $this->applyVariantPriceStockMap($product, $asinDataMap, $config, false);
            $product->syncLowestVariantPrice();
            $syncedAsins = array_keys($asinDataMap);
            $syncedVariantIds = $this->resolveSyncedVariantIds($product, $syncedAsins);

            foreach ($syncedAsins as $sAsin) {
                if (!empty($asinDataMap[$sAsin]['available'])) {
                    Cache::put("{$tenant}_detail_view_asin_recent_{$product->id}_{$sAsin}", true, now()->addHours($cooldownHours));
                }
            }

            return [
                'synced' => true,
                'repaired' => false,
                'supplier' => 'amazon',
                'stage' => 'unavailable',
                'has_remaining' => $stillRemaining > 0,
                'checked_asins' => $groupAsins,
                'synced_asins' => $syncedAsins,
                'synced_variant_ids' => $syncedVariantIds,
                'product_id' => $product->id,
                'changes_detected' => $updateRes['changes_detected'],
                'error' => null,
            ];
        } catch (\Throwable $e) {
            Log::warning("Unavailable variants background sync failed for product #{$product->id}: " . $e->getMessage());
            return [
                'synced' => false,
                'stage' => 'unavailable',
                'has_remaining' => false,
                'reason' => 'unavailable_sync_error',
                'error' => $e->getMessage(),
            ];
        } finally {
            optional($lock)->release();
        }
    }

    /**
     * Stage 2 detail-view sync: silently sync remaining variant ASIN prices & stock in the background.
     */
    protected function syncRemainingVariantsOnDetailView(Product $product, array $config, array $excludeAsins = []): array
    {
        $tenant = $this->tenantCachePrefix();
        if (
            Cache::has("{$tenant}_detail_view_sync_recent_{$product->id}")
            || SyncClock::isFresh($product->amazon_synced_at, self::DETAIL_VIEW_COOLDOWN_HOURS)
        ) {
            return [
                'synced' => false,
                'fresh' => true,
                'reason' => 'recently_synced',
                'stage' => 'remaining',
                'has_remaining' => false,
            ];
        }

        $lock = Cache::lock("{$tenant}_amazon_detail_remaining_{$product->id}", 60);
        if (!$lock->get()) {
            return [
                'synced' => false,
                'reason' => 'remaining_sync_in_progress',
                'stage' => 'remaining',
                'has_remaining' => false,
            ];
        }

        $providers = $this->resolveDetailViewProviders($config);
        $provider = $providers['primary'];
        $secondaryProvider = $providers['secondary'];

        try {
            $product->refresh();
            $product->loadMissing('variants');

            $excludedMap = array_flip(array_values(array_filter(array_map(
                fn($a) => strtoupper(trim((string) $a)),
                $excludeAsins
            ))));

            // Silent Stage 2 prefetch: take up to 9 unsynced variants (completing Group 1 = 1 + 9 = 10 total)
            // in ONE single /products/price-stock call; any further groups of 10 load lazily on click.
            $allUnsyncedRemaining = $product->variants
                ->pluck('amazon_asin')
                ->map(fn($a) => strtoupper(trim((string) $a)))
                ->filter(fn($a) => strlen($a) === 10 && preg_match('/^[A-Z0-9]{10}$/', $a) && !isset($excludedMap[$a])
                    && !Cache::has("{$tenant}_detail_view_asin_recent_{$product->id}_{$a}")
                    && !Cache::has($this->detailViewCheckedKey($product->id, $a)))
                ->unique()
                ->values()
                ->all();
            $remainingAsins = array_slice($allUnsyncedRemaining, 0, max(1, self::DETAIL_VIEW_VARIANT_GROUP_SIZE - 1));
            $stillUnsyncedAfter = max(0, count($allUnsyncedRemaining) - count($remainingAsins));
            if ($this->hasCustomScraperApi($config)) {
                $provider = 'custom_scraper_api';
            }

            if (empty($remainingAsins)) {
                $product->amazon_synced_at = SyncClock::nowForDb();
                $product->save();
                Cache::put("{$tenant}_detail_view_sync_recent_{$product->id}", true, now()->addHours(self::DETAIL_VIEW_COOLDOWN_HOURS));

                return [
                    'synced' => false,
                    'reason' => 'no_remaining_asins',
                    'stage' => 'remaining',
                    'has_remaining' => false,
                ];
            }

            $asinDataMap = [];
            $apiCalls = 0;
            $this->markDetailViewChecked($product->id, $remainingAsins);

            if (in_array($provider, ['custom_scraper_api', 'paapi', 'keepa', 'brightdata_dataset'], true)) {
                $maxBatch = match ($provider) {
                    'custom_scraper_api' => 30,
                    'paapi' => 10,
                    'keepa' => 100,
                    'brightdata_dataset' => 25,
                    default => 10,
                };
                foreach (array_chunk($remainingAsins, $maxBatch) as $chunk) {
                    $apiCalls++;
                    try {
                        $batch = match ($provider) {
                            'custom_scraper_api' => $this->fetchBatchViaCustomScraperApi($chunk, $config),
                            'paapi' => $this->fetchBatchViaPaApi($chunk, $config),
                            'keepa' => $this->fetchBatchViaKeepa($chunk, $config),
                            'brightdata_dataset' => $this->fetchBatchViaBrightDataDataset($chunk, $config),
                        };
                    } catch (Exception $e) {
                        $batch = [];
                        Log::warning("Detail-view remaining batch via primary ({$provider}) failed: " . $e->getMessage());
                    }
                    if (is_array($batch)) {
                        foreach ($batch as $bAsin => $bInfo) {
                            $asinDataMap[strtoupper((string) $bAsin)] = $bInfo;
                        }
                    }
                }

                // Fallback missing ASINs to secondary provider if configured
                if ($secondaryProvider !== null) {
                    $missingAsins = array_values(array_diff($remainingAsins, array_keys($asinDataMap)));
                    foreach ($missingAsins as $mAsin) {
                        try {
                            $fbRes = $this->fetchSingleAsinPriceStock($mAsin, null, array_merge($config, [
                                'sync_provider' => $secondaryProvider,
                            ]));
                            $apiCalls += (int) ($fbRes['api_calls'] ?? 0);
                            if (!empty($fbRes['data'])) {
                                $asinDataMap[$mAsin] = $fbRes['data'];
                            }
                        } catch (Exception $e) {
                            Log::warning("Detail-view remaining fallback ({$secondaryProvider}) failed for {$mAsin}: " . $e->getMessage());
                        }
                    }
                }
            } elseif ($provider === 'direct_http') {
                foreach ($remainingAsins as $rAsin) {
                    try {
                        $rData = $this->fetchViaDirectHttp($rAsin, $this->buildUsAmazonUrl($rAsin, null, $config), $config);
                        if ($rData) {
                            $asinDataMap[$rAsin] = $rData;
                        }
                    } catch (Exception $e) {
                        Log::warning("Direct HTTP remaining variant sync failed for {$rAsin}: " . $e->getMessage());
                    }
                }
            } else {
                $amazonSettings = SiteSetting::where('group', 'amazon')->pluck('value', 'key')->toArray();
                $apiKey = $amazonSettings['amazon_brightdata_api_key'] ?? config('amazon.brightdata_api_key', '');
                $zone = $amazonSettings['amazon_brightdata_zone'] ?? config('amazon.brightdata_zone', '');

                if (empty($apiKey) || empty($zone)) {
                    throw new Exception('BrightData API key or zone is not configured in Amazon Scraper settings.');
                }

                foreach (array_chunk($remainingAsins, 5) as $poolChunk) {
                    $apiCalls += count($poolChunk);
                    $responses = Http::pool(function (\Illuminate\Http\Client\Pool $pool) use ($poolChunk, $apiKey, $zone, $config) {
                        foreach ($poolChunk as $rAsin) {
                            $targetUrl = $this->buildUsAmazonUrl($rAsin, null, $config);
                            $pool->as($rAsin)
                                ->withHeaders([
                                    'Authorization' => 'Bearer ' . $apiKey,
                                    'Content-Type' => 'application/json',
                                ])
                                ->timeout(25)
                                ->post('https://api.brightdata.com/request', [
                                    'zone' => $zone,
                                    'url' => $targetUrl,
                                    'country' => 'us',
                                    'format' => 'raw',
                                ]);
                        }
                    });

                    foreach ($poolChunk as $rAsin) {
                        $resp = $responses[$rAsin] ?? null;
                        if (!$resp || $resp instanceof \Throwable) {
                            continue;
                        }
                        if ($resp->status() === 404) {
                            $asinDataMap[$rAsin] = ['price' => 0.0, 'available' => false, 'stock' => 0, 'supplier_removed' => true, 'explicitly_out_of_stock' => true];
                            continue;
                        }
                        $html = $resp->body();
                        if (!$resp->successful() || empty($html)) {
                            continue;
                        }
                        if (str_contains($html, 'Page Not Found') || str_contains($html, 'Looking for something?')) {
                            $asinDataMap[$rAsin] = ['price' => 0.0, 'available' => false, 'stock' => 0, 'supplier_removed' => true, 'explicitly_out_of_stock' => true];
                            continue;
                        }
                        try {
                            $asinDataMap[$rAsin] = $this->parseLightweightHtml($html, (int) $config['default_stock']);
                        } catch (Exception $e) {
                            Log::warning("Remaining variant parse skipped for {$rAsin}: " . $e->getMessage());
                        }
                    }
                }
            }

            if ($apiCalls > 0) {
                $this->recordApiRequests($apiCalls);
            }

            $allDone = $stillUnsyncedAfter === 0;
            $cooldownHours = $this->resolveDetailViewCooldownHours($config);
            $updateRes = $this->applyVariantPriceStockMap($product, $asinDataMap, $config, $allDone);
            foreach (array_keys($asinDataMap) as $sAsin) {
                Cache::put("{$tenant}_detail_view_asin_recent_{$product->id}_{$sAsin}", true, now()->addHours($cooldownHours));
            }
            if ($allDone) {
                Cache::put("{$tenant}_detail_view_sync_recent_{$product->id}", true, now()->addHours($cooldownHours));
            }

            InventorySyncLog::create([
                'product_id' => $product->id,
                'product_name' => $product->name,
                'supplier' => 'amazon',
                'supplier_id' => (string) $product->amazon_asin,
                'status' => 'success',
                'changes_detected' => $updateRes['changes_detected'],
                'old_stock' => $updateRes['old_stock'],
                'new_stock' => $updateRes['new_stock'],
                'old_price' => $updateRes['old_price'],
                'new_price' => $updateRes['new_price'],
                'details' => [
                    'engine' => 'amazon_detail_view_remaining',
                    'provider' => $provider,
                    'trigger' => 'detail_view',
                    'stage' => 'remaining',
                    'requested_asins' => $remainingAsins,
                    'variants' => $updateRes['variant_logs'],
                    ...$updateRes['price_notes'],
                ],
            ]);

            $syncedAsins = array_keys($asinDataMap);
            $syncedVariantIds = $this->resolveSyncedVariantIds($product, $syncedAsins);

            return [
                'synced' => true,
                'repaired' => false,
                'supplier' => 'amazon',
                'stage' => 'remaining',
                'has_remaining' => false,
                'synced_asins' => $syncedAsins,
                'synced_variant_ids' => $syncedVariantIds,
                'product_id' => $product->id,
                'changes_detected' => $updateRes['changes_detected'],
                'error' => null,
            ];
        } catch (\Throwable $e) {
            $this->logSyncError($product, $e->getMessage(), $provider, [
                'trigger' => 'detail_view',
                'stage' => 'remaining',
            ]);
            return [
                'synced' => false,
                'repaired' => false,
                'supplier' => 'amazon',
                'stage' => 'remaining',
                'has_remaining' => false,
                'product_id' => $product->id,
                'changes_detected' => false,
                'error' => $e->getMessage(),
            ];
        } finally {
            optional($lock)->release();
        }
    }

    /**
     * Resolve local variant IDs corresponding to the synced ASIN list.
     */
    protected function resolveSyncedVariantIds(Product $product, array $syncedAsins): array
    {
        $product->loadMissing('variants');
        if (empty($syncedAsins) || $product->variants->isEmpty()) {
            return [];
        }

        $syncedMap = array_flip(array_map(fn($a) => strtoupper(trim((string) $a)), $syncedAsins));
        $parentAsin = strtoupper(trim((string) $product->amazon_asin));
        $ids = [];

        foreach ($product->variants as $v) {
            $vAsin = strtoupper(trim((string) ($v->amazon_asin ?: $parentAsin)));
            if (isset($syncedMap[$vAsin])) {
                $ids[] = (int) $v->id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Lazily fetch and persist per-variant gallery images (once per variant) for non-base child ASINs
     * so selecting a child variant displays all of its Amazon gallery photos instead of just 1 thumbnail.
     */
    protected function ensureVariantGalleryImages(Product $product, \App\Models\ProductVariant $variant, array $config): bool
    {
        static $hasImagesColCache = [];
        $dbName = (string) config('database.connections.mysql.database', 'default');
        if (!array_key_exists($dbName, $hasImagesColCache)) {
            try {
                $hasImagesColCache[$dbName] = \Illuminate\Support\Facades\Schema::hasColumn('product_variants', 'images');
            } catch (\Throwable) {
                $hasImagesColCache[$dbName] = false;
            }
        }
        if (!$hasImagesColCache[$dbName]) {
            return false;
        }

        $existing = is_array($variant->images) ? $variant->images : [];
        if (count($existing) >= 2) {
            return false;
        }

        $parentAsin = strtoupper(trim((string) $product->amazon_asin));
        $vAsin = strtoupper(trim((string) ($variant->amazon_asin ?? '')));
        if ($vAsin === '' || $vAsin === $parentAsin) {
            return false;
        }

        $tenant = $this->tenantCachePrefix();
        $attemptKey = "{$tenant}_variant_gallery_checked_{$variant->id}";
        if (Cache::has($attemptKey)) {
            return false;
        }
        Cache::put($attemptKey, true, now()->addHours(6));

        $postalCode = trim((string) ($config['us_zip_code'] ?? '11372')) ?: '11372';
        $this->recordApiRequests(1);
        $gallery = app(\Amazon\Services\AmazonCustomScraperService::class)->fetchVariantGalleryImages($vAsin, 'US', [
            'postal_code' => $postalCode,
            'limit' => 8,
            'timeout' => 15,
        ]);

        if (count($gallery) >= 2) {
            $variant->images = $gallery;
            // Always prefer the child ASIN's freshly fetched hero image over any stale/parent-inherited thumbnail
            $variant->image = $gallery[0];
            $variant->save();
            return true;
        }

        return false;
    }

    /**
     * On-demand fast sync for a single clicked Amazon variant if Stage 2 hasn't finished yet.
     */
    protected function syncSingleVariantOnDetailView(Product $product, array $config, int $variantId): array
    {
        $tenant = $this->tenantCachePrefix();
        $cooldownHours = $this->resolveDetailViewCooldownHours($config);
        $variant = $product->variants()->find($variantId);
        if (!$variant) {
            return [
                'synced' => false,
                'reason' => 'variant_not_found',
                'stage' => 'variant',
                'has_remaining' => false,
            ];
        }

        $variantCurrentlyUnavailable = ((int) ($variant->stock ?? 0) <= 0 && (int) ($variant->available_quantity ?? 0) <= 0)
            || (float) ($variant->price ?? 0) <= 0;

        if (
            !$variantCurrentlyUnavailable
            && (
                Cache::has("{$tenant}_detail_view_sync_recent_{$product->id}")
                || SyncClock::isFresh($product->amazon_synced_at, $cooldownHours)
            )
        ) {
            $galleryAdded = $this->ensureVariantGalleryImages($product, $variant, $config);
            return [
                'synced' => $galleryAdded,
                'fresh' => true,
                'reason' => $galleryAdded ? 'variant_gallery_populated' : 'recently_synced',
                'stage' => 'variant',
                'has_remaining' => false,
                'changes_detected' => $galleryAdded,
                'cooldown_hours' => $cooldownHours,
                'synced_variant_ids' => [$variantId],
            ];
        }

        $parentAsin = strtoupper(trim((string) $product->amazon_asin));
        $targetAsin = strtoupper(trim((string) ($variant->amazon_asin ?: $parentAsin)));

        $variantFreshInDb = !$variantCurrentlyUnavailable
            && !empty($variant->last_synced_at)
            && SyncClock::isFresh($variant->last_synced_at, $cooldownHours);

        if (
            !$variantCurrentlyUnavailable
            && (
                $variantFreshInDb
                || Cache::has("{$tenant}_detail_view_asin_recent_{$product->id}_{$targetAsin}")
            )
        ) {
            $galleryAdded = $this->ensureVariantGalleryImages($product, $variant, $config);
            return [
                'synced' => $galleryAdded,
                'fresh' => true,
                'reason' => $galleryAdded ? 'variant_gallery_populated' : 'variant_recently_synced',
                'stage' => 'variant',
                'has_remaining' => false,
                'changes_detected' => $galleryAdded,
                'synced_asins' => [$targetAsin],
                'synced_variant_ids' => $this->resolveSyncedVariantIds($product, [$targetAsin]),
            ];
        }

        // Also holds for sold-out options, which skip the longer waiting times above.
        if (Cache::has($this->detailViewCheckedKey($product->id, $targetAsin))) {
            return [
                'synced' => false,
                'fresh' => true,
                'reason' => 'variant_recently_checked',
                'stage' => 'variant',
                'has_remaining' => false,
            ];
        }

        $lock = Cache::lock("{$tenant}_amazon_detail_variant_{$product->id}_{$targetAsin}", 30);
        if (!$lock->get()) {
            return [
                'synced' => false,
                'reason' => 'variant_sync_in_progress',
                'stage' => 'variant',
                'has_remaining' => false,
            ];
        }

        $providers = $this->resolveDetailViewProviders($config);
        $provider = $providers['primary'];

        try {
            $asinDataMap = [];
            $remainingAfter = 0;
            $this->markDetailViewChecked($product->id, [$targetAsin]);

            // Group-leader batch sync: when clicking a variant outside already-synced groups,
            // sync the clicked variant + up to 9 unsynced siblings (group of 10) in ONE /products/price-stock call.
            if ($this->hasCustomScraperApi($config) && $product->variants->count() > 1) {
                $groupInfo = $this->resolveDetailViewVariantGroup($product, $targetAsin, $tenant, self::DETAIL_VIEW_VARIANT_GROUP_SIZE);
                $groupAsins = $groupInfo['group_asins'];
                $remainingAfter = $groupInfo['remaining_after'];
                $this->recordApiRequests(1);
                $batchMap = $this->fetchBatchViaCustomScraperApi($groupAsins, $config, false);
                if (!empty($batchMap)) {
                    // Options without an answer keep their own check for when a shopper picks them.
                    $this->markDetailViewChecked($product->id, array_keys(array_filter($batchMap)));
                    $provider = 'custom_scraper_api';
                    $asinDataMap = $batchMap;
                }
            }

            // If the clicked variant itself was missing from the batch (e.g. 503/captcha on that ASIN),
            // ALWAYS fall back to single-ASIN fetch (Primary -> Secondary) so the clicked variant actually updates!
            if (empty($asinDataMap[$targetAsin])) {
                $fetchRes = $this->fetchSingleAsinPriceStockWithFallback($targetAsin, $product->amazon_url, $config);
                if (($fetchRes['api_calls'] ?? 0) > 0) {
                    $this->recordApiRequests((int) $fetchRes['api_calls']);
                }
                $provider = (string) ($fetchRes['provider'] ?? $provider);
                $data = $fetchRes['data'] ?? null;
                if (!$data && empty($asinDataMap)) {
                    throw new Exception("Unable to fetch variant price/stock for ASIN {$targetAsin} via {$provider}.");
                }

                if ($data) {
                    $asinDataMap[$targetAsin] = [
                        'price' => (float) ($data['price'] ?? 0),
                        'stock' => (int) ($data['stock'] ?? 0),
                        'available' => !empty($data['available']),
                        'availability_text' => $data['availability_text'] ?? (!empty($data['available']) ? 'In Stock' : 'Out of Stock'),
                        'title' => $data['title'] ?? null,
                    ];

                    if (!empty($data['variants']) && is_array($data['variants'])) {
                        foreach ($data['variants'] as $vAsin => $vInfo) {
                            $cleanAsin = strtoupper(trim((string) $vAsin));
                            $vPrice = (float) ($vInfo['price'] ?? 0);
                            if (strlen($cleanAsin) === 10 && $cleanAsin !== $targetAsin && $vPrice > 0 && empty($asinDataMap[$cleanAsin])) {
                                $asinDataMap[$cleanAsin] = $vInfo;
                            }
                        }
                    }
                }
                if ($remainingAfter === 0 && empty($asinDataMap[$targetAsin])) {
                    $remainingAfter = 1;
                }
            }

            // Recompute remaining unsynced variants from what actually synced (R3)
            $syncedNow = array_map(
                fn ($a) => strtoupper(trim((string) $a)),
                array_keys($asinDataMap)
            );
            $stillUnsynced = [];
            foreach ($product->variants as $v) {
                $va = strtoupper(trim((string) ($v->amazon_asin ?: $parentAsin)));
                if ($va === '' || in_array($va, $syncedNow, true)) {
                    continue;
                }
                if (Cache::has("{$tenant}_detail_view_asin_recent_{$product->id}_{$va}")) {
                    continue;
                }
                if (!empty($v->last_synced_at) && SyncClock::isFresh($v->last_synced_at, $cooldownHours)) {
                    continue;
                }
                $stillUnsynced[] = $va;
            }
            $remainingAfter = count(array_unique($stillUnsynced));
            $allDone = $remainingAfter === 0;
            $updateRes = $this->applyVariantPriceStockMap($product, $asinDataMap, $config, $allDone);
            $this->ensureVariantGalleryImages($product, $variant->fresh() ?? $variant, $config);
            $product->syncLowestVariantPrice();
            $syncedAsins = array_keys($asinDataMap);
            $syncedVariantIds = $this->resolveSyncedVariantIds($product, $syncedAsins);

            foreach ($syncedAsins as $sAsin) {
                Cache::put("{$tenant}_detail_view_asin_recent_{$product->id}_{$sAsin}", true, now()->addHours($cooldownHours));
            }
            if ($allDone) {
                Cache::put("{$tenant}_detail_view_sync_recent_{$product->id}", true, now()->addHours($cooldownHours));
            }

            InventorySyncLog::create([
                'product_id' => $product->id,
                'product_name' => $product->name,
                'supplier' => 'amazon',
                'supplier_id' => $targetAsin,
                'status' => 'success',
                'changes_detected' => $updateRes['changes_detected'],
                'old_stock' => $updateRes['old_stock'],
                'new_stock' => $updateRes['new_stock'],
                'old_price' => $updateRes['old_price'],
                'new_price' => $updateRes['new_price'],
                'details' => [
                    'engine' => 'amazon_detail_view_variant',
                    'provider' => $provider,
                    'trigger' => 'detail_view',
                    'stage' => 'variant',
                    'variant_id' => $variantId,
                    'variants' => $updateRes['variant_logs'],
                    ...$updateRes['price_notes'],
                ],
            ]);

            return [
                'synced' => true,
                'repaired' => false,
                'supplier' => 'amazon',
                'stage' => 'variant',
                'has_remaining' => false,
                'synced_asins' => $syncedAsins,
                'synced_variant_ids' => $syncedVariantIds,
                'product_id' => $product->id,
                'changes_detected' => $updateRes['changes_detected'],
                'error' => null,
            ];
        } catch (\Throwable $e) {
            $this->logSyncError($product, $e->getMessage(), $provider, [
                'trigger' => 'detail_view',
                'stage' => 'variant',
                'variant_id' => $variantId,
            ]);
            return [
                'synced' => false,
                'repaired' => false,
                'supplier' => 'amazon',
                'stage' => 'variant',
                'has_remaining' => false,
                'product_id' => $product->id,
                'changes_detected' => false,
                'error' => $e->getMessage(),
            ];
        } finally {
            optional($lock)->release();
        }
    }

    /**
     * Sync an Amazon product using the Direct ASIN / Link Import pipeline (AmazonImportService).
     */
    protected function syncViaDirectImport(Product $product, array $config, bool $isBroken, string $trigger = 'detail_view'): array
    {
        $oldStock = (int) ($product->stock_quantity ?? 0);
        $oldPrice = (float) ($product->price ?? 0);
        $inferred = $this->inferExistingMarkup($product);
        $markupType = $inferred['type'] === 'fixed' ? 'fixed' : 'percentage';
        $pct = $markupType === 'percentage' ? (float) $inferred['value'] : 0.0;
        $fixed = $markupType === 'fixed' ? (float) $inferred['value'] : 0.0;
        if ($inferred['inferred']) {
            // No saved markup: the import works it out from the live cost of the option the price belongs to.
            [$markupType, $pct, $fixed] = ['percentage', 0.0, 0.0];
        }

        try {
            $product->loadMissing('variants');
            $knownVariantAsins = $product->variants->pluck('amazon_asin')->filter()->unique()->values()->all();
            $oldVariantDescriptions = [];
            foreach ($product->variants as $existingVar) {
                $descKey = strtoupper(trim((string) ($existingVar->amazon_asin ?? $existingVar->sku ?? $existingVar->id)));
                $oldVariantDescriptions[$descKey] = trim((string) ($existingVar->description ?? ''));
            }

            $syncStart = microtime(true);
            $importService = app(\Amazon\Services\AmazonImportService::class);
            $providers = $this->resolveDetailViewProviders($config);
            $hasCustomScraper = $this->hasCustomScraperApi($config);
            $rawChain = ($trigger === 'manual' && $hasCustomScraper)
                ? ['custom_scraper_api', $providers['primary'], $providers['secondary']]
                : [$providers['primary'], $providers['secondary'], $hasCustomScraper ? 'custom_scraper_api' : null];
            $providerChain = array_values(array_filter(array_unique($rawChain)));
            $usedProvider = $providers['primary'];
            $fallbackUsed = false;
            $lastErr = null;
            $succeeded = false;

            foreach ($providerChain as $idx => $tryProvider) {
                $this->recordApiRequests(1);
                try {
                    if ($tryProvider === 'custom_scraper_api') {
                        app(\Amazon\Services\AmazonCustomScraperService::class)->fullResyncProduct(
                            (string) $product->amazon_asin,
                            $pct,
                            $product->category_id ? (int) $product->category_id : null,
                            (int) $config['default_stock'],
                            (string) ($product->status ?: 'published'),
                            $markupType,
                            $fixed,
                            [
                                'country' => 'US',
                                'postal_code' => trim((string) ($config['us_zip_code'] ?? '11372')) ?: '11372',
                                'mark_no_buybox_unavailable' => true,
                            ]
                        );
                    } else {
                        $importService->importAmazonProduct(
                            (string) $product->amazon_asin,
                            $pct,
                            $product->category_id ? (int) $product->category_id : null,
                            (int) $config['default_stock'],
                            (string) ($product->status ?: 'published'),
                            $markupType,
                            $fixed,
                            $knownVariantAsins
                        );
                    }
                    $usedProvider = $tryProvider;
                    $fallbackUsed = $idx > 0;
                    $succeeded = true;
                    break;
                } catch (Exception $providerErr) {
                    $lastErr = $providerErr;
                    if ($idx === 0 && count($providerChain) > 1) {
                        Log::warning("Full re-sync primary provider ({$tryProvider}) failed for ASIN {$product->amazon_asin}: {$providerErr->getMessage()}. Falling back to secondary ({$providerChain[1]}).");
                    }
                }
            }

            if (!$succeeded) {
                throw ($lastErr ?: new Exception("Full re-sync failed for ASIN {$product->amazon_asin}."));
            }

            $syncDurationMs = (int) round((microtime(true) - $syncStart) * 1000);
            $variantChanges = $importService->getLastSyncVariantChanges((int) $product->id);
            $product->refresh();
            $product->status = $product->statusAfterSync(
                (int) $product->stock_quantity > 0,
                $config['stock_out_action'] === 'unpublish_product',
                (bool) $config['auto_restock_enabled']
            );
            $product->save();
            $product->load(['variants', 'images']);

            $auditService = app(AmazonCatalogAuditService::class);
            $validation = $auditService->validateProduct($product);

            $deferredById = [];
            foreach (($variantChanges['deferred_variants'] ?? []) as $dv) {
                if (!empty($dv['variant_id'])) {
                    $deferredById[(int) $dv['variant_id']] = $dv['reason'] ?? 'deferred_by_web_time_budget';
                }
            }

            $titleResolver = app(AmazonVariantTitleResolver::class);
            $sanitizedParentName = $titleResolver->sanitizeAmazonTitle((string) ($product->name ?? ''));
            if ($sanitizedParentName !== '' && $sanitizedParentName !== (string) ($product->name ?? '')) {
                $product->name = $sanitizedParentName;
                $product->save();
            }
            $siblingDims = $titleResolver->extractSiblingOptionsByDimension($product);

            $variantResults = [];
            $failedVariants = [];
            foreach ($product->variants as $v) {
                $vTitle = trim((string) ($v->title ?? ''));
                // Systemically fill missing_title AND sanitize/clean existing titles (pipe subtitles, duplicate weight suffixes)
                if (trim((string) ($product->name ?? '')) !== '') {
                    $optVals = $titleResolver->extractVariantOptionValues($v);
                    $resolved = $titleResolver->resolve($vTitle !== '' ? $vTitle : null, (string) $product->name, $optVals, $siblingDims);
                    $cleanedVTitle = Str::limit($resolved['title'], 500, '');
                    if ($cleanedVTitle !== '' && $cleanedVTitle !== $vTitle) {
                        $v->title = $cleanedVTitle;
                        $v->save();
                        $vTitle = trim((string) $v->title);
                    }
                }
                $vHasImg = trim((string) ($v->image ?? '')) !== '';
                $vIssues = [];
                if ($vTitle === '') {
                    $vIssues[] = 'missing_title';
                }
                if (!$vHasImg) {
                    $vIssues[] = 'blank_image';
                }
                if (isset($deferredById[(int) $v->id])) {
                    $vIssues[] = $deferredById[(int) $v->id];
                }
                $vStatus = empty($vIssues) ? 'success' : 'failed';
                $entry = [
                    'variant_id' => $v->id,
                    'asin' => $v->amazon_asin,
                    'sku' => $v->sku,
                    'label' => $v->combination_label,
                    'title' => $vTitle ?: null,
                    'has_image' => $vHasImg,
                    'price' => (float) $v->price,
                    'stock' => (int) ($v->available_quantity ?: $v->stock),
                    'status' => $vStatus,
                    'issues' => $vIssues,
                ];
                $variantResults[] = $entry;
                if ($vStatus === 'failed') {
                    $failedVariants[] = $entry;
                }
            }

            $backgroundJob = null;
            $deferredVariantIds = array_values(array_map('intval', array_keys($deferredById)));
            if (!empty($deferredVariantIds)) {
                $syncedVariantIds = array_values(array_map(
                    'intval',
                    array_column(
                        array_filter($variantResults, fn($vr) => ($vr['status'] ?? '') === 'success'),
                        'variant_id'
                    )
                ));
                $genuineFailed = array_values(array_filter(
                    $failedVariants,
                    fn($fv) => !in_array('deferred_by_web_time_budget', $fv['issues'] ?? [], true)
                ));
                $backgroundJob = app(AmazonVariantSyncJobService::class)->enqueueContinuation(
                    $product,
                    $syncedVariantIds,
                    $deferredVariantIds,
                    $genuineFailed,
                    'deferred_by_web_time_budget',
                    false
                );
            }

            $newStock = (int) ($product->stock_quantity ?? 0);
            $newPrice = (float) ($product->price ?? 0);
            $changesDetected = $isBroken || $oldStock !== $newStock || abs($oldPrice - $newPrice) > 0.001;

            InventorySyncLog::create([
                'product_id' => $product->id,
                'product_name' => $product->name,
                'supplier' => 'amazon',
                'supplier_id' => (string) $product->amazon_asin,
                'status' => $backgroundJob ? 'partial' : (empty($failedVariants) ? 'success' : 'partial'),
                'changes_detected' => $changesDetected,
                'old_stock' => $oldStock,
                'new_stock' => $newStock,
                'old_price' => $oldPrice,
                'new_price' => $newPrice,
                'details' => [
                    'engine' => $isBroken ? 'amazon_detail_view_repair' : 'amazon_direct_import_sync',
                    'provider' => $usedProvider,
                    'trigger' => $trigger,
                    'repaired' => $isBroken,
                    'sync_duration_ms' => $syncDurationMs,
                    'variant_results' => $variantResults,
                    'failed_variants' => $failedVariants,
                    'variant_changes' => $variantChanges,
                    'background_job' => $backgroundJob,
                    'validation' => $validation,
                ],
            ]);

            $descriptionsStored = 0;
            $descriptionsChanged = 0;
            foreach ($product->variants as $v) {
                $newDesc = trim((string) ($v->description ?? ''));
                if ($newDesc !== '') {
                    $descriptionsStored++;
                    $descKey = strtoupper(trim((string) ($v->amazon_asin ?? $v->sku ?? $v->id)));
                    $prevDesc = $oldVariantDescriptions[$descKey] ?? '';
                    if ($prevDesc !== $newDesc) {
                        $descriptionsChanged++;
                    }
                }
            }
            $unavailableCount = $product->variants->filter(fn($v) => (int) ($v->available_quantity ?? $v->stock ?? 0) <= 0)->count();
            $priceNullCount = $product->variants->filter(fn($v) => (float) ($v->price ?? 0) <= 0)->count();
            $syncReport = [
                'provider' => $usedProvider,
                'variants_total' => $product->variants->count(),
                'descriptions_updated' => $descriptionsChanged,
                'descriptions_changed' => $descriptionsChanged,
                'descriptions_stored' => $descriptionsStored,
                'unavailable_count' => $unavailableCount,
                'price_null_count' => $priceNullCount,
                'removed_or_disabled' => count($variantChanges['soft_disabled'] ?? []),
            ];

            return [
                'synced' => true,
                'repaired' => $isBroken,
                'supplier' => 'amazon',
                'product_id' => $product->id,
                'changes_detected' => $changesDetected,
                'sync_duration_ms' => $syncDurationMs,
                'provider' => $usedProvider,
                'sync_report' => $syncReport,
                'fallback_mode' => false,
                'source' => 'live_scraper',
                'snapshot_date' => now()->toIso8601String(),
                'variant_results' => $variantResults,
                'failed_variants' => $failedVariants,
                'variant_changes' => $variantChanges,
                'background_job' => $backgroundJob,
                'validation' => $validation,
                'error' => null,
            ];
        } catch (\Throwable $e) {
            $errMsg = $e->getMessage();
            $isDatabaseError = ($e instanceof \Illuminate\Database\QueryException)
                || str_contains($errMsg, 'SQLSTATE[');
            if (!$isDatabaseError && InventorySyncService::isDefinitiveSupplierRemoved($errMsg, (int) $e->getCode() ?: null)) {
                $removed = app(InventorySyncService::class)->handleSupplierRemoved(
                    $product,
                    'amazon',
                    (string) $product->amazon_asin,
                    $errMsg,
                    ['_trigger' => $trigger]
                );
                return [
                    'synced' => false,
                    'repaired' => false,
                    'supplier' => 'amazon',
                    'product_id' => $product->id,
                    'changes_detected' => !empty($removed['auto_unpublished']),
                    'unavailable' => !empty($removed['unavailable']),
                    'supplier_removed' => true,
                    'error' => $errMsg,
                ];
            }
            $isCaptcha = !$isDatabaseError && (bool) preg_match('/captcha|robot\s*check|automated\s*access/i', $errMsg);
            $isUpstreamTimeoutOrRestricted = !$isDatabaseError && (bool) preg_match(
                '/captcha|robot\s*check|automated\s*access|timed?\s*out|unable\s+to\s+scrape|temporarily\s+restricted|cURL\s+error\s+28|429|502|503|504|524|connection\s+(?:refused|reset|timed)/i',
                $errMsg
            );

            // When live Amazon scraping hits CAPTCHA, timeout, or restriction on a product with existing
            // stored variants (e.g. Lahome 107v / JLab 22v), NEVER fail with "Last sync" unchanged —
            // fall back cleanly to the stored scraper snapshot and complete all variants in background.
            if ($isUpstreamTimeoutOrRestricted && $product->variants->isNotEmpty()) {
                $allVariantIds = $product->variants->pluck('id')->map(fn($id) => (int) $id)->values()->all();
                $snapshotDate = $product->amazon_synced_at
                    ? \Carbon\Carbon::parse($product->amazon_synced_at)->toIso8601String()
                    : ($product->updated_at ? $product->updated_at->toIso8601String() : now()->toIso8601String());
                $reason = $isCaptcha
                    ? 'amazon_captcha_using_snapshot'
                    : 'upstream_scrape_restricted_using_snapshot';
                $backgroundJob = app(AmazonVariantSyncJobService::class)->enqueueContinuation(
                    $product,
                    [],
                    $allVariantIds,
                    [],
                    $reason,
                    true,
                    $snapshotDate,
                    $errMsg
                );

                InventorySyncLog::create([
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'supplier' => 'amazon',
                    'supplier_id' => (string) $product->amazon_asin,
                    'status' => 'partial',
                    'changes_detected' => false,
                    'old_stock' => $oldStock,
                    'new_stock' => $oldStock,
                    'old_price' => $oldPrice,
                    'new_price' => $oldPrice,
                    'details' => [
                        'engine' => 'amazon_snapshot_fallback_queued',
                        'trigger' => $trigger,
                        'fallback_mode' => true,
                        'source' => 'stored_snapshot',
                        'snapshot_date' => $snapshotDate,
                        'upstream_error' => $errMsg,
                        'background_job' => $backgroundJob,
                    ],
                ]);

                $shortErr = Str::limit(trim($errMsg), 180);
                return [
                    'synced' => true,
                    'repaired' => false,
                    'supplier' => 'amazon',
                    'product_id' => $product->id,
                    'changes_detected' => false,
                    'status_override' => 'queued',
                    'fallback_mode' => true,
                    'source' => 'stored_snapshot',
                    'snapshot_date' => $snapshotDate,
                    'upstream_error' => $shortErr,
                    'background_job' => $backgroundJob,
                    'variant_results' => [],
                    'failed_variants' => [],
                    'notice' => $isCaptcha
                        ? "Amazon returned a CAPTCHA ({$shortErr}) — using stored snapshot (dated " . substr($snapshotDate, 0, 10) . ")."
                        : "Live Amazon scrape failed ({$shortErr}) — using stored snapshot (dated " . substr($snapshotDate, 0, 10) . ").",
                    'error' => null,
                ];
            }

            $friendlyError = $isCaptcha
                ? 'Amazon returned a CAPTCHA verification page — existing product data was preserved. Click Retry Sync to try again.'
                : $errMsg;

            $this->logSyncError($product, $friendlyError, $isBroken ? 'detail_view_repair' : 'detail_view_direct_import', [
                'trigger' => $trigger,
                'repaired' => $isBroken,
                'error_code' => $isCaptcha ? 'captcha_blocked' : 'sync_exception',
                'retryable' => true,
            ]);
            return [
                'synced' => false,
                'repaired' => false,
                'supplier' => 'amazon',
                'product_id' => $product->id,
                'changes_detected' => false,
                'error_code' => $isCaptcha ? 'captcha_blocked' : 'sync_exception',
                'retryable' => true,
                'error' => $friendlyError,
            ];
        }
    }

    /**
     * Manually synchronize a single Amazon product (with auto-repair fallback if structurally broken).
     */
    public function syncSingleManualProduct(Product $product): array
    {
        $config = $this->getConfig();
        $tenant = $this->tenantCachePrefix();
        $product->loadMissing(['variants', 'images']);

        // For high-variant products (>= 15 variants: JLab 22v, eos 29v, Swaddlers 34v, Little Movers 38v,
        // Kitchen Mats 53v, Lahome 107v) under web requests, persist & queue IMMEDIATELY (<200ms)
        // so Sync Now NEVER hits a gateway timeout and ALWAYS survives page reload mid-sync!
        $isWebRequest = PHP_SAPI !== 'cli';
        $variantCount = $product->variants->count();
        $providers = $this->resolveDetailViewProviders($config);
        $hasCustomScraper = $this->hasCustomScraperApi($config);
        $asyncVariantThreshold = ($providers['primary'] === 'custom_scraper_api' || $hasCustomScraper) ? 60 : 15;
        if ($isWebRequest && $variantCount >= $asyncVariantThreshold && !app()->runningUnitTests()) {
            $allVariantIds = $product->variants->pluck('id')->map(fn($id) => (int) $id)->values()->all();
            $snapshotDate = $product->amazon_synced_at
                ? \Carbon\Carbon::parse($product->amazon_synced_at)->toIso8601String()
                : ($product->updated_at ? $product->updated_at->toIso8601String() : now()->toIso8601String());
            $backgroundJob = app(AmazonVariantSyncJobService::class)->enqueueContinuation(
                $product,
                [],
                $allVariantIds,
                [],
                'high_variant_async_queue',
                false,
                $snapshotDate
            );

            return [
                'status' => 'queued',
                'product_id' => $product->id,
                'asin' => $product->amazon_asin,
                'name' => $product->name,
                'repaired' => false,
                'changes_detected' => false,
                'old_stock' => (int) ($product->stock_quantity ?? 0),
                'new_stock' => (int) ($product->stock_quantity ?? 0),
                'old_price' => (float) ($product->price ?? 0),
                'new_price' => (float) ($product->price ?? 0),
                'variant_results' => [],
                'failed_variants' => [],
                'background_job' => $backgroundJob,
                'fallback_mode' => false,
                'notice' => "Queued background sync for {$variantCount} variants — safe to reload page; progress updates automatically.",
            ];
        }

        $isBroken = app(InventorySyncService::class)->isProductStructurallyBroken($product);
        $oldStock = (int) ($product->stock_quantity ?? 0);
        $oldPrice = (float) ($product->price ?? 0);
        $syncRes = $this->syncViaDirectImport($product, $config, $isBroken, 'manual');

        if ($syncRes['synced']) {
            $isSnapshotFallback = !empty($syncRes['fallback_mode']) || ($syncRes['source'] ?? '') === 'stored_snapshot';
            if (!$isSnapshotFallback) {
                Cache::put("{$tenant}_detail_view_sync_recent_{$product->id}", true, now()->addHours(self::DETAIL_VIEW_COOLDOWN_HOURS));
                if (empty($syncRes['background_job'])) {
                    app(AmazonVariantSyncJobService::class)->clearJobState((int) $product->id);
                }
            }

            $resolvedStatus = $syncRes['status_override']
                ?? ($isSnapshotFallback
                    ? 'stale_snapshot'
                    : (!empty($syncRes['background_job']) && !empty($syncRes['background_job']['pending_variant_ids'])
                        ? 'running'
                        : (empty($syncRes['failed_variants']) ? 'success' : 'partial')));

            return [
                'status' => $resolvedStatus,
                'product_id' => $product->id,
                'asin' => $product->amazon_asin,
                'name' => $product->name,
                'repaired' => $isBroken,
                'changes_detected' => $syncRes['changes_detected'],
                'old_stock' => $oldStock,
                'new_stock' => (int) ($product->stock_quantity ?? 0),
                'old_price' => $oldPrice,
                'new_price' => (float) ($product->price ?? 0),
                'sync_duration_ms' => $syncRes['sync_duration_ms'] ?? null,
                'variant_results' => $syncRes['variant_results'] ?? [],
                'failed_variants' => $syncRes['failed_variants'] ?? [],
                'variant_changes' => $syncRes['variant_changes'] ?? ['added' => [], 'soft_disabled' => [], 'blank_image_variants' => []],
                'background_job' => $syncRes['background_job'] ?? null,
                'fallback_mode' => (bool) ($syncRes['fallback_mode'] ?? false),
                'provider' => $syncRes['provider'] ?? null,
                'sync_report' => $syncRes['sync_report'] ?? null,
                'source' => $syncRes['source'] ?? ($syncRes['background_job']['source'] ?? null),
                'snapshot_date' => $syncRes['snapshot_date'] ?? ($syncRes['background_job']['snapshot_date'] ?? null),
                'upstream_error' => $syncRes['upstream_error'] ?? ($syncRes['background_job']['upstream_error'] ?? null),
                'notice' => $syncRes['notice'] ?? null,
                'validation' => $syncRes['validation'] ?? null,
            ];
        }

        return [
            'status' => 'failed',
            'product_id' => $product->id,
            'asin' => $product->amazon_asin,
            'name' => $product->name,
            'repaired' => false,
            'error_code' => $syncRes['error_code'] ?? 'sync_failed',
            'retryable' => (bool) ($syncRes['retryable'] ?? true),
            'error' => $syncRes['error'] ?? 'Sync failed',
        ];
    }

    /**
     * Retry syncing a single failed variant by variant_id (e.g. after a 28/29 partial sync).
     */
    public function syncSingleVariantManual(Product $product, int $variantId): array
    {
        $product->loadMissing(['variants', 'images']);
        $variant = $product->variants->firstWhere('id', $variantId);
        if (!$variant) {
            return [
                'status' => 'failed',
                'product_id' => $product->id,
                'variant_id' => $variantId,
                'error' => "Variant #{$variantId} not found on product #{$product->id}.",
            ];
        }

        $config = $this->getConfig();
        $vAsin = strtoupper(trim((string) ($variant->amazon_asin ?: $product->amazon_asin)));
        $titleResolver = app(AmazonVariantTitleResolver::class);
        $siblingDims = $titleResolver->extractSiblingOptionsByDimension($product);

        try {
            $fetched = $this->fetchSingleVariantDataForAsin($vAsin, $config);
            if ($fetched) {
                $this->applyVariantPriceStockMap($product, [$vAsin => $fetched], $config, true);
            }

            $variant->refresh();
            $optVals = $titleResolver->extractVariantOptionValues($variant);
            $resolved = $titleResolver->resolve(
                $variant->title ?: null,
                (string) ($product->name ?? ''),
                $optVals,
                $siblingDims
            );
            $dirty = false;
            if ($resolved['title'] !== '' && $resolved['title'] !== (string) ($variant->title ?? '')) {
                $variant->title = Str::limit($resolved['title'], 500, '');
                $dirty = true;
            }
            if (trim((string) ($variant->image ?? '')) === '') {
                $fallbackImg = $product->images->first()?->image_path;
                if (!empty($fallbackImg)) {
                    $variant->image = $fallbackImg;
                    $dirty = true;
                }
            }
            if ($dirty) {
                $variant->save();
            }

            $product->refresh();
            $hasIssues = trim((string) ($variant->title ?? '')) === '' || trim((string) ($variant->image ?? '')) === '';

            return [
                'status' => $hasIssues ? 'partial' : 'success',
                'product_id' => $product->id,
                'variant_id' => $variant->id,
                'asin' => $vAsin,
                'name' => $product->name,
                'new_price' => (float) $product->price,
                'new_stock' => (int) $product->stock_quantity,
                'variant_results' => [[
                    'variant_id' => $variant->id,
                    'asin' => $vAsin,
                    'sku' => $variant->sku,
                    'label' => $variant->combination_label,
                    'title' => $variant->title,
                    'has_image' => trim((string) ($variant->image ?? '')) !== '',
                    'price' => (float) $variant->price,
                    'stock' => (int) ($variant->available_quantity ?: $variant->stock),
                    'status' => $hasIssues ? 'failed' : 'success',
                    'issues' => $hasIssues ? ['blank_image_or_title'] : [],
                ]],
                'failed_variants' => $hasIssues ? [[
                    'variant_id' => $variant->id,
                    'asin' => $vAsin,
                    'label' => $variant->combination_label,
                    'issues' => ['blank_image_or_title'],
                ]] : [],
            ];
        } catch (\Throwable $e) {
            return [
                'status' => 'failed',
                'product_id' => $product->id,
                'variant_id' => $variant->id,
                'asin' => $vAsin,
                'name' => $product->name,
                'error' => $e->getMessage(),
                'retryable' => true,
            ];
        }
    }

    /**
     * Reconcile a single deferred variant during background continuation.
     * Uses live single-ASIN fetch when allowed and reachable, otherwise falls back cleanly
     * to stored snapshot/DB data without duplicating variants or altering intentional pricing.
     */
    public function syncSingleVariantFromJobOrSnapshot(
        Product $product,
        \App\Models\ProductVariant $variant,
        AmazonVariantTitleResolver $titleResolver,
        array $siblingDims,
        bool $snapshotOnly = false
    ): array {
        $config = $this->getConfig();
        $vAsin = strtoupper(trim((string) ($variant->amazon_asin ?: $product->amazon_asin)));

        $usedSnapshot = $snapshotOnly;
        if (!$snapshotOnly && $vAsin !== '') {
            try {
                $fetched = $this->fetchSingleVariantDataForAsin($vAsin, $config);
                if ($fetched) {
                    $this->applyVariantPriceStockMap($product, [$vAsin => $fetched], $config, true);
                    $variant->refresh();
                } else {
                    $usedSnapshot = true;
                }
            } catch (\Throwable $e) {
                $usedSnapshot = true;
            }
        }

        $optVals = $titleResolver->extractVariantOptionValues($variant);
        $resolved = $titleResolver->resolve(
            $variant->title ?: null,
            (string) ($product->name ?? ''),
            $optVals,
            $siblingDims
        );

        $dirty = false;
        if ($resolved['title'] !== '' && $resolved['title'] !== (string) ($variant->title ?? '')) {
            $variant->title = Str::limit($resolved['title'], 500, '');
            $dirty = true;
        }
        // Final safety net so title is never blank if parent product has a name
        if (trim((string) ($variant->title ?? '')) === '' && trim((string) ($product->name ?? '')) !== '') {
            $labelSuffix = trim((string) ($variant->combination_label ?? ''));
            $variant->title = Str::limit(
                $labelSuffix !== '' ? "{$product->name} - {$labelSuffix}" : (string) $product->name,
                500,
                ''
            );
            $dirty = true;
        }
        if (empty($variant->size) && str_contains((string) $variant->combination_label, ' / ')) {
            foreach (explode(' / ', (string) $variant->combination_label) as $seg) {
                $seg = trim($seg);
                if ($seg !== '' && preg_match('/\b(?:fl\s*oz|oz|ounces?|ml|liters?|size\s*\d+|newborn|preemie|small|medium|large|x-?large)\b|\d+\'\s*[x×]\s*\d+\'/i', $seg)) {
                    $variant->size = $seg;
                    $dirty = true;
                    break;
                }
            }
        }
        if (trim((string) ($variant->image ?? '')) === '') {
            $fallbackImg = $product->images->first()?->image_path;
            if (!empty($fallbackImg)) {
                $variant->image = $fallbackImg;
                $dirty = true;
            }
        }
        if ($dirty) {
            $variant->save();
        }

        $issues = [];
        if (trim((string) ($variant->title ?? '')) === '') {
            $issues[] = 'missing_title';
        }
        if (trim((string) ($variant->image ?? '')) === '') {
            $issues[] = 'blank_image';
        }

        return [
            'status' => empty($issues) ? 'success' : 'failed',
            'variant_id' => $variant->id,
            'asin' => $vAsin,
            'used_snapshot' => $usedSnapshot,
            'issues' => $issues,
            'reason' => empty($issues) ? null : implode(', ', $issues),
        ];
    }

    protected function hasCustomScraperApi(array $config): bool
    {
        $cfgUrl = trim((string) ($config['custom_scraper_api_url'] ?? ''));
        if ($cfgUrl !== '') {
            return true;
        }
        return trim(app(\Amazon\Services\AmazonCustomScraperService::class)->getBaseUrl()) !== '';
    }

    /**
     * Batch-fetch live price/stock for multiple variants via Custom Scraper API (fresh=true)
     * for fast, live background continuation without falling back to stale snapshots.
     */
    public function fetchLiveVariantBatchForAsins(array $asins, ?array $config = null, ?string &$errorOut = null): array
    {
        $config = $config ?? $this->getConfig();
        if (!$this->hasCustomScraperApi($config) || empty($asins)) {
            $errorOut = 'Custom Scraper API URL is not configured.';
            return [];
        }

        try {
            $map = $this->fetchBatchViaCustomScraperApi($asins, $config, true);
            if (!empty($map)) {
                $this->recordApiRequests(1);
            } else {
                $errorOut = 'Custom Scraper API returned empty price-stock results.';
            }
            return $map;
        } catch (\Throwable $e) {
            $errorOut = $e->getMessage();
            Log::warning('fetchLiveVariantBatchForAsins via custom_scraper_api failed: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Apply a pre-fetched live ASIN price/stock map to a product's variants (used by background jobs).
     */
    public function applyLiveVariantBatchMap(Product $product, array $asinDataMap, bool $markSyncedAt = false): array
    {
        return $this->applyVariantPriceStockMap($product, $asinDataMap, $this->getConfig(), $markSyncedAt);
    }

    protected function fetchSingleVariantDataForAsin(string $asin, array $config): ?array
    {
        $asin = strtoupper(trim($asin));
        if ($asin === '') {
            return null;
        }

        // Prefer self-hosted Custom Scraper API (live fresh=true) when configured — avoids Amazon CAPTCHAs on direct_http
        if ($this->hasCustomScraperApi($config)) {
            try {
                $batch = $this->fetchBatchViaCustomScraperApi([$asin], $config, true);
                if (!empty($batch[$asin])) {
                    $this->recordApiRequests(1);
                    return $batch[$asin];
                }
            } catch (\Throwable $e) {
                Log::warning("fetchSingleVariantDataForAsin custom_scraper_api failed for {$asin}: " . $e->getMessage());
            }
        }

        $url = "https://www.amazon.com/dp/{$asin}?th=1&psc=1";
        $data = $this->fetchViaDirectHttp($asin, $url, $config);
        if (!$data && $config['sync_provider'] !== 'direct_http') {
            $data = $this->fetchViaBrightDataLightweight($asin, $url, $config);
            if ($data) {
                $this->recordApiRequests(1);
            }
        }
        return $data ?: null;
    }

    /**
     * Sync a single Amazon product using the active provider.
     */
    protected function syncSingleProductWithProvider(Product $product, array $config, array $logMeta = []): array
    {
        $asin = strtoupper(trim((string) $product->amazon_asin));
        $provider = $config['sync_provider'];
        $url = !empty($product->amazon_url) ? (string) $product->amazon_url : "https://www.amazon.com/dp/{$asin}?th=1&psc=1";
        $apiCalls = 0;

        if (!in_array($provider, ['custom_scraper_api', 'brightdata_lightweight', 'brightdata_dataset', 'paapi', 'keepa', 'direct_http'], true)) {
            // A wrong setting is not the product's fault: no failure is counted for it.
            $error = "Unknown Amazon sync provider '{$provider}'. Choose one in the Amazon sync settings.";
            $this->logSyncError($product, $error, (string) $provider, $logMeta);

            return ['status' => 'failed', 'product_id' => $product->id, 'asin' => $asin, 'name' => $product->name, 'api_requests_made' => 0, 'error' => $error];
        }

        try {
            $data = null;

            if (in_array($provider, ['custom_scraper_api', 'paapi', 'keepa', 'brightdata_dataset'], true)) {
                @set_time_limit(600);
                $maxBatch = match ($provider) {
                    'custom_scraper_api' => 30,
                    'paapi' => 10,
                    'keepa' => 100,
                    'brightdata_dataset' => 25,
                    default => 10,
                };
                $asinsToFetch = [$asin];
                if ($config['sync_variant_stock'] && $product->variants->isNotEmpty()) {
                    $variantAsins = $product->variants->pluck('amazon_asin')
                        ->filter()
                        ->map(fn($a) => strtoupper(trim((string) $a)))
                        ->unique()
                        ->values()
                        ->toArray();
                    $asinsToFetch = array_values(array_unique(array_merge($asinsToFetch, $variantAsins)));
                }

                $batch = [];
                $lastChunkError = null;
                foreach (array_chunk($asinsToFetch, $maxBatch) as $chunk) {
                    $apiCalls++;
                    try {
                        $chunkRes = match ($provider) {
                            'custom_scraper_api' => $this->fetchBatchViaCustomScraperApi($chunk, $config, true),
                            'paapi' => $this->fetchBatchViaPaApi($chunk, $config),
                            'keepa' => $this->fetchBatchViaKeepa($chunk, $config),
                            'brightdata_dataset' => $this->fetchBatchViaBrightDataDataset($chunk, $config),
                        };
                        if (is_array($chunkRes)) {
                            $batch = array_merge($batch, $chunkRes);
                        }
                    } catch (Exception $chunkEx) {
                        $lastChunkError = $chunkEx;
                        Log::warning("Single-product batch sync chunk failed ({$provider}, ASIN {$asin}): " . $chunkEx->getMessage());
                    }
                }

                $data = $batch[$asin] ?? null;
                if (!$data && $lastChunkError) {
                    throw $lastChunkError;
                }

                if ($data && $config['sync_variant_stock'] && $product->variants->isNotEmpty()) {
                    $variantMap = [];
                    foreach ($product->variants as $v) {
                        $vAsin = strtoupper(trim((string) ($v->amazon_asin ?: $asin)));
                        if (isset($batch[$vAsin])) {
                            $variantMap[$vAsin] = $batch[$vAsin];
                        }
                    }
                    $data['variants'] = $variantMap;
                }
            } elseif ($provider === 'direct_http') {
                $data = $this->fetchViaDirectHttp($asin, $url, $config);
                $apiCalls = 0; // Free
            } else {
                // brightdata_lightweight (default)
                if ($config['direct_http_first']) {
                    $data = $this->fetchViaDirectHttp($asin, $url, $config);
                }
                if (!$data) {
                    $apiCalls = 1;
                    $data = $this->fetchViaBrightDataLightweight($asin, $url, $config);
                }
            }

            if (!$data) {
                throw new Exception("Unable to fetch price/stock for ASIN {$asin} via {$provider}.");
            }

            $res = $this->applyProductUpdate($product, $data, $config, $provider, $logMeta);
            $res['api_requests_made'] = $apiCalls;
            $this->clearAsinFailure($asin);
            return $res;
        } catch (Exception $e) {
            if (InventorySyncService::isDefinitiveSupplierRemoved($e->getMessage(), (int) $e->getCode() ?: null)) {
                $removed = app(InventorySyncService::class)->handleSupplierRemoved(
                    $product,
                    'amazon',
                    $asin,
                    $e->getMessage(),
                    ['_trigger' => $logMeta['trigger'] ?? 'cron']
                );
                $removed['asin'] = $asin;
                $removed['api_requests_made'] = $apiCalls;
                return $removed;
            }
            $this->logSyncError($product, $e->getMessage(), $provider, $logMeta);
            $this->recordAsinFailure($asin, $e->getMessage(), $config);

            return [
                'status' => 'failed',
                'product_id' => $product->id,
                'asin' => $asin,
                'name' => $product->name,
                'api_requests_made' => $apiCalls,
                'error' => $e->getMessage(),
            ];
        } finally {
            $this->recordApiRequests($apiCalls);
        }
    }

    /**
     * Paginated list of Amazon products for manual inspection & sync.
     */
    public function listAmazonProducts(array $filters = []): array
    {
        $perPage = min(100, max(5, (int) ($filters['per_page'] ?? 20)));
        $search = trim((string) ($filters['search'] ?? ''));
        $status = (string) ($filters['status'] ?? 'all');

        $query = Product::where('is_amazon_product', true)
            ->whereNotNull('amazon_asin')
            ->withCount('variants')
            ->with(['images' => function ($q) {
                $q->orderByDesc('is_primary')->orderBy('id');
            }]);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('amazon_asin', 'like', "%{$search}%")
                  ->orWhere('sku', 'like', "%{$search}%");
            });
        }

        if ($status === 'published' || $status === 'draft') {
            $query->where('status', $status);
        } elseif ($status === 'out_of_stock') {
            $query->where('stock_quantity', '<=', 0);
        }

        $paginated = $query->orderBy('amazon_synced_at', 'asc')
            ->orderByDesc('id')
            ->paginate($perPage);

        $pausedMap = SiteSetting::getValue('amazon_sync_paused_asins', []);
        if (!is_array($pausedMap)) {
            $pausedMap = [];
        }

        $items = $paginated->getCollection()->map(function (Product $p) use ($pausedMap) {
            $asin = strtoupper((string) $p->amazon_asin);
            $primaryImg = $p->images->first()?->image_path ?? null;

            $inferred = $this->inferExistingMarkup($p);

            return [
                'id' => $p->id,
                'name' => $p->name,
                'slug' => $p->slug,
                'asin' => $asin,
                'sku' => $p->sku,
                'amazon_url' => $p->amazon_url ?: "https://www.amazon.com/dp/{$asin}",
                'image' => $primaryImg,
                'price' => (float) $p->price,
                'cost_per_item' => (float) ($p->cost_per_item ?? 0),
                'sync_markup_type' => $p->sync_markup_type,
                'sync_markup_value' => $p->sync_markup_value !== null ? (float) $p->sync_markup_value : null,
                'effective_markup_type' => $inferred['type'],
                'effective_markup_value' => $inferred['value'],
                'is_markup_inferred' => $inferred['inferred'],
                'stock_quantity' => (int) ($p->stock_quantity ?? 0),
                'variants_count' => (int) ($p->variants_count ?? 0),
                'status' => $p->status,
                'amazon_synced_at' => SyncClock::toIsoUtc($p->amazon_synced_at),
                'synced_ago' => SyncClock::diffForHumansUtc($p->amazon_synced_at),
                'is_paused' => isset($pausedMap[$asin]),
            ];
        })->values();

        return [
            'data' => $items,
            'current_page' => $paginated->currentPage(),
            'last_page' => $paginated->lastPage(),
            'per_page' => $paginated->perPage(),
            'total' => $paginated->total(),
        ];
    }

    /**
     * Paginated Amazon sync history logs with what changed, when synced, how long ago, and store/Amazon links.
     */
    public function listSyncHistory(array $filters = []): array
    {
        $perPage = min(100, max(5, (int) ($filters['per_page'] ?? 20)));
        $search = trim((string) ($filters['search'] ?? ''));
        $status = (string) ($filters['status'] ?? 'all');
        $changesOnly = in_array((string) ($filters['changes_only'] ?? '0'), ['1', 'true'], true);

        $query = InventorySyncLog::where('supplier', 'amazon')
            ->with(['product:id,name,slug,amazon_asin,amazon_url'])
            ->latest('id');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('product_name', 'like', "%{$search}%")
                  ->orWhere('supplier_id', 'like', "%{$search}%");
            });
        }

        if ($status === 'success' || $status === 'error') {
            $query->where('status', $status);
        }

        if ($changesOnly) {
            $query->where('changes_detected', true);
        }

        $paginated = $query->paginate($perPage);

        $items = $paginated->getCollection()->map(function (InventorySyncLog $log) {
            $product = $log->product;
            $asin = strtoupper((string) ($log->supplier_id ?: ($product?->amazon_asin ?? '')));
            $details = is_array($log->details) ? $log->details : [];

            $oldPrice = $log->old_price !== null ? (float) $log->old_price : null;
            $newPrice = $log->new_price !== null ? (float) $log->new_price : null;
            $oldStock = $log->old_stock !== null ? (int) $log->old_stock : null;
            $newStock = $log->new_stock !== null ? (int) $log->new_stock : null;

            $priceChanged = ($oldPrice !== null && $newPrice !== null && abs($oldPrice - $newPrice) > 0.001);
            $stockChanged = ($oldStock !== null && $newStock !== null && $oldStock !== $newStock);
            $statusChanged = !empty($details['old_status']) && !empty($details['new_status']) && $details['old_status'] !== $details['new_status'];

            return [
                'id' => $log->id,
                'product_id' => $log->product_id,
                'product_name' => $log->product_name ?: ($product?->name ?? "Product #{$log->product_id}"),
                'product_slug' => $product?->slug,
                'asin' => $asin,
                'amazon_url' => $product?->amazon_url ?: ($asin ? "https://www.amazon.com/dp/{$asin}" : null),
                'status' => $log->status,
                'changes_detected' => (bool) $log->changes_detected,
                'price_changed' => $priceChanged,
                'stock_changed' => $stockChanged,
                'status_changed' => $statusChanged,
                'old_price' => $oldPrice,
                'new_price' => $newPrice,
                'old_stock' => $oldStock,
                'new_stock' => $newStock,
                'old_status' => $details['old_status'] ?? null,
                'new_status' => $details['new_status'] ?? null,
                'provider' => $details['provider'] ?? 'legacy',
                'supplier_cost' => isset($details['supplier_cost']) ? (float) $details['supplier_cost'] : null,
                'error_message' => $log->error_message,
                'synced_at' => $log->created_at?->toDateTimeString(),
                'synced_ago' => $log->created_at ? $log->created_at->diffForHumans() : null,
            ];
        })->values();

        return [
            'data' => $items,
            'current_page' => $paginated->currentPage(),
            'last_page' => $paginated->lastPage(),
            'per_page' => $paginated->perPage(),
            'total' => $paginated->total(),
        ];
    }

    /**
     * Get all matching Amazon product IDs for chunked "Sync All" from Admin UI.
     */
    public function getAllAmazonProductIds(string $status = 'all', string $search = ''): array
    {
        $query = Product::where('is_amazon_product', true)
            ->whereNotNull('amazon_asin');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('amazon_asin', 'like', "%{$search}%")
                  ->orWhere('sku', 'like', "%{$search}%");
            });
        }

        if ($status === 'published' || $status === 'draft') {
            $query->where('status', $status);
        } elseif ($status === 'out_of_stock') {
            $query->where('stock_quantity', '<=', 0);
        }

        return $query->orderBy('amazon_synced_at', 'asc')->pluck('id')->map(fn($id) => (int) $id)->toArray();
    }

    /**
     * Manually sync a specific list of Amazon product IDs using the active provider.
     */
    public function syncSpecificProducts(array $productIds): array
    {
        @set_time_limit(600);
        $config = $this->getConfig();
        $providers = $this->resolveDetailViewProviders($config);
        $primaryProvider = $this->hasCustomScraperApi($config)
            ? 'custom_scraper_api'
            : $providers['primary'];
        $ids = array_values(array_unique(array_map('intval', $productIds)));

        $products = Product::whereIn('id', $ids)
            ->where('is_amazon_product', true)
            ->whereNotNull('amazon_asin')
            ->with('variants')
            ->get();

        $summary = [
            'provider' => $primaryProvider,
            'total_checked' => 0,
            'successful' => 0,
            'failed' => 0,
            'api_requests_made' => 0,
            'stock_changes' => 0,
            'price_changes' => 0,
            'out_of_stock_detected' => 0,
            'unavailable_detected' => 0,
            'items' => [],
        ];

        if ($products->isEmpty()) {
            return $summary;
        }

        // Use the exact same Primary -> Secondary full product resync flow as Products -> Sync Now
        foreach ($products as $idx => $product) {
            if ($idx > 0) {
                $this->throttleAutoSyncGap();
            }

            $asin = strtoupper(trim((string) $product->amazon_asin));
            $oldPrice = (float) ($product->price ?? 0);
            $oldStock = (int) ($product->stock_quantity ?? 0);

            try {
                $res = $this->syncSingleManualProduct($product);
                $this->recordApiRequests(1);
                $summary['api_requests_made']++;
                $summary['total_checked']++;

                $isOk = (!empty($res['synced']) || in_array(($res['status'] ?? ''), ['success', 'partial', 'queued'], true))
                    && empty($res['fallback_mode'])
                    && ($res['source'] ?? '') !== 'stored_snapshot';

                if ($isOk) {
                    $summary['successful']++;
                    if (!empty($res['provider'])) {
                        $summary['provider'] = (string) $res['provider'];
                    }
                    $product->refresh();
                    $newPrice = (float) ($product->price ?? 0);
                    $newStock = (int) ($product->stock_quantity ?? 0);
                    if (abs($oldPrice - $newPrice) > 0.001) {
                        $summary['price_changes']++;
                    }
                    if ($oldStock !== $newStock) {
                        $summary['stock_changes']++;
                    }
                    if ($oldStock > 0 && $newStock <= 0) {
                        $summary['out_of_stock_detected']++;
                    }
                    $summary['items'][] = [
                        'product_id' => $product->id,
                        'asin' => $asin,
                        'status' => $res['status'] ?? 'success',
                        'old_price' => $oldPrice,
                        'new_price' => $newPrice,
                        'old_stock' => $oldStock,
                        'new_stock' => $newStock,
                    ];
                } else {
                    $err = (string) ($res['upstream_error'] ?? $res['message'] ?? $res['error'] ?? 'Live full resync failed');
                    $summary['failed']++;
                    $summary['items'][] = [
                        'product_id' => $product->id,
                        'asin' => $asin,
                        'status' => 'failed',
                        'error' => $err,
                    ];
                }
            } catch (\Throwable $e) {
                $summary['total_checked']++;
                $summary['failed']++;
                $summary['items'][] = [
                    'product_id' => $product->id,
                    'asin' => $asin,
                    'status' => 'failed',
                    'error' => $e->getMessage(),
                ];
            }
        }

        return $summary;
    }

    /**
     * Test any provider connection with a sample ASIN without modifying database products.
     */
    public function testProvider(string $provider, ?string $testAsin = null): array
    {
        $config = $this->getConfig();
        $config['sync_provider'] = $provider;

        $asin = strtoupper(trim((string) ($testAsin ?: Product::where('is_amazon_product', true)->whereNotNull('amazon_asin')->value('amazon_asin') ?: 'B09G9FPHY6')));
        $url = "https://www.amazon.com/dp/{$asin}?th=1&psc=1";
        $start = microtime(true);

        $data = match ($provider) {
            'custom_scraper_api' => ($this->fetchBatchViaCustomScraperApi([$asin], $config, true))[$asin] ?? null,
            'paapi' => ($this->fetchBatchViaPaApi([$asin], $config))[$asin] ?? null,
            'keepa' => ($this->fetchBatchViaKeepa([$asin], $config))[$asin] ?? null,
            'brightdata_dataset' => ($this->fetchBatchViaBrightDataDataset([$asin], $config))[$asin] ?? null,
            'direct_http' => $this->fetchViaDirectHttp($asin, $url, $config),
            default => $this->fetchViaBrightDataLightweight($asin, $url, $config),
        };

        $latencyMs = (int) round((microtime(true) - $start) * 1000);

        if (!$data) {
            throw new Exception("Provider '{$provider}' returned no price/stock data for ASIN {$asin}.");
        }

        $variantsMap = is_array($data['variants'] ?? null) ? $data['variants'] : [];
        $variantsInStock = count(array_filter($variantsMap, fn($v) => !empty($v['available'])));
        $variantsOutOfStock = count($variantsMap) - $variantsInStock;

        return [
            'provider' => $provider,
            'asin' => $asin,
            'latency_ms' => $latencyMs,
            'price' => $data['price'],
            'available' => $data['available'],
            'stock' => $data['stock'],
            'variants_detected' => count($variantsMap),
            'variants_in_stock' => $variantsInStock,
            'variants_out_of_stock' => $variantsOutOfStock,
        ];
    }

    // =========================================================================
    // PROVIDER IMPLEMENTATIONS
    // =========================================================================

    /**
     * Provider 1: BrightData Lightweight (EXACTLY 1 request per product, NO 40x variant enrichment, NO double format=json).
     */
    protected function fetchViaBrightDataLightweight(string $asin, string $url, array $config): ?array
    {
        $amazonSettings = SiteSetting::where('group', 'amazon')->pluck('value', 'key')->toArray();
        $apiKey = $amazonSettings['amazon_brightdata_api_key'] ?? config('amazon.brightdata_api_key', '');
        $zone = $amazonSettings['amazon_brightdata_zone'] ?? config('amazon.brightdata_zone', '');

        if (empty($apiKey) || empty($zone)) {
            throw new Exception('BrightData API key or zone is not configured in Amazon Scraper settings.');
        }

        $targetUrl = $this->buildUsAmazonUrl($asin, $url, $config);
        $html = '';

        $timeout = 35;
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $response = Http::withHeaders([
                    'Authorization' => 'Bearer ' . $apiKey,
                    'Content-Type' => 'application/json',
                ])->timeout($timeout)->post('https://api.brightdata.com/request', [
                    'zone' => $zone,
                    'url' => $targetUrl,
                    'country' => 'us',
                    'format' => 'raw',
                ]);
            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                // Timeout or dropped connection: retry once, with a shorter wait.
                if ($attempt >= 2) {
                    throw $e;
                }
                $timeout = 20;
                continue;
            }

            if ($response->status() === 404) {
                return ['price' => 0.0, 'available' => false, 'stock' => 0, 'supplier_removed' => true, 'explicitly_out_of_stock' => true];
            }

            $html = $response->body();
            if (!$response->successful() || empty($html)) {
                throw new Exception("BrightData returned HTTP {$response->status()} for {$asin}");
            }

            if (str_contains($html, 'Page Not Found') || str_contains($html, 'Looking for something?')) {
                return ['price' => 0.0, 'available' => false, 'stock' => 0, 'supplier_removed' => true, 'explicitly_out_of_stock' => true];
            }

            // If BrightData landed on an AmazonFresh/local-grocery metro IP without an Add-to-Cart button
            // and without an OLP offer, retry once to reach a standard nationwide US offer.
            $hasBuyBtn = str_contains($html, 'id="add-to-cart-button"') || str_contains($html, 'id="buy-now-button"');
            $hasOlpPrice = (bool) preg_match('/"olpMessage"\s*:\s*"[^"]*\$\d/', $html);
            $htmlLower = strtolower($html);
            $looksLocalGrocery = !$hasBuyBtn
                && !$hasOlpPrice
                && (str_contains($htmlLower, 'amazonfresh')
                    || str_contains($htmlLower, 'amazon fresh')
                    || str_contains($htmlLower, 'whole foods')
                    || str_contains($html, '"buyingOptionType":"ALM"'));

            if (!$looksLocalGrocery) {
                break;
            }
        }

        return $this->parseLightweightHtml($html, $config['default_stock']);
    }

    /**
     * Normalize any Amazon product URL to www.amazon.com (US) when force_us_location is enabled.
     */
    protected function buildUsAmazonUrl(string $asin, ?string $existingUrl, array $config): string
    {
        if (!empty($config['force_us_location'])) {
            return "https://www.amazon.com/dp/{$asin}?th=1&psc=1&language=en_US&currency=USD";
        }
        // A foreign page would give a price in another currency.
        $sameCurrency = AmazonMarketplace::currencyForUrl($existingUrl) === AmazonMarketplace::storeCurrency();

        return $sameCurrency ? $existingUrl : "https://www.amazon.com/dp/{$asin}?th=1&psc=1";
    }

    /**
     * Establish and cache a genuine US Delivery Location (ZIP 10001) Amazon cookie session
     * so Direct HTTP requests always see US Buybox prices & stock even from non-US servers.
     */
    protected function getUsSessionCookieHeader(string $zipCode = '10001', bool $forceRefresh = false): string
    {
        $zip = preg_replace('/[^\d]/', '', $zipCode) ?: '10001';
        $cacheKey = "amazon_smart_sync_us_cookie_{$zip}";

        if (!$forceRefresh) {
            $cached = Cache::get($cacheKey);
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
        }

        $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';
        $cookies = [
            'i18n-prefs' => 'USD',
            'lc-main' => 'en_US',
        ];

        try {
            // Step 1: Load amazon.com homepage to obtain initial session-id & anti-csrftoken
            $homeRes = Http::withHeaders([
                'User-Agent' => $ua,
                'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                'Accept-Language' => 'en-US,en;q=0.9',
                'Cookie' => 'i18n-prefs=USD; lc-main=en_US',
            ])->timeout(15)->get('https://www.amazon.com/?language=en_US&currency=USD');

            foreach ($homeRes->cookies() as $c) {
                $cookies[$c->getName()] = $c->getValue();
            }

            $csrfToken = '';
            $homeBody = $homeRes->body();
            if (preg_match('/"anti-csrftoken-a2z"\s*:\s*"([^"]+)"/', $homeBody, $m)) {
                $csrfToken = $m[1];
            } elseif (preg_match('/name="anti-csrftoken-a2z"\s+value="([^"]+)"/', $homeBody, $m)) {
                $csrfToken = $m[1];
            }

            // Step 2: Set Amazon delivery location to US ZIP code (e.g. 10001 New York)
            if ($csrfToken !== '') {
                $cookieStr = $this->formatCookieHeader($cookies);
                $addrRes = Http::withHeaders([
                    'User-Agent' => $ua,
                    'Accept' => 'text/html,*/*',
                    'Accept-Language' => 'en-US,en;q=0.9',
                    'Content-Type' => 'application/json',
                    'X-Requested-With' => 'XMLHttpRequest',
                    'anti-csrftoken-a2z' => $csrfToken,
                    'Origin' => 'https://www.amazon.com',
                    'Referer' => 'https://www.amazon.com/',
                    'Cookie' => $cookieStr,
                ])->timeout(15)->post('https://www.amazon.com/portal-migration/hz/glow/address-change?actionSource=glow', [
                    'locationType' => 'LOCATION_INPUT',
                    'zipCode' => $zip,
                    'storeContext' => 'generic',
                    'deviceType' => 'web',
                    'pageType' => 'Gateway',
                    'actionSource' => 'glow',
                ]);

                foreach ($addrRes->cookies() as $c) {
                    $cookies[$c->getName()] = $c->getValue();
                }
            }
        } catch (Exception $e) {
            Log::warning('Failed to initialize US Amazon ZIP session: ' . $e->getMessage());
        }

        $finalCookieHeader = $this->formatCookieHeader($cookies);
        Cache::put($cacheKey, $finalCookieHeader, now()->addHours(6));

        return $finalCookieHeader;
    }

    protected function formatCookieHeader(array $cookies): string
    {
        $parts = [];
        foreach ($cookies as $k => $v) {
            if ($k !== '' && $v !== '') {
                $parts[] = "{$k}={$v}";
            }
        }
        return implode('; ', $parts);
    }

    /**
     * Provider 2: Direct HTTP (100% Free, realistic desktop headers + cached US ZIP 10001 delivery session).
     */
    protected function fetchViaDirectHttp(string $asin, string $url, array $config): ?array
    {
        try {
            $targetUrl = $this->buildUsAmazonUrl($asin, $url, $config);
            $cookieHeader = !empty($config['force_us_location'])
                ? $this->getUsSessionCookieHeader((string) ($config['us_zip_code'] ?? '10001'))
                : 'i18n-prefs=USD; lc-main=en_US';

            $response = Http::withHeaders([
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
                'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                'Accept-Language' => 'en-US,en;q=0.9',
                'Cookie' => $cookieHeader,
            ])->timeout(15)->get($targetUrl);

            if ($response->status() === 404) {
                return ['price' => 0.0, 'available' => false, 'stock' => 0, 'supplier_removed' => true, 'explicitly_out_of_stock' => true];
            }

            $html = $response->body();
            if (!$response->successful() || empty($html) || str_contains($html, 'validateCaptcha') || str_contains($html, 'Robot Check')) {
                return null;
            }

            $parsed = $this->parseLightweightHtml($html, $config['default_stock']);

            // If Force US is ON and direct_http returned price=0 (e.g., Amazon served "Deliver to: Bangladesh" with empty apex_desktop),
            // do NOT pretend it succeeded — return null (so direct_http_first falls back to BrightData US) or throw a clear message.
            if (!empty($config['force_us_location']) && ($parsed['price'] ?? 0) <= 0 && empty($parsed['explicitly_out_of_stock'])) {
                $deliverTo = '';
                if (preg_match('/glow-ingress-line2[^>]*>(.*?)<\/span>/s', $html, $dm)) {
                    $deliverTo = trim(strip_tags($dm[1]));
                }
                $locNote = $deliverTo !== '' ? " (Amazon served 'Deliver to: {$deliverTo}')" : '';
                if (($config['sync_provider'] ?? '') === 'direct_http') {
                    throw new Exception(
                        "US Buybox price hidden by Amazon on Direct HTTP{$locNote}. Switch to BrightData Lightweight (US), PA-API 5.0, or Keepa API for accurate US prices."
                    );
                }
                return null; // Triggers BrightData US fallback when direct_http_first is enabled
            }

            return $parsed;
        } catch (Exception $e) {
            if (($config['sync_provider'] ?? '') === 'direct_http' && (
                str_contains($e->getMessage(), 'Geo-restricted')
                || str_contains($e->getMessage(), 'Could not verify')
                || str_contains($e->getMessage(), 'US Buybox price hidden')
            )) {
                throw $e;
            }
            return null;
        }
    }

    /**
     * Provider 3: Amazon PA-API 5.0 GetItems (FREE, batches up to 10 ASINs per call with AWS SigV4).
     */
    protected function fetchBatchViaPaApi(array $asins, array $config): array
    {
        $accessKey = trim($config['paapi_access_key']);
        $secretKey = trim($config['paapi_secret_key']);
        $partnerTag = trim($config['paapi_partner_tag']);
        $region = trim($config['paapi_region'] ?: 'us-east-1');
        $host = trim($config['paapi_host'] ?: 'webservices.amazon.com');

        if (empty($accessKey) || empty($secretKey) || empty($partnerTag)) {
            throw new Exception('Amazon PA-API 5.0 credentials (Access Key, Secret Key, Partner Tag) are required.');
        }

        $uriPath = '/paapi5/getitems';
        $service = 'ProductAdvertisingAPI';
        $target = 'com.amazon.paapi5.v1.ProductAdvertisingAPIv1.GetItems';

        $payload = json_encode([
            'ItemIds' => array_slice(array_values(array_map('strtoupper', $asins)), 0, 10),
            'PartnerTag' => $partnerTag,
            'PartnerType' => 'Associates',
            'Resources' => [
                'Offers.Listings.Price',
                'Offers.Listings.Availability.Type',
                'Offers.Listings.Availability.Message',
            ],
        ]);

        $amzDate = gmdate('Ymd\THis\Z');
        $dateStamp = gmdate('Ymd');
        $contentEncoding = 'amz-1.0';
        $contentType = 'application/json; charset=utf-8';

        $canonicalHeaders =
            "content-encoding:{$contentEncoding}\n"
            . "content-type:{$contentType}\n"
            . "host:{$host}\n"
            . "x-amz-date:{$amzDate}\n"
            . "x-amz-target:{$target}\n";
        $signedHeaders = 'content-encoding;content-type;host;x-amz-date;x-amz-target';
        $payloadHash = hash('sha256', $payload);

        $canonicalRequest = "POST\n{$uriPath}\n\n{$canonicalHeaders}\n{$signedHeaders}\n{$payloadHash}";
        $algorithm = 'AWS4-HMAC-SHA256';
        $credentialScope = "{$dateStamp}/{$region}/{$service}/aws4_request";
        $stringToSign = "{$algorithm}\n{$amzDate}\n{$credentialScope}\n" . hash('sha256', $canonicalRequest);

        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $secretKey, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', $service, $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        $authHeader = "{$algorithm} Credential={$accessKey}/{$credentialScope}, SignedHeaders={$signedHeaders}, Signature={$signature}";

        $response = Http::withHeaders([
            'Content-Encoding' => $contentEncoding,
            'Content-Type' => $contentType,
            'Host' => $host,
            'X-Amz-Date' => $amzDate,
            'X-Amz-Target' => $target,
            'Authorization' => $authHeader,
        ])->timeout(25)->withBody($payload, $contentType)->post("https://{$host}{$uriPath}");

        if (!$response->successful()) {
            throw new Exception("PA-API 5.0 HTTP {$response->status()}: " . substr($response->body(), 0, 250));
        }

        $json = $response->json();
        $results = [];

        foreach ($json['ItemsResult']['Items'] ?? [] as $item) {
            $asin = strtoupper((string) ($item['ASIN'] ?? ''));
            if (!$asin) {
                continue;
            }
            $listing = $item['Offers']['Listings'][0] ?? null;
            $price = (float) ($listing['Price']['Amount'] ?? 0.0);
            $availType = strtolower((string) ($listing['Availability']['Type'] ?? ''));
            $availMsg = strtolower((string) ($listing['Availability']['Message'] ?? ''));

            $available = $price > 0 && ($availType === 'now' || str_contains($availMsg, 'in stock'));
            $stock = $available ? $config['default_stock'] : 0;
            if ($available && preg_match('/only\s+(\d+)\s+left/i', $availMsg, $m)) {
                $stock = max(1, (int) $m[1]);
            }

            $results[$asin] = [
                'price' => $price,
                'available' => $available,
                'stock' => $stock,
            ];
        }

        return $results;
    }

    /**
     * Provider 4: Keepa API (Batches up to 100 ASINs in a single request).
     */
    protected function fetchBatchViaKeepa(array $asins, array $config): array
    {
        $apiKey = trim($config['keepa_api_key']);
        $domain = (int) ($config['keepa_domain'] ?: 1);

        if (empty($apiKey)) {
            throw new Exception('Keepa API Key is required.');
        }

        $response = Http::timeout(30)->get('https://api.keepa.com/product', [
            'key' => $apiKey,
            'domain' => $domain,
            'asin' => implode(',', array_slice($asins, 0, 100)),
            'stats' => 1,
            'buybox' => 1,
        ]);

        if (!$response->successful()) {
            throw new Exception("Keepa API HTTP {$response->status()}: " . substr($response->body(), 0, 250));
        }

        $json = $response->json();
        $results = [];

        foreach ($json['products'] ?? [] as $p) {
            $asin = strtoupper((string) ($p['asin'] ?? ''));
            if (!$asin) {
                continue;
            }

            // Keepa stats.current: index 18 = Buy Box, 0 = Amazon, 1 = New (values in cents, -1 = out of stock)
            $current = $p['stats']['current'] ?? [];
            $rawCents = -1;
            foreach ([18, 0, 1] as $idx) {
                if (isset($current[$idx]) && (int) $current[$idx] > 0) {
                    $rawCents = (int) $current[$idx];
                    break;
                }
            }

            $price = $rawCents > 0 ? round($rawCents / 100, 2) : 0.0;
            $available = $price > 0;

            $results[$asin] = [
                'price' => $price,
                'available' => $available,
                'stock' => $available ? $config['default_stock'] : 0,
                'title' => !empty($p['title']) ? trim((string) $p['title']) : null,
            ];
        }

        return $results;
    }

    /**
     * Provider 5: BrightData Web Scraper API (Amazon Products Dataset Batch).
     */
    protected function fetchBatchViaBrightDataDataset(array $asins, array $config): array
    {
        $amazonSettings = SiteSetting::where('group', 'amazon')->pluck('value', 'key')->toArray();
        $apiKey = $amazonSettings['amazon_brightdata_api_key'] ?? config('amazon.brightdata_api_key', '');
        $datasetId = trim($config['brightdata_dataset_id'] ?: 'gd_l7q7dkf244hwjntr0');

        if (empty($apiKey) || empty($datasetId)) {
            throw new Exception('BrightData API Key and Dataset ID are required.');
        }

        $payload = array_map(fn($asin) => [
            'url' => "https://www.amazon.com/dp/{$asin}",
            'zipcode' => (string) ($config['us_zip_code'] ?? '10001'),
        ], $asins);

        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . $apiKey,
            'Content-Type' => 'application/json',
        ])->timeout(90)->post("https://api.brightdata.com/datasets/v3/scrape?dataset_id={$datasetId}&format=json", $payload);

        $records = [];
        if ($response->status() === 202) {
            $bodyJson = $response->json();
            $snapshotId = trim((string) ($bodyJson['snapshot_id'] ?? ''));
            if ($snapshotId === '') {
                throw new Exception('BrightData Dataset API returned HTTP 202 without snapshot_id.');
            }

            $progressUrl = 'https://api.brightdata.com/datasets/v3/progress/' . urlencode($snapshotId);
            $snapshotUrl = 'https://api.brightdata.com/datasets/v3/snapshot/' . urlencode($snapshotId) . '?format=json';

            for ($attempt = 1; $attempt <= 60; $attempt++) {
                sleep(3);
                $progRes = Http::withHeaders([
                    'Authorization' => 'Bearer ' . $apiKey,
                ])->timeout(20)->get($progressUrl);

                if (!$progRes->successful()) {
                    continue;
                }

                $state = strtolower((string) (($progRes->json())['status'] ?? ''));
                if ($state === 'ready') {
                    $snapRes = Http::withHeaders([
                        'Authorization' => 'Bearer ' . $apiKey,
                    ])->timeout(60)->get($snapshotUrl);

                    if (!$snapRes->successful()) {
                        throw new Exception("BrightData snapshot download HTTP {$snapRes->status()} for {$snapshotId}");
                    }
                    $records = $this->decodeBrightDataDatasetBody($snapRes->body());
                    break;
                }
                if (in_array($state, ['failed', 'cancelled', 'error'], true)) {
                    throw new Exception("BrightData snapshot {$snapshotId} failed with status: {$state}");
                }
            }
        } elseif ($response->successful()) {
            $records = $this->decodeBrightDataDatasetBody($response->body());
        } else {
            throw new Exception("BrightData Dataset API HTTP {$response->status()}: " . substr($response->body(), 0, 250));
        }

        if (!is_array($records) || empty($records)) {
            return [];
        }

        $results = [];
        foreach ($records as $rec) {
            if (!is_array($rec)) {
                continue;
            }
            $asin = strtoupper((string) ($rec['asin'] ?? ''));
            if (!$asin && !empty($rec['url']) && preg_match('/(B0[0-9A-Z]{8})/i', $rec['url'], $m)) {
                $asin = strtoupper($m[1]);
            }
            if (!$asin) {
                continue;
            }

            $price = (float) ($rec['final_price'] ?? $rec['price'] ?? $rec['initial_price'] ?? 0.0);
            $availText = strtolower((string) ($rec['availability'] ?? ''));
            $available = $price > 0 && !str_contains($availText, 'unavailable') && !str_contains($availText, 'out of stock');

            $results[$asin] = [
                'price' => $price,
                'available' => $available,
                'stock' => $available ? $config['default_stock'] : 0,
                'title' => !empty($rec['title']) ? trim((string) $rec['title']) : null,
            ];
        }

        return $results;
    }

    /**
     * Decode JSON array or NDJSON body returned by BrightData Dataset API.
     */
    protected function decodeBrightDataDatasetBody(string $body): array
    {
        $trimmed = trim($body);
        if ($trimmed === '') {
            return [];
        }
        $decoded = json_decode($trimmed, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            if (array_is_list($decoded)) {
                return $decoded;
            }
            if (isset($decoded['data']) && is_array($decoded['data'])) {
                return $decoded['data'];
            }
            return [$decoded];
        }
        $records = [];
        foreach (preg_split('/\r\n|\r|\n/', $trimmed) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $row = json_decode($line, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($row)) {
                $records[] = $row;
            }
        }
        return $records;
    }

    // =========================================================================
    // LIGHTWEIGHT HTML PARSER & DB UPDATER
    // =========================================================================

    /**
     * Ultra-fast price & availability parser scoped STRICTLY to the main product buybox/corePrice
     * (never accidentally picks prices from Sponsored or Similar Items carousels).
     */
    protected function parseLightweightHtml(string $html, int $defaultStock): array
    {
        libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        @$dom->loadHTML(mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8'));
        $xpath = new DOMXPath($dom);
        libxml_clear_errors();

        // Helper to read visible text excluding <script> and <style> blocks
        $extractVisible = function (string $query) use ($xpath): string {
            $nodes = $xpath->query($query);
            $parts = [];
            foreach ($nodes as $node) {
                $tNodes = $xpath->query('.//text()[not(ancestor::script) and not(ancestor::style)]', $node);
                $buf = '';
                foreach ($tNodes as $tn) {
                    $buf .= ' ' . $tn->nodeValue;
                }
                $clean = trim(preg_replace('/\s+/', ' ', $buf));
                if ($clean !== '') {
                    $parts[] = $clean;
                }
            }
            return implode(' ', $parts);
        };

        $hasBuyButton = $xpath->query('//input[@id="add-to-cart-button"] | //input[@id="buy-now-button"]')->length > 0;
        $buyboxOnlyText = strtolower($extractVisible('//div[@id="buybox"]'));
        $hasOlpMsg = (bool) preg_match('/"olpMessage"\s*:\s*"[^"]*\$\d/', $html);
        $isLocalPickupOnly = !$hasBuyButton
            && !$hasOlpMsg
            && (str_contains($buyboxOnlyText, 'amazonfresh')
                || str_contains($buyboxOnlyText, 'amazon fresh')
                || str_contains($buyboxOnlyText, 'whole foods')
                || str_contains($buyboxOnlyText, 'free grocery delivery')
                || str_contains($html, '"buyingOptionType":"ALM"'));

        // 1. Strictly extract price ONLY from the main product's corePrice / buybox containers (ordered priority)
        $price = 0.0;
        if (!$isLocalPickupOnly) {
            $extractNodePrice = function (\DOMNode $node) use ($xpath): float {
                $offNodes = $xpath->query('.//span[contains(@class, "a-offscreen")]', $node);
                foreach ($offNodes as $off) {
                    if (preg_match('/(?:US\$|CA\$|AU\$|USD|EUR|GBP|CAD|AUD|[$£€¥￥₹₩])\s*([\d,]+\.\d{2})/iu', (string) $off->nodeValue, $m)) {
                        $val = (float) str_replace(',', '', $m[1]);
                        if ($val > 0) {
                            return $val;
                        }
                    }
                }
                $wholeNodes = $xpath->query('.//span[contains(@class, "a-price-whole")]', $node);
                if ($wholeNodes->length > 0) {
                    $fracNodes = $xpath->query('.//span[contains(@class, "a-price-fraction")]', $node);
                    $whole = preg_replace('/[^\d]/', '', (string) $wholeNodes->item(0)->textContent);
                    $frac = $fracNodes->length > 0 ? preg_replace('/[^\d]/', '', (string) $fracNodes->item(0)->textContent) : '00';
                    if ($whole !== '') {
                        $val = (float) "{$whole}.{$frac}";
                        if ($val > 0) {
                            return round($val, 2);
                        }
                    }
                }
                return 0.0;
            };

            $orderedPriceNodeQueries = [
                '//div[@id="corePriceDisplay_desktop_feature_div"]//span[contains(@class, "priceToPay")]',
                '//div[@id="corePrice_feature_div"]//span[contains(@class, "priceToPay")]',
                '//div[@id="apex_desktop"]//span[contains(@class, "priceToPay")]',
                '//div[@id="corePriceDisplay_desktop_feature_div"]//span[contains(@class, "a-price") and not(contains(@class, "a-text-price")) and not(ancestor-or-self::*[contains(@class, "basisPrice") or contains(@class, "pricePerUnit") or contains(@class, "a-text-strike")])]',
                '//div[@id="corePrice_feature_div"]//span[contains(@class, "a-price") and not(contains(@class, "a-text-price")) and not(ancestor-or-self::*[contains(@class, "basisPrice") or contains(@class, "pricePerUnit") or contains(@class, "a-text-strike")])]',
                '//div[@id="apex_desktop"]//span[contains(@class, "a-price") and not(contains(@class, "a-text-price")) and not(ancestor-or-self::*[contains(@class, "basisPrice") or contains(@class, "pricePerUnit") or contains(@class, "a-text-strike")])]',
            ];

            foreach ($orderedPriceNodeQueries as $pQuery) {
                $nodes = $xpath->query($pQuery);
                foreach ($nodes as $pNode) {
                    $val = $extractNodePrice($pNode);
                    if ($val > 0) {
                        $price = $val;
                        break 2;
                    }
                }
            }

            if ($price <= 0) {
                $directQueries = [
                    '//div[@id="buybox"]//span[@id="price_inside_buybox"]',
                    '//span[@id="priceblock_ourprice"]',
                    '//span[@id="priceblock_dealprice"]',
                ];
                foreach ($directQueries as $dQuery) {
                    $nodes = $xpath->query($dQuery);
                    foreach ($nodes as $dNode) {
                        if (preg_match('/(?:US\$|CA\$|AU\$|USD|EUR|GBP|CAD|AUD|[$£€¥￥₹₩])\s*([\d,]+\.\d{2})/iu', trim((string) $dNode->nodeValue), $m)) {
                            $val = (float) str_replace(',', '', $m[1]);
                            if ($val > 0) {
                                $price = $val;
                                break 2;
                            }
                        }
                    }
                }
            }

            if ($price <= 0) {
                foreach ([
                    '//input[@id="twister-plus-price-data-price"]/@value',
                    '//input[@id="attach-base-product-price"]/@value',
                ] as $inQuery) {
                    $inNodes = $xpath->query($inQuery);
                    if ($inNodes->length > 0) {
                        $rawIn = trim((string) $inNodes->item(0)->nodeValue);
                        if (preg_match('/^\d+(?:\.\d{1,2})?$/', $rawIn)) {
                            $val = round((float) $rawIn, 2);
                            if ($val > 0) {
                                $price = $val;
                                break;
                            }
                        }
                    }
                }
            }
        }

        // 2. Check for Geo-restriction ("cannot be shipped to your selected delivery location")
        $buyboxText = $extractVisible(
            '//div[@id="outOfStock"] | //div[@id="deliveryBlockMessage"] | //div[@id="mir-layout-DELIVERY_BLOCK"] | //div[@id="rightCol"] | //div[@id="availability"] | //div[@id="availabilityInsideBuyBox_feature_div"]'
        );
        $buyboxLower = strtolower(trim($buyboxText));

        if ($price <= 0 && str_contains($buyboxLower, 'cannot be shipped to your selected delivery location')) {
            throw new Exception(
                'Geo-restricted by Amazon ("cannot be shipped to your selected delivery location"). Your server IP is outside the US—use BrightData US, PA-API 5.0, or Keepa API for accurate US buybox prices.'
            );
        }

        // 3. Availability & Stock detection scoped to availability/outOfStock nodes (excluding scripts)
        $availText = $extractVisible('//div[@id="availability"] | //div[@id="availabilityInsideBuyBox_feature_div"] | //div[@id="outOfStock"]');
        $availLower = strtolower(trim($availText));

        $hasBuyingOptions = $xpath->query('//a[contains(@id, "buybox-see-all-buying-choices")] | //span[@id="buybox-see-all-buying-choices"]')->length > 0
            || str_contains($buyboxLower, 'see all buying options');

        $explicitlyOutOfStock = false;
        $available = ($price > 0 && $hasBuyButton) || $hasBuyingOptions;
        $stock = $available ? $defaultStock : 0;

        if ($availLower !== '') {
            if (preg_match('/currently unavailable|out of stock|temporarily out of stock|we don\'t know when or if this item will be back/', $availLower)) {
                $explicitlyOutOfStock = true;
                $available = false;
                $stock = 0;
            } elseif (preg_match('/only\s+(\d+)\s+left\s+in\s+stock/', $availLower, $m)) {
                $available = true;
                $stock = max(1, (int) $m[1]);
            } elseif (str_contains($availLower, 'in stock')) {
                $available = true;
                $stock = $defaultStock;
            }
        }

        // Extract per-variant availability & price from the SAME single HTML page (0 extra API calls!)
        $variants = [];
        $selectedAsin = null;
        $isMultiDimension = false;

        // Strategy A: twister-sort-filter-data JSON (including "options from $XX.XX" olpMessage!)
        if (preg_match('/<script[^>]*data-a-state=["\'][^>]*twister-sort-filter-data[^>]*["\'][^>]*>(.*?)<\/script>/s', $html, $tm)) {
            $tJson = json_decode(html_entity_decode($tm[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
            if (!empty($tJson['sortedDimValuesForAllDims']) && is_array($tJson['sortedDimValuesForAllDims'])) {
                $dimCount = count(array_filter(
                    $tJson['sortedDimValuesForAllDims'],
                    fn($dimItems) => is_array($dimItems) && count($dimItems) > 0
                ));
                $isMultiDimension = $dimCount > 1;

                foreach ($tJson['sortedDimValuesForAllDims'] as $items) {
                    if (!is_array($items)) {
                        continue;
                    }
                    foreach ($items as $item) {
                        $vAsin = strtoupper(trim((string) ($item['defaultAsin'] ?? '')));
                        if (strlen($vAsin) !== 10) {
                            continue;
                        }
                        $state = strtoupper((string) ($item['dimensionValueState'] ?? ''));
                        $isSelected = ($state === 'SELECTED');
                        if ($isSelected && $selectedAsin === null) {
                            $selectedAsin = $vAsin;
                        }
                        $vAvail = $isSelected ? $available : ($state !== 'UNAVAILABLE');
                        $vPrice = $isSelected && $price > 0 ? $price : null;
                        foreach ($item['slots'] ?? [] as $slot) {
                            $dd = $slot['displayData'] ?? [];
                            if ($vPrice === null && !empty($dd['priceWithoutCurrencySymbol'])) {
                                $pVal = (float) str_replace(',', '', (string) $dd['priceWithoutCurrencySymbol']);
                                if ($pVal > 0) {
                                    $vPrice = $pVal;
                                }
                            }
                            if (!empty($dd['olpMessage']) && preg_match('/\$([\d,]+\.\d{2})/', (string) $dd['olpMessage'], $om)) {
                                $pVal = (float) str_replace(',', '', $om[1]);
                                if ($pVal > 0) {
                                    if (!($isSelected && $explicitlyOutOfStock)) {
                                        $vAvail = true;
                                    }
                                    if ($vPrice === null) {
                                        $vPrice = $pVal;
                                    }
                                }
                            }
                        }

                        // On multi-dimension pages (e.g. Size x Unit Count), Amazon marks cross-dimension
                        // options as UNAVAILABLE relative to the active selection, NOT globally out of stock.
                        if ($isMultiDimension && !$isSelected && !$vAvail) {
                            if ($vPrice !== null && !isset($variants[$vAsin])) {
                                $variants[$vAsin] = [
                                    'preserve_stock' => true,
                                    'available' => true,
                                    'stock' => $defaultStock,
                                    'price' => $vPrice,
                                ];
                            }
                            continue;
                        }

                        // Never let an UNAVAILABLE entry overwrite an already-available entry
                        if (isset($variants[$vAsin]) && !empty($variants[$vAsin]['available']) && empty($variants[$vAsin]['preserve_stock']) && !$vAvail) {
                            continue;
                        }

                        $variants[$vAsin] = [
                            'available' => $vAvail,
                            'stock' => $vAvail ? ($isSelected && $stock > 0 ? $stock : $defaultStock) : 0,
                            'price' => $vPrice,
                        ];
                    }
                }
            }
        }

        // Fallback: if main Buy Box price was 0 (e.g. Temporarily out of stock or suppressed Buy Box),
        // promote the selected variant's twister-slot price WITHOUT flipping explicitlyOutOfStock to available=true.
        if ($price <= 0 && $selectedAsin !== null && !empty($variants[$selectedAsin]['price']) && (float) $variants[$selectedAsin]['price'] > 0) {
            $price = (float) $variants[$selectedAsin]['price'];
            if (!$explicitlyOutOfStock && !empty($variants[$selectedAsin]['available'])) {
                $available = true;
                $stock = (int) ($variants[$selectedAsin]['stock'] ?? $defaultStock) ?: $defaultStock;
            }
        }
        // Also check rendered twister swatch DOM price for the active selected swatch when twister-sort-filter-data omits it
        if ($price <= 0) {
            $swatchExpr = $selectedAsin
                ? '//li[contains(@class, "swatchSelect") or @data-csa-c-item-id="' . $selectedAsin . '" or @data-defaultasin="' . $selectedAsin . '"]'
                : '//li[contains(@class, "swatchSelect")]';
            $swatchPriceNodes = $xpath->query(
                $swatchExpr . '//span[contains(@class, "a-price") or contains(@class, "a-color-price") or contains(@id, "price")]'
            );
            foreach ($swatchPriceNodes as $sNode) {
                $sText = trim((string) $sNode->nodeValue);
                if (preg_match('/\$([\d,]+\.\d{2})/', $sText, $sm)) {
                    $sp = (float) str_replace(',', '', $sm[1]);
                    if ($sp > 0) {
                        $price = $sp;
                        break;
                    }
                }
            }
        }
        if ($price <= 0) {
            $olpNodes = $xpath->query(
                '//div[@id="olp_feature_div"]//span[contains(@class, "a-color-price") or contains(@class, "a-offscreen")]'
                . ' | //div[@id="olpLinkWidget_feature_div"]//span[contains(@class, "a-color-price") or contains(@class, "a-offscreen")]'
                . ' | //div[@id="unqualifiedBuyBox"]//span[contains(@class, "a-color-price") or contains(@class, "a-offscreen")]'
            );
            foreach ($olpNodes as $oNode) {
                if (preg_match('/(?:[$£€¥￥₹₩]|US\$|USD|EUR|GBP|CAD|AUD)\s*([\d,]+\.\d{2})/iu', (string) $oNode->textContent, $om)) {
                    $val = (float) str_replace(',', '', $om[1]);
                    if ($val > 0) {
                        $price = $val;
                        if ($hasBuyingOptions && !$explicitlyOutOfStock) {
                            $available = true;
                            $stock = $defaultStock;
                        }
                        break;
                    }
                }
            }
        }

        // Strategy B: DOM swatch <li> nodes with data-asin / data-defaultasin
        if (!$isMultiDimension) {
            $dimContainers = $xpath->query('//div[contains(@id, "inline-twister-row")] | //div[starts-with(@id, "variation_")]');
            if ($dimContainers->length > 1) {
                $isMultiDimension = true;
            }
        }

        $swatchNodes = $xpath->query(
            '//div[contains(@id, "inline-twister-row")]//li[@data-asin or @data-csa-c-item-id]'
            . ' | //div[contains(@id, "variation_")]//li[@data-asin or @data-defaultasin]'
            . ' | //div[@id="twister"]//li[@data-asin or @data-defaultasin]'
        );
        foreach ($swatchNodes as $node) {
            $vAsin = strtoupper(trim((string) (
                $node->getAttribute('data-asin')
                ?: $node->getAttribute('data-csa-c-item-id')
                ?: $node->getAttribute('data-defaultasin')
            )));
            if (strlen($vAsin) !== 10 || isset($variants[$vAsin])) {
                continue;
            }
            $liClass = strtolower((string) $node->getAttribute('class'));
            $vAvail = !str_contains($liClass, 'unavailable');
            if ($isMultiDimension && !$vAvail) {
                continue;
            }
            $vPrice = null;
            $pNodes = $xpath->query('.//span[contains(@class, "a-price")]/span[contains(@class, "a-offscreen")] | .//span[contains(@class, "a-color-price")]', $node);
            if ($pNodes->length > 0 && preg_match('/(?:[$£€¥￥₹₩]|US\$|USD|EUR|GBP|CAD|AUD)\s*([\d,]+\.\d{2})/iu', (string) $pNodes->item(0)->textContent, $pm)) {
                $vPrice = (float) str_replace(',', '', $pm[1]);
            } elseif (preg_match('/from\s+(?:[$£€¥￥₹₩]|US\$|USD|EUR|GBP|CAD|AUD)\s*([\d,]+\.\d{2})/iu', (string) $node->textContent, $om)) {
                $vPrice = (float) str_replace(',', '', $om[1]);
                $vAvail = true;
            }
            $variants[$vAsin] = [
                'available' => $vAvail,
                'stock' => $vAvail ? $defaultStock : 0,
                'price' => $vPrice,
            ];
        }

        // Safety guard: NEVER falsely zero out stock if Amazon did NOT explicitly say Out of Stock / Unavailable
        $hasAnyAvailableVariant = !empty(array_filter($variants, fn($v) => !empty($v['available'])));
        if (!$explicitlyOutOfStock && !$available && !$hasAnyAvailableVariant && $price <= 0) {
            throw new Exception(
                'Could not verify live Buybox price/stock (possible geo-restriction or anti-bot page) — preserved existing stock & price.'
            );
        }

        $pageTitle = null;
        $titleNodes = $xpath->query('//span[@id="productTitle"] | //h1[@id="title"]');
        if ($titleNodes && $titleNodes->length > 0) {
            $parsedTitle = trim(preg_replace('/\s+/', ' ', (string) $titleNodes->item(0)->textContent));
            if ($parsedTitle !== '') {
                $pageTitle = $parsedTitle;
            }
        }

        return [
            'price' => $price,
            'available' => $available,
            'stock' => $stock,
            'title' => $pageTitle,
            'explicitly_out_of_stock' => $explicitlyOutOfStock,
            'is_multi_dimension' => $isMultiDimension,
            'selected_asin' => $selectedAsin,
            'variants' => $variants,
        ];
    }

    /**
     * Save per-product markup override (percentage / fixed / null=auto) without touching legacy import code.
     */
    public function updateProductMarkup(int $productId, ?string $markupType, ?float $markupValue): array
    {
        $product = Product::where('id', $productId)->where('is_amazon_product', true)->firstOrFail();

        if (empty($markupType) || $markupType === 'auto') {
            // "Auto" keeps the markup the product has now. With options the next sync works it out from one and the same option.
            $product->sync_markup_type = null;
            $product->sync_markup_value = null;
            if ($product->variants()->count() === 0) {
                SyncPriceRule::start($product)->finish();
            }
        } else {
            $product->sync_markup_type = $markupType; // 'percentage' | 'fixed'
            $product->sync_markup_value = (float) ($markupValue ?? 0);
        }
        $product->save();

        return [
            'id' => $product->id,
            'sync_markup_type' => $product->sync_markup_type,
            'sync_markup_value' => $product->sync_markup_value !== null ? (float) $product->sync_markup_value : null,
        ];
    }

    /**
     * Resolve saved or inferred markup for a product from its existing price & cost_per_item.
     */
    protected function inferExistingMarkup(Product $product, ?float $fallbackPercent = null): array
    {
        if (!empty($product->sync_markup_type) && $product->sync_markup_value !== null) {
            return [
                'type' => (string) $product->sync_markup_type,
                'value' => round((float) $product->sync_markup_value, 2),
                'inferred' => false,
            ];
        }

        $price = (float) ($product->price ?? 0);
        $cost = (float) ($product->cost_per_item ?? 0);

        if ($cost > 0 && $price > 0) {
            [$type, $value] = SyncPriceRule::markupBetween($cost, $price);

            return ['type' => $type, 'value' => $value, 'inferred' => true];
        }

        // Never invent a default 20% markup during sync when markup/cost metadata is missing.
        return ['type' => 'percentage', 'value' => 0.0, 'inferred' => true];
    }

    /** With a markup mode that never changes prices there is no markup to work out. */
    private function startPriceRule(Product $product, array $asinData, float $ownCost, array $config): SyncPriceRule
    {
        return SyncPriceRule::startForAmazon(
            $product,
            array_map(fn ($info) => (float) ($info['price'] ?? 0), $asinData),
            $ownCost,
            ($config['markup_mode'] ?? 'product_field_or_preserve') !== 'cost_only_keep_price'
        );
    }

    /**
     * Calculate target retail price respecting per-product markup or preserved import-time margin.
     */
    protected function calculateTargetRetailPrice(Product $product, float $suppCost, float $oldPrice, array $config): float
    {
        if ($suppCost <= 0) {
            return $oldPrice;
        }

        $mode = (string) ($config['markup_mode'] ?? 'product_field_or_preserve');
        if ($mode === 'cost_only_keep_price') {
            return $oldPrice;
        }

        $resolved = $this->inferExistingMarkup($product);
        if ($resolved['type'] === 'fixed') {
            return max(0.01, round($suppCost + $resolved['value'], 2));
        }
        return max(0.01, round($suppCost * (1 + ($resolved['value'] / 100)), 2));
    }

    /**
     * Apply price & stock updates to the Product and its variants cleanly in a transaction.
     */
    protected function applyProductUpdate(Product $product, array $data, array $config, string $provider, array $logMeta = []): array
    {
        return DB::transaction(function () use ($product, $data, $config, $provider, $logMeta) {
            $product->refreshVisibility();
            $oldStock = (int) ($product->stock_quantity ?? 0);
            $oldPrice = (float) ($product->price ?? 0);
            $oldStatus = (string) $product->status;

            $suppCost = (float) ($data['price'] ?? 0.0);
            $newStock = max(0, (int) ($data['stock'] ?? 0));

            $newPrice = $oldPrice;
            $priceChanged = false;
            $priceRule = $this->startPriceRule(
                $product,
                $config['sync_variant_stock'] && is_array($data['variants'] ?? null) ? $data['variants'] : [],
                $suppCost,
                $config
            );
            if ($suppCost > 0 && ($config['markup_mode'] ?? 'product_field_or_preserve') !== 'cost_only_keep_price') {
                $calcPrice = $this->calculateTargetRetailPrice($product, $suppCost, $oldPrice, $config);
                $calcPrice = $priceRule->check($oldPrice, $calcPrice, $suppCost, 'product');
                if ($calcPrice > $oldPrice && $config['price_increase_action'] === 'auto_update_markup') {
                    $newPrice = $calcPrice;
                    $priceChanged = true;
                } elseif ($calcPrice < $oldPrice && $config['price_decrease_action'] === 'update_lower_price') {
                    $newPrice = $calcPrice;
                    $priceChanged = true;
                }
            }

            $ownPriceChanged = $priceChanged;
            $minInStockCost = 0.0;
            $minAnyCost = 0.0;

            // Variant-level stock & price update (using zero-extra-cost parsed variants or batch variant data)
            $variantDataMap = is_array($data['variants'] ?? null) ? $data['variants'] : [];
            $variantLogs = [];
            $variantTotalStock = 0;
            $hasVariants = $product->variants->isNotEmpty();

            $parentAsin = strtoupper(trim((string) $product->amazon_asin));
            $selectedAsin = strtoupper(trim((string) ($data['selected_asin'] ?? '')));
            $variantOptions = is_array($product->variant_options)
                ? $product->variant_options
                : json_decode((string) $product->variant_options, true);
            $isMultiDimProduct = !empty($data['is_multi_dimension'])
                || (is_array($variantOptions) && count($variantOptions) > 1);
            $isSinglePageTwisterProvider = in_array($provider, ['brightdata_lightweight', 'direct_http'], true);

            $minInStockPrice = null;
            $minAnyPrice = null;
            $minVariantOriginalPrice = null;
            $minAnyVariantOriginalPrice = null;

            if ($hasVariants) {
                $hasVariantLastSyncedCol = \Illuminate\Support\Facades\Schema::hasColumn('product_variants', 'last_synced_at');
                foreach ($product->variants as $variant) {
                    $vAsin = strtoupper(trim((string) ($variant->amazon_asin ?: $product->amazon_asin)));
                    $oldVarStock = (int) ($variant->stock ?? $variant->available_quantity ?? 0);
                    $oldVarPrice = (float) ($variant->price ?? 0);
                    $newVarStock = $oldVarStock;
                    $newVarPrice = $oldVarPrice;
                    $vCost = 0.0;

                    if ($config['sync_variant_stock'] && isset($variantDataMap[$vAsin])) {
                        $vInfo = $variantDataMap[$vAsin];
                        if (!empty($vInfo['preserve_stock'])) {
                            $newVarStock = $oldVarStock;
                        } else {
                            $candidateStock = max(0, (int) ($vInfo['stock'] ?? (!empty($vInfo['available']) ? $config['default_stock'] : 0)));
                            // Defense-in-depth: never let single-page twister scraping wipe sibling cross-dimension variants to 0
                            if (
                                $isMultiDimProduct
                                && $isSinglePageTwisterProvider
                                && $vAsin !== $parentAsin
                                && $vAsin !== $selectedAsin
                                && $candidateStock === 0
                                && $oldVarStock > 0
                            ) {
                                $newVarStock = $oldVarStock;
                            } else {
                                $newVarStock = $candidateStock;
                            }
                        }
                        $vCost = (float) ($vInfo['price'] ?? 0);
                        if ($vCost > 0 && ($config['markup_mode'] ?? 'product_field_or_preserve') !== 'cost_only_keep_price') {
                            $vCalc = $this->calculateTargetRetailPrice($product, $vCost, $oldVarPrice, $config);
                            $vCalc = $priceRule->check($oldVarPrice, $vCalc, $vCost, $vAsin);
                            if ($vCalc > $oldVarPrice && $config['price_increase_action'] === 'auto_update_markup') {
                                $newVarPrice = $vCalc;
                                $priceChanged = true;
                            } elseif ($vCalc < $oldVarPrice && $config['price_decrease_action'] === 'update_lower_price') {
                                $newVarPrice = $vCalc;
                                $priceChanged = true;
                            }
                        }
                    } elseif ($vAsin === $parentAsin || $product->variants->count() === 1) {
                        $newVarStock = $newStock;
                        $vCost = $suppCost;
                        if ($ownPriceChanged) {
                            $newVarPrice = $newPrice;
                        }
                    } elseif (!empty($data['explicitly_out_of_stock']) && empty($variantDataMap)) {
                        $newVarStock = 0;
                    }

                    $variant->stock = $newVarStock;
                    $variant->available_quantity = $newVarStock;
                    $variant->price = $newVarPrice;
                    $priceRule->dropSaleBelowCost($variant, 'discount_price', $vCost, $vAsin);
                    $optionCost = $vCost;
                    if ($hasVariantLastSyncedCol && (isset($variantDataMap[$vAsin]) || $vAsin === $parentAsin || $product->variants->count() === 1)) {
                        $variant->last_synced_at = SyncClock::nowForDb();
                    }
                    $variant->save();

                    $effectiveVarPrice = ((float) ($variant->discount_price ?? 0) > 0)
                        ? (float) $variant->discount_price
                        : $newVarPrice;
                    if ($effectiveVarPrice > 0) {
                        if ($minAnyPrice === null || $effectiveVarPrice < $minAnyPrice) {
                            $minAnyPrice = $effectiveVarPrice;
                            $minAnyCost = $optionCost;
                            $minAnyVariantOriginalPrice = max($newVarPrice, $effectiveVarPrice);
                        }
                        if ($newVarStock > 0 && ($minInStockPrice === null || $effectiveVarPrice < $minInStockPrice)) {
                            $minInStockPrice = $effectiveVarPrice;
                            $minInStockCost = $optionCost;
                            $minVariantOriginalPrice = max($newVarPrice, $effectiveVarPrice);
                        }
                    }

                    $variantTotalStock += $newVarStock;
                    $variantLogs[] = [
                        'variant_id' => $variant->id,
                        'asin' => $vAsin,
                        'label' => $variant->combination_label,
                        'old_stock' => $oldVarStock,
                        'new_stock' => $newVarStock,
                        'old_price' => $oldVarPrice,
                        'new_price' => $newVarPrice,
                    ];
                }

                // Parent stock reflects combined variant availability when variant sync is active
                if ($config['sync_variant_stock']) {
                    $newStock = $variantTotalStock;
                }

                $suppCost = $minInStockPrice !== null ? $minInStockCost : $minAnyCost;
                $targetParentPrice = $minInStockPrice ?? $minAnyPrice;
                if ($targetParentPrice !== null && abs($targetParentPrice - $newPrice) > 0.001) {
                    $newPrice = round($targetParentPrice, 2);
                    if (abs($newPrice - $oldPrice) > 0.001) {
                        $priceChanged = true;
                    }
                }
            }

            $stockChanged = ($newStock !== $oldStock);
            $isOutOfStock = $newStock <= 0;

            $liveVariantEntries = array_filter(
                $variantDataMap,
                fn ($v) => is_array($v) && empty($v['supplier_removed'])
            );
            $supplierRemoved = !empty($data['supplier_removed'])
                && $newStock <= 0
                && $liveVariantEntries === [];
            $wasSupplierUnavailable = !empty($product->supplier_unavailable_at);

            $newStatus = $oldStatus;
            if ($supplierRemoved) {
                $newStatus = $oldStatus === 'published' ? 'draft' : $oldStatus;
                $newStock = 0;
                if (Product::hasSupplierUnavailableColumns()
                    && ($oldStatus === 'published' || $wasSupplierUnavailable)) {
                    $product->supplier_unavailable_at = now();
                    $product->supplier_unavailable_supplier = 'amazon';
                    $product->supplier_unavailable_reason = 'Amazon product page not found for ASIN ' . $parentAsin;
                }
            } else {
                $newStatus = $product->statusAfterSync(!$isOutOfStock, $config['stock_out_action'] === 'unpublish_product', (bool) $config['auto_restock_enabled']);
                if ($wasSupplierUnavailable && Product::hasSupplierUnavailableColumns()) {
                    $product->supplier_unavailable_at = null;
                    $product->supplier_unavailable_supplier = null;
                    $product->supplier_unavailable_reason = null;
                }
            }

            $sanitizedParentName = app(AmazonVariantTitleResolver::class)->sanitizeAmazonTitle((string) ($product->name ?? ''));
            if ($sanitizedParentName !== '' && $sanitizedParentName !== (string) ($product->name ?? '')) {
                $product->name = $sanitizedParentName;
            }

            $product->stock_quantity = $newStock;
            $product->price = $newPrice;
            $chosenVariantOriginalPrice = $minVariantOriginalPrice ?? $minAnyVariantOriginalPrice ?? null;
            if ($chosenVariantOriginalPrice !== null) {
                $product->original_price = max(round($chosenVariantOriginalPrice, 2), $newPrice);
            } elseif ((float) ($product->original_price ?? 0) < $newPrice) {
                $product->original_price = $newPrice;
            }
            if ((float) ($product->original_price ?? 0) > 0 && $newPrice / (float) $product->original_price < 0.3) {
                Log::warning('Suspicious discount after Amazon sync', [
                    'product_id' => $product->id,
                    'price' => $newPrice,
                    'original_price' => $product->original_price,
                ]);
            }
            $priceRule?->dropSaleBelowCost($product, 'sale_price', $suppCost, 'product');
            if ($suppCost > 0) {
                $product->cost_per_item = $suppCost;
            }
            $priceNotes = $priceRule?->finish() ?? [];
            $product->status = $newStatus;
            $product->amazon_synced_at = SyncClock::nowForDb();
            $product->save();

            $changesDetected = $stockChanged || $priceChanged || $priceNotes !== [] || ($oldStatus !== $newStatus);

            InventorySyncLog::create([
                'product_id' => $product->id,
                'product_name' => $product->name,
                'supplier' => 'amazon',
                'supplier_id' => (string) $product->amazon_asin,
                'status' => 'success',
                'changes_detected' => $changesDetected,
                'old_stock' => $oldStock,
                'new_stock' => $newStock,
                'old_price' => $oldPrice,
                'new_price' => $newPrice,
                'details' => array_merge([
                    'engine' => 'amazon_smart_sync',
                    'provider' => $provider,
                    'trigger' => $logMeta['trigger'] ?? 'cron',
                    'repaired' => (bool) ($logMeta['repaired'] ?? false),
                    'old_status' => $oldStatus,
                    'new_status' => $newStatus,
                    'supplier_cost' => $suppCost,
                    'variants' => $variantLogs,
                ], $priceNotes, $logMeta),
            ]);

            return [
                'status' => 'success',
                'product_id' => $product->id,
                'asin' => $product->amazon_asin,
                'name' => $product->name,
                'changes_detected' => $changesDetected,
                'stock_changed' => $stockChanged,
                'price_changed' => $priceChanged,
                'repaired' => (bool) ($logMeta['repaired'] ?? false),
                'is_out_of_stock' => $isOutOfStock,
                'supplier_removed' => $supplierRemoved,
                'unavailable' => $supplierRemoved && $newStatus === 'draft',
                'old_stock' => $oldStock,
                'new_stock' => $newStock,
                'old_price' => $oldPrice,
                'new_price' => $newPrice,
            ];
        });
    }

    protected function logSyncError(Product $product, string $error, string $provider, array $logMeta = []): void
    {
        InventorySyncLog::create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'supplier' => 'amazon',
            'supplier_id' => (string) $product->amazon_asin,
            'status' => 'error',
            'changes_detected' => false,
            'details' => array_merge([
                'engine' => 'amazon_smart_sync',
                'provider' => $provider,
                'trigger' => 'cron',
                'repaired' => false,
            ], $logMeta),
            'error_message' => "[SmartSync:{$provider}] " . $error,
        ]);
    }

    protected function accumulate(array &$summary, array $item): void
    {
        $summary['total_checked']++;
        if (($item['status'] ?? '') === 'success') {
            $summary['successful']++;
            if (!empty($item['stock_changed'])) {
                $summary['stock_changes']++;
            }
            if (!empty($item['price_changed'])) {
                $summary['price_changes']++;
            }
            if (!empty($item['is_out_of_stock'])) {
                $summary['out_of_stock_detected']++;
            }
        } else {
            $summary['failed']++;
        }
        if (!empty($item['supplier_removed'])) {
            $summary['unavailable_detected'] = ($summary['unavailable_detected'] ?? 0) + 1;
        }
        $summary['items'][] = $item;
    }
}
