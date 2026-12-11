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

    protected $description = 'Read-only audit of all Amazon products/variants + source-vs-storefront diff & duplicate/mixed-model dry-run cleanup plan';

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
                ['Variants with NO stored title', $s['variants_with_no_title']],
                ['Variants title equals parent title', $s['variants_title_equals_parent']],
                ['Variants title missing selected option (raw)', $s['variants_title_missing_option']],
                ['Title token conflicts (RAW before resolver)', $s['variants_title_token_conflicts_raw']],
                ['Title token conflicts (AFTER resolver)', $s['variants_title_token_conflicts_resolved']],
                ['Duplicated title option tokens (AFTER resolver)', $s['variants_duplicated_title_option']],
                ['Products with >=20 variants (had timeout risk)', $s['products_high_variant_timeout_risk']],
                ['Products with generic Option 1/2/3 labels (raw)', $s['products_generic_selector_labels']],
                ['Variants with blank image', $s['variants_with_blank_image']],
                ['Variants with non-color in color column', $s['variants_non_color_in_color_col']],
                ['Variants color with style/pack/code clutter', $s['variants_color_needs_plain_extract']],
                ['Variants with specs-color mismatch (raw HTML)', $s['variants_specs_color_mismatch']],
                ['Products with stale/wrong ASIN in desc table', $s['products_desc_asin_stale_or_wrong']],
                ['Products with script/junk in description', $s['products_desc_script_or_junk']],
                ['Products with wrong-product description', $s['products_description_wrong_product']],
                ['Products with "/" inside option values', $s['products_slash_option_values']],
                ['Variants with available_quantity != stock', $s['variants_stock_avail_neq_stock']],
                ['Variants with low-stock scarcity (1..5)', $s['variants_low_stock_scarcity']],
                ['Variants with suspicious fallback price', $s['variants_suspicious_fallback_price']],
                ['Soft-deleted variants (restore candidates)', $s['soft_deleted_variants_restore_candidates']],
                ['Duplicate ASIN clusters (dry-run review)', $s['duplicate_asin_clusters']],
                ['Products in duplicate ASIN clusters', $s['duplicate_asin_products']],
                ['Mixed-model variant flags (manual review)', $s['model_mismatch_flags']],
                ['Products with negative margin (intentional)', $s['products_negative_margin_intentional']],
                ['Margin-label wrong amount (rule != actual)', $s['products_margin_label_wrong_amount']],
                ['Margin-label false "Negative margin" (price>=cost)', $s['products_margin_label_false_negative']],
                ['Products missing Amazon tag/source', $s['products_missing_amazon_tag']],
            ]
        );

        $outDir = $this->option('output') ?: storage_path('app/amazon-audit');
        File::ensureDirectoryExists($outDir);
        $ts = now()->format('Ymd_His');

        $jsonPath = $outDir . DIRECTORY_SEPARATOR . "audit_{$ts}.json";
        File::put($jsonPath, json_encode($audit, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->info("Full JSON audit saved: {$jsonPath}");

        // Generate Amazon-vs-storefront diff report from stored snapshot or latest InventorySyncLog snapshot
        $diff = $this->buildDiffReport($audit, $this->option('diff-snapshot'));
        $diffPath = $outDir . DIRECTORY_SEPARATOR . "diff_{$ts}.json";
        File::put($diffPath, json_encode($diff, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->info("Source-vs-storefront diff report saved: {$diffPath} (products compared: {$diff['compared_products']}, diffs found: {$diff['products_with_diffs']})");

        // Save dry-run duplicate, mixed-model & soft-deleted variant restore plan (strictly read-only — no deletes/merges/restores)
        $cleanupPlan = [
            'generated_at' => $audit['generated_at'],
            'mode' => 'DRY_RUN_REVIEW_ONLY_NO_DELETES_MERGES_OR_RESTORES',
            'duplicate_asin_clusters_count' => count($audit['duplicate_clusters']),
            'duplicate_asin_clusters' => $audit['duplicate_clusters'],
            'mixed_model_variants_count' => count($audit['model_mismatch_items']),
            'mixed_model_variants' => $audit['model_mismatch_items'],
            'soft_deleted_restore_candidates_count' => count($audit['soft_deleted_restore_items'] ?? []),
            'soft_deleted_restore_candidates' => $audit['soft_deleted_restore_items'] ?? [],
            'wrong_description_products' => $audit['wrong_description_items'] ?? [],
            'suspicious_fallback_price_count' => count($audit['suspicious_price_items'] ?? []),
            'suspicious_fallback_price_sample' => array_slice($audit['suspicious_price_items'] ?? [], 0, 50),
        ];
        $planPath = $outDir . DIRECTORY_SEPARATOR . "cleanup_plan_dryrun_{$ts}.json";
        File::put($planPath, json_encode($cleanupPlan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->info("Dry-run duplicate & mixed-model cleanup plan saved: {$planPath}");

        if (!empty($audit['duplicate_clusters'])) {
            $this->warn('Duplicate ASIN clusters requiring approval: ' . count($audit['duplicate_clusters']));
            foreach (array_slice($audit['duplicate_clusters'], 0, 8) as $cl) {
                $ids = implode(', ', array_map(fn($x) => '#' . $x['product_id'], $cl['products']));
                $this->line("  - Shared {$cl['shared_asin_count']} ASIN(s): [{$ids}] -> Recommend keep #{$cl['recommended_keep_product_id']}");
            }
        }

        if (!empty($audit['model_mismatch_items'])) {
            $this->warn('Mixed-model variant flags requiring review: ' . count($audit['model_mismatch_items']));
            foreach (array_slice($audit['model_mismatch_items'], 0, 10) as $mm) {
                $this->line("  - Product #{$mm['product_id']} -> Variant #{$mm['variant_id']} [{$mm['variant_label']}] ASIN={$mm['variant_asin']} ({$mm['reason']})");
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
            $logs = InventorySyncLog::where('supplier', 'amazon')
                ->orderByDesc('id')
                ->limit(1500)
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
            $stockMismatchCount = count(array_filter($storeVariants, fn($v) => (int) $v['available_quantity'] !== (int) $v['stock']));
            $descJunkFlags = $first['desc_junk_flags'] ?? [];
            $totalStock = array_sum(array_map(fn($v) => (int) $v['available_quantity'], $storeVariants));

            $snapTitle = is_array($snap) && isset($snap['product_name'])
                ? (string) $snap['product_name']
                : (is_array($snap) && isset($snap[0]['product_name']) ? (string) $snap[0]['product_name'] : null);
            $snapVariantCount = is_array($snap) && isset($snap[0])
                ? count($snap)
                : (is_array($snap) && isset($snap['details']['variant_results']) ? count($snap['details']['variant_results']) : null);
            $snapPrice = is_array($snap) && isset($snap['new_price']) && (float) $snap['new_price'] > 0
                ? (float) $snap['new_price']
                : null;

            $reasons = [];
            if ($missingTitleCount > 0) $reasons[] = "missing_stored_variant_titles:{$missingTitleCount}";
            if ($blankImageCount > 0) $reasons[] = "blank_variant_images:{$blankImageCount}";
            if ($stockMismatchCount > 0) $reasons[] = "variant_stock_col_mismatch:{$stockMismatchCount}";
            if (!empty($descJunkFlags)) $reasons[] = 'description_junk:' . implode(',', $descJunkFlags);
            if ($snapTitle !== null && strcasecmp($snapTitle, $storeTitle) !== 0) $reasons[] = 'title_changed_vs_snapshot';
            if ($snapVariantCount !== null && $snapVariantCount !== $storeVariantCount) $reasons[] = "variant_count_diff:{$snapVariantCount}->{$storeVariantCount}";
            if ($snapPrice !== null && abs($snapPrice - $storePrice) > 0.02) $reasons[] = "price_diff_vs_snapshot:{$snapPrice}->{$storePrice}";

            if (!empty($reasons)) {
                $diffs[] = [
                    'product_id' => $pid,
                    'store_title' => $storeTitle,
                    'snapshot_title' => $snapTitle,
                    'store_variant_count' => $storeVariantCount,
                    'snapshot_variant_count' => $snapVariantCount,
                    'store_price' => $storePrice,
                    'snapshot_price' => $snapPrice,
                    'cost_per_item' => $storeCost,
                    'missing_variant_titles' => $missingTitleCount,
                    'blank_variant_images' => $blankImageCount,
                    'stock_mismatch_variants' => $stockMismatchCount,
                    'desc_junk_flags' => $descJunkFlags,
                    'total_stock' => $totalStock,
                    'reasons' => $reasons,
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
