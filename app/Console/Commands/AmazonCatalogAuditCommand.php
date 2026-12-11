<?php

namespace App\Console\Commands;

use App\Models\InventorySyncLog;
use App\Services\AmazonCatalogAuditService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class AmazonCatalogAuditCommand extends Command
{
    protected $signature = 'amazon:audit-variants
        {--output= : Optional output directory (defaults to storage/app/amazon-audit)}
        {--diff-snapshot= : Optional path to a stored scraper/before snapshot JSON for Amazon-vs-store diff report}';

    protected $description = 'Read-only audit of all Amazon products/variants + optional Amazon-vs-store diff report using stored snapshot data';

    public function handle(AmazonCatalogAuditService $auditService): int
    {
        $this->info('Running read-only Amazon catalog & variant audit...');
        $audit = $auditService->auditAll();
        $s = $audit['summary'];

        $this->table(
            ['Metric', 'Count'],
            [
                ['Total Amazon Products', $s['total_products']],
                ['Total Variants', $s['total_variants']],
                ['Variants with NO title', $s['variants_with_no_title']],
                ['Variants title equals parent title', $s['variants_title_equals_parent']],
                ['Variants title missing selected option', $s['variants_title_missing_option']],
                ['Variants with blank image', $s['variants_with_blank_image']],
                ['Products missing Amazon tag/source', $s['products_missing_amazon_tag']],
                ['Products with negative margin (price < cost)', $s['products_negative_margin']],
                ['Variants with specs-color mismatch', $s['variants_specs_color_mismatch']],
                ['Model-mismatch flags (manual review)', $s['model_mismatch_flags']],
            ]
        );

        $outDir = $this->option('output') ?: storage_path('app/amazon-audit');
        File::ensureDirectoryExists($outDir);
        $ts = now()->format('Ymd_His');

        $jsonPath = $outDir . DIRECTORY_SEPARATOR . "audit_{$ts}.json";
        File::put($jsonPath, json_encode($audit, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->info("Full JSON audit saved: {$jsonPath}");

        // Generate Amazon-vs-store diff report from stored snapshot or latest InventorySyncLog snapshot
        $diff = $this->buildDiffReport($audit, $this->option('diff-snapshot'));
        $diffPath = $outDir . DIRECTORY_SEPARATOR . "diff_{$ts}.json";
        File::put($diffPath, json_encode($diff, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->info("Amazon-vs-store diff report saved: {$diffPath} (products compared: {$diff['compared_products']}, diffs found: {$diff['products_with_diffs']})");

        if (!empty($audit['model_mismatch_items'])) {
            $this->warn('Model-mismatch items requiring manual review: ' . count($audit['model_mismatch_items']));
            foreach (array_slice($audit['model_mismatch_items'], 0, 10) as $mm) {
                $this->line("  - Product #{$mm['product_id']} ({$mm['product_name']}) -> Variant #{$mm['variant_id']} [{$mm['variant_label']}] ASIN={$mm['variant_asin']}");
            }
        }

        return self::SUCCESS;
    }

    /**
     * Compare current store state against a stored scraper snapshot JSON (or latest stored InventorySyncLog details).
     */
    protected function buildDiffReport(array $audit, ?string $snapshotPath): array
    {
        $snapshotByProduct = [];
        $sourceLabel = 'inventory_sync_logs';

        if ($snapshotPath && File::exists($snapshotPath)) {
            $decoded = json_decode(File::get($snapshotPath), true);
            $sourceLabel = $snapshotPath;
            $snapRows = $decoded['rows'] ?? $decoded['products'] ?? (is_array($decoded) ? $decoded : []);
            foreach ($snapRows as $r) {
                $pid = $r['product_id'] ?? $r['id'] ?? null;
                if ($pid !== null) {
                    $snapshotByProduct[(int) $pid][] = $r;
                }
            }
        } else {
            // Fall back to latest stored sync log per Amazon product
            $logs = InventorySyncLog::where('supplier', 'amazon')
                ->orderByDesc('id')
                ->limit(1000)
                ->get()
                ->unique('product_id');

            foreach ($logs as $log) {
                $snapshotByProduct[(int) $log->product_id] = [
                    'product_name' => $log->product_name,
                    'old_price' => (float) ($log->old_price ?? 0),
                    'new_price' => (float) ($log->new_price ?? 0),
                    'old_stock' => (int) ($log->old_stock ?? 0),
                    'new_stock' => (int) ($log->new_stock ?? 0),
                    'details' => $log->details ?? [],
                ];
            }
        }

        $groupedStore = [];
        foreach ($audit['rows'] as $row) {
            $groupedStore[(int) $row['product_id']][] = $row;
        }

        $diffs = [];
        foreach ($groupedStore as $pid => $storeVariants) {
            $first = $storeVariants[0];
            $snap = $snapshotByProduct[$pid] ?? null;

            $storeTitle = $first['product_name'];
            $storePrice = (float) $first['product_price'];
            $storeCost = (float) $first['cost_per_item'];
            $storeVariantCount = count($storeVariants);
            $blankImageCount = count(array_filter($storeVariants, fn($v) => empty($v['image'])));
            $missingTitleCount = count(array_filter($storeVariants, fn($v) => empty($v['variant_title'])));
            $totalStock = array_sum(array_map(fn($v) => (int) $v['stock'], $storeVariants));

            $priceDiffVsCost = $storeCost > 0 ? round($storePrice - $storeCost, 2) : null;
            $snapTitle = is_array($snap) && isset($snap['product_name'])
                ? (string) $snap['product_name']
                : (is_array($snap) && isset($snap[0]['product_name']) ? (string) $snap[0]['product_name'] : null);
            $snapVariantCount = is_array($snap) && isset($snap[0])
                ? count($snap)
                : (is_array($snap) && isset($snap['details']['variant_results']) ? count($snap['details']['variant_results']) : null);

            $hasDiff = ($missingTitleCount > 0)
                || ($blankImageCount > 0)
                || ($priceDiffVsCost !== null && $priceDiffVsCost < 0)
                || ($snapTitle !== null && strcasecmp($snapTitle, $storeTitle) !== 0)
                || ($snapVariantCount !== null && $snapVariantCount !== $storeVariantCount);

            if ($hasDiff) {
                $diffs[] = [
                    'product_id' => $pid,
                    'store_title' => $storeTitle,
                    'snapshot_title' => $snapTitle,
                    'store_variant_count' => $storeVariantCount,
                    'snapshot_variant_count' => $snapVariantCount,
                    'store_price' => $storePrice,
                    'cost_per_item' => $storeCost,
                    'price_diff_vs_cost' => $priceDiffVsCost,
                    'missing_variant_titles' => $missingTitleCount,
                    'blank_variant_images' => $blankImageCount,
                    'total_stock' => $totalStock,
                ];
            }
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'snapshot_source' => $sourceLabel,
            'compared_products' => count($groupedStore),
            'products_with_diffs' => count($diffs),
            'diffs' => $diffs,
        ];
    }
}
