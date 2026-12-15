<?php

namespace App\Console\Commands;

use App\Models\InventorySyncLog;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only audit command reporting how many Amazon products/variants share each sync defect.
 * Makes ZERO writes to the database.
 */
class AmazonAuditSyncDefectsCommand extends Command
{
    protected $signature = 'amazon:audit-sync-defects
                            {--stale-hours=24 : Hours after which amazon_synced_at is considered stale}
                            {--json : Output report as JSON}';

    protected $description = 'Read-only audit of Amazon sync defects (counts only; makes no DB changes)';

    public function handle(): int
    {
        $staleHours = max(1, (int) $this->option('stale-hours'));
        $staleCutoff = now()->subHours($staleHours);

        $totalAmazonProducts = Product::where('is_amazon_product', true)->whereNotNull('amazon_asin')->count();
        $totalAmazonVariants = ProductVariant::whereHas('product', fn ($q) => $q->where('is_amazon_product', true))->count();

        // 1. Stale or never-synced products
        $neverSynced = Product::where('is_amazon_product', true)->whereNotNull('amazon_asin')->whereNull('amazon_synced_at')->count();
        $staleSynced = Product::where('is_amazon_product', true)->whereNotNull('amazon_asin')->where('amazon_synced_at', '<', $staleCutoff)->count();

        // Products whose most recent sync log used stored_snapshot fallback
        $latestLogIds = InventorySyncLog::where('supplier', 'amazon')
            ->select(DB::raw('MAX(id) as id'))
            ->groupBy('product_id')
            ->pluck('id');
        $snapshotFallbackCount = InventorySyncLog::whereIn('id', $latestLogIds)
            ->get(['details'])
            ->filter(function ($log) {
                $d = is_array($log->details) ? $log->details : [];
                return !empty($d['fallback_mode']) || ($d['source'] ?? '') === 'stored_snapshot';
            })
            ->count();

        // 2. High-variant products (>=15 variants) that previously fell into async snapshot-only queue
        $highVariantProducts = Product::where('is_amazon_product', true)
            ->withCount('variants')
            ->having('variants_count', '>=', 15)
            ->count();

        // 3. Regular / Cost inversion (price < cost_per_item or original_price < cost_per_item)
        $priceBelowCost = Product::where('is_amazon_product', true)
            ->whereNotNull('cost_per_item')
            ->where('cost_per_item', '>', 0)
            ->whereColumn('price', '<', 'cost_per_item')
            ->count();

        $originalBelowCost = Product::where('is_amazon_product', true)
            ->whereNotNull('cost_per_item')
            ->where('cost_per_item', '>', 0)
            ->where(function ($q) {
                $q->whereNull('original_price')
                    ->orWhereColumn('original_price', '<', 'cost_per_item');
            })
            ->count();

        // 4. Placeholder stock = 20 across variants & products where ALL variants are 20
        $variantsStock20 = ProductVariant::whereHas('product', fn ($q) => $q->where('is_amazon_product', true))
            ->where(function ($q) {
                $q->where('available_quantity', 20)->orWhere('stock', 20);
            })
            ->count();

        $productsAllVariantsStock20 = Product::where('is_amazon_product', true)
            ->whereHas('variants')
            ->whereDoesntHave('variants', fn ($q) => $q->where('available_quantity', '!=', 20))
            ->count();

        // 5. Missing markup metadata (sync_markup_type IS NULL or 0% default)
        $markupNull = Product::where('is_amazon_product', true)->whereNull('sync_markup_type')->count();
        $markupZeroPct = Product::where('is_amazon_product', true)
            ->where('sync_markup_type', 'percentage')
            ->where('sync_markup_value', 0)
            ->count();
        $markupFixedNeg1 = Product::where('is_amazon_product', true)
            ->where('sync_markup_type', 'fixed')
            ->where('sync_markup_value', -1)
            ->count();
        $markupPlus15Pct = Product::where('is_amazon_product', true)
            ->where('sync_markup_type', 'percentage')
            ->where('sync_markup_value', 15)
            ->count();
        $markupNotMinus1 = max(0, $totalAmazonProducts - $markupFixedNeg1);

        // 6. Missing dimensions / barcode
        $missingDimensions = Product::where('is_amazon_product', true)
            ->where(fn ($q) => $q->whereNull('width')->orWhereNull('height'))
            ->count();
        $missingBarcode = Product::where('is_amazon_product', true)
            ->where(fn ($q) => $q->whereNull('barcode')->orWhere('barcode', ''))
            ->count();

        // 7. $0.00 price variants (split stock=0 vs CRITICAL stock>0)
        $zeroPriceStockZero = ProductVariant::whereHas('product', fn ($q) => $q->where('is_amazon_product', true))
            ->where('price', '<=', 0)
            ->where('available_quantity', '<=', 0)
            ->count();
        $zeroPriceStockPositive = ProductVariant::whereHas('product', fn ($q) => $q->where('is_amazon_product', true))
            ->where('price', '<=', 0)
            ->where('available_quantity', '>', 0)
            ->count();

        // 8. Per-variant description, SEO spacing, and duplicated title segment counts
        $hasVarDescCol = \Illuminate\Support\Facades\Schema::hasColumn('product_variants', 'description');
        $variantsMissingOwnDesc = $hasVarDescCol
            ? ProductVariant::whereHas('product', fn ($q) => $q->where('is_amazon_product', true))
                ->where(fn ($q) => $q->whereNull('description')->orWhere('description', ''))
                ->count()
            : $totalAmazonVariants;

        $productsSpacelessSeo = Product::where('is_amazon_product', true)
            ->where(function ($q) {
                $q->where('short_description', 'like', 'About this item%')
                    ->orWhere('short_description', 'like', '%BiscuitsCRUNCHY%');
            })
            ->count();

        $variantsDupTitle = ProductVariant::whereHas('product', fn ($q) => $q->where('is_amazon_product', true))
            ->where(function ($q) {
                $q->where('title', 'like', '% - Variety:%')
                    ->orWhere('title', 'like', '% -, %')
                    ->orWhere('title', 'like', '%Boxes - Puppy,%');
            })
            ->count();

        $report = [
            'database' => config('database.connections.mysql.database'),
            'total_amazon_products' => $totalAmazonProducts,
            'total_amazon_variants' => $totalAmazonVariants,
            'never_synced_products' => $neverSynced,
            'stale_synced_products' => $staleSynced,
            'last_sync_used_stored_snapshot' => $snapshotFallbackCount,
            'high_variant_products_15_plus' => $highVariantProducts,
            'price_below_cost_products' => $priceBelowCost,
            'original_price_below_cost_products' => $originalBelowCost,
            'variants_with_placeholder_stock_20' => $variantsStock20,
            'products_all_variants_stock_20' => $productsAllVariantsStock20,
            'markup_null_products' => $markupNull,
            'markup_zero_percent_products' => $markupZeroPct,
            'markup_plus_15_percent_products' => $markupPlus15Pct,
            'markup_fixed_minus_1_products' => $markupFixedNeg1,
            'markup_not_minus_1_products' => $markupNotMinus1,
            'missing_dimensions_products' => $missingDimensions,
            'missing_barcode_products' => $missingBarcode,
            'variants_price_zero_stock_zero' => $zeroPriceStockZero,
            'variants_price_zero_stock_gt_zero_CRITICAL' => $zeroPriceStockPositive,
            'variants_missing_own_description' => $variantsMissingOwnDesc,
            'products_spaceless_seo_description' => $productsSpacelessSeo,
            'variants_duplicated_title_segments' => $variantsDupTitle,
        ];

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT));
            return self::SUCCESS;
        }

        $this->info('Amazon Sync Defect Audit (Read-Only) — DB: ' . $report['database']);
        $rows = [];
        foreach ($report as $k => $v) {
            if ($k === 'database') {
                continue;
            }
            $rows[] = [$k, (string) $v];
        }
        $this->table(['Metric', 'Count'], $rows);

        return self::SUCCESS;
    }
}

