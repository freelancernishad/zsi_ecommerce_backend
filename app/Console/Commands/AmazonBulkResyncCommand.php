<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\AmazonCatalogAuditService;
use App\Services\AmazonContentSanitizer;
use App\Services\AmazonSmartSyncService;
use App\Services\AmazonVariantTitleResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Throwable;

class AmazonBulkResyncCommand extends Command
{
    protected $signature = 'amazon:bulk-resync
        {--dry-run : Preview changes without writing to the database or calling Amazon}
        {--batch-size=10 : Number of products to process per batch}
        {--ids= : Comma-separated product IDs to target (e.g. for staging verification)}
        {--limit=0 : Maximum number of products to process (0 = all matching)}
        {--retry-failed= : Path to a previous failed-items JSON report to retry only failed product IDs}
        {--mode=fallback-only : "fallback-only" repairs titles, description junk, non-color pollution, blank images, stock sync, and Amazon tags locally without scraping or changing prices; "live" calls AmazonSmartSyncService::syncSingleManualProduct}';

    protected $description = 'Batch re-sync/repair Amazon products with dry-run mode, before/after snapshots, and a failed-items report (never deletes/merges products or alters prices in fallback-only mode)';

    public function handle(
        AmazonCatalogAuditService $auditService,
        AmazonSmartSyncService $syncService,
        AmazonVariantTitleResolver $titleResolver,
        AmazonContentSanitizer $sanitizer
    ): int {
        $dryRun = (bool) $this->option('dry-run');
        $batchSize = max(1, (int) $this->option('batch-size'));
        $limit = max(0, (int) $this->option('limit'));
        $mode = (string) ($this->option('mode') ?: 'fallback-only');

        $outDir = storage_path('app/amazon-resync');
        File::ensureDirectoryExists($outDir);
        $ts = now()->format('Ymd_His');

        // Resolve target product IDs
        $targetIds = [];
        if ($retryPath = $this->option('retry-failed')) {
            if (!File::exists($retryPath)) {
                $this->error("Failed-items report not found: {$retryPath}");
                return self::FAILURE;
            }
            $decoded = json_decode(File::get($retryPath), true);
            $failedList = $decoded['failed_items'] ?? $decoded ?? [];
            foreach ($failedList as $item) {
                if (!empty($item['product_id'])) {
                    $targetIds[] = (int) $item['product_id'];
                }
            }
            $targetIds = array_values(array_unique($targetIds));
        } elseif ($idsOpt = $this->option('ids')) {
            $targetIds = array_values(array_unique(array_filter(array_map('intval', explode(',', $idsOpt)))));
        }

        $query = Product::with(['variants', 'images'])
            ->where(function ($q) {
                $q->where('is_amazon_product', true)
                    ->orWhere(function ($q2) {
                        $q2->whereNotNull('amazon_asin')->where('amazon_asin', '!=', '');
                    })
                    ->orWhere('sku', 'like', 'AMZ-%')
                    ->orWhere('import_source', 'like', '%amazon%')
                    ->orWhere(function ($q3) {
                        $q3->whereNotNull('amazon_url')->where('amazon_url', '!=', '');
                    });
            })
            ->orderBy('id');

        if (!empty($targetIds)) {
            $query->whereIn('id', $targetIds);
        }
        if ($limit > 0) {
            $query->limit($limit);
        }

        $products = $query->get();
        $total = $products->count();

        if ($total === 0) {
            $this->warn('No matching Amazon products found.');
            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Starting Amazon bulk re-sync (%s, mode=%s, batch_size=%d, products=%d)',
            $dryRun ? 'DRY-RUN' : 'LIVE WRITE',
            $mode,
            $batchSize,
            $total
        ));

        // 1. Capture BEFORE snapshot
        $beforeSnapshot = $this->captureSnapshot($products);
        $beforePath = $outDir . DIRECTORY_SEPARATOR . "before_{$ts}.json";
        File::put($beforePath, json_encode($beforeSnapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->info("Before snapshot saved: {$beforePath}");

        $succeeded = 0;
        $partial = 0;
        $failedItems = [];
        $repairCounts = [
            'titles_updated' => 0,
            'descriptions_sanitized' => 0,
            'non_color_cleared' => 0,
            'blank_images_backfilled' => 0,
            'stock_cols_synced' => 0,
            'amazon_tags_fixed' => 0,
        ];

        foreach ($products->chunk($batchSize) as $chunkIdx => $chunk) {
            $this->line(sprintf('Processing batch %d (%d products)...', $chunkIdx + 1, $chunk->count()));

            foreach ($chunk as $product) {
                try {
                    $siblingDims = $titleResolver->extractSiblingOptionsByDimension($product);
                    $fallbackImg = $product->images->first()?->image_path;
                    $descDirty = !empty($sanitizer->detectJunk((string) ($product->description ?? '')));

                    if ($dryRun) {
                        $validation = $auditService->validateProduct($product);
                        $plannedTitles = 0;
                        $plannedColors = 0;
                        $plannedImgs = 0;
                        $plannedStocks = 0;
                        foreach ($product->variants as $v) {
                            $optVals = $titleResolver->extractVariantOptionValues($v);
                            $resolved = $titleResolver->resolve($v->title, (string) $product->name, $optVals, $siblingDims);
                            if ($resolved['title'] !== (string) ($v->title ?? '')) {
                                $plannedTitles++;
                            }
                            if (trim((string) ($v->color ?? '')) !== '' && !$sanitizer->isGenuineColorValue((string) $v->color)) {
                                $plannedColors++;
                            }
                            if (trim((string) ($v->image ?? '')) === '' && !empty($fallbackImg)) {
                                $plannedImgs++;
                            }
                            if ((int) ($v->available_quantity ?? 0) !== (int) ($v->stock ?? 0)) {
                                $plannedStocks++;
                            }
                        }
                        $repairCounts['titles_updated'] += $plannedTitles;
                        $repairCounts['non_color_cleared'] += $plannedColors;
                        $repairCounts['blank_images_backfilled'] += $plannedImgs;
                        $repairCounts['stock_cols_synced'] += $plannedStocks;
                        if ($descDirty) $repairCounts['descriptions_sanitized']++;
                        if (!$product->is_amazon_product || stripos((string) $product->import_source, 'amazon') === false) {
                            $repairCounts['amazon_tags_fixed']++;
                        }
                        $this->line(sprintf(
                            '  [DRY-RUN] #%d (%s): titles=%d/%d, non_color=%d, blank_img=%d, stock_sync=%d, desc_junk=%s, valid=%s',
                            $product->id,
                            $product->sku,
                            $plannedTitles,
                            $product->variants->count(),
                            $plannedColors,
                            $plannedImgs,
                            $plannedStocks,
                            $descDirty ? 'yes' : 'no',
                            $validation['valid'] ? 'yes' : 'no'
                        ));
                        $succeeded++;
                        continue;
                    }

                    if ($mode === 'fallback-only') {
                        // Local repair ONLY — never changes any prices, never deletes or merges products/variants
                        $unfixedBlankImgs = [];
                        foreach ($product->variants as $v) {
                            $dirty = false;
                            $optVals = $titleResolver->extractVariantOptionValues($v);
                            $resolved = $titleResolver->resolve($v->title, (string) $product->name, $optVals, $siblingDims);
                            $nextTitle = Str::limit($resolved['title'], 500, '');
                            if ($nextTitle !== '' && $nextTitle !== (string) ($v->title ?? '')) {
                                $v->title = $nextTitle;
                                $repairCounts['titles_updated']++;
                                $dirty = true;
                            }
                            if (trim((string) ($v->color ?? '')) !== '' && !$sanitizer->isGenuineColorValue((string) $v->color)) {
                                $v->color = null;
                                $repairCounts['non_color_cleared']++;
                                $dirty = true;
                            }
                            if (trim((string) ($v->image ?? '')) === '') {
                                if (!empty($fallbackImg)) {
                                    $v->image = $fallbackImg;
                                    $repairCounts['blank_images_backfilled']++;
                                    $dirty = true;
                                } else {
                                    $unfixedBlankImgs[] = [
                                        'variant_id' => $v->id,
                                        'asin' => $v->amazon_asin,
                                        'label' => $v->combination_label,
                                    ];
                                }
                            }
                            $avail = (int) ($v->available_quantity ?? 0);
                            $stk = (int) ($v->stock ?? 0);
                            if ($avail !== $stk) {
                                $canonical = $avail > 0 ? $avail : max(0, $stk);
                                $v->available_quantity = $canonical;
                                $v->stock = $canonical;
                                $repairCounts['stock_cols_synced']++;
                                $dirty = true;
                            }
                            if ($dirty) {
                                $v->save();
                            }
                        }

                        $prodUpdates = [];
                        if ($descDirty) {
                            $cleanDesc = $sanitizer->sanitizeDescription((string) ($product->description ?? ''));
                            $prodUpdates['description'] = $cleanDesc;
                            $prodUpdates['short_description'] = Str::limit(strip_tags($cleanDesc), 160);
                            $repairCounts['descriptions_sanitized']++;
                        }
                        if (!$product->is_amazon_product || stripos((string) ($product->import_source ?? ''), 'amazon') === false) {
                            $prodUpdates['is_amazon_product'] = true;
                            $prodUpdates['import_source'] = 'amazon';
                            $repairCounts['amazon_tags_fixed']++;
                        }
                        if (!empty($prodUpdates)) {
                            $product->update($prodUpdates);
                        }

                        if (!empty($unfixedBlankImgs)) {
                            $partial++;
                            $failedItems[] = [
                                'product_id' => $product->id,
                                'asin' => $product->amazon_asin,
                                'name' => $product->name,
                                'status' => 'partial',
                                'reason' => 'blank_variant_images_no_fallback',
                                'failed_variants' => $unfixedBlankImgs,
                            ];
                        } else {
                            $succeeded++;
                        }
                        continue;
                    }

                    // Live re-sync via AmazonSmartSyncService
                    $res = $syncService->syncSingleManualProduct($product);
                    if (($res['status'] ?? '') === 'success') {
                        $succeeded++;
                    } elseif (($res['status'] ?? '') === 'partial') {
                        $partial++;
                        $failedItems[] = [
                            'product_id' => $product->id,
                            'asin' => $product->amazon_asin,
                            'name' => $product->name,
                            'status' => 'partial',
                            'failed_variants' => $res['failed_variants'] ?? [],
                        ];
                    } else {
                        $failedItems[] = [
                            'product_id' => $product->id,
                            'asin' => $product->amazon_asin,
                            'name' => $product->name,
                            'status' => 'failed',
                            'error' => $res['error'] ?? 'Unknown sync error',
                        ];
                    }
                } catch (Throwable $e) {
                    $failedItems[] = [
                        'product_id' => $product->id,
                        'asin' => $product->amazon_asin,
                        'name' => $product->name,
                        'status' => 'exception',
                        'error' => $e->getMessage(),
                    ];
                }
            }
        }

        // 2. Capture AFTER snapshot
        $refreshed = Product::with(['variants', 'images'])->whereIn('id', $products->pluck('id'))->orderBy('id')->get();
        $afterSnapshot = $this->captureSnapshot($refreshed);
        $afterPath = $outDir . DIRECTORY_SEPARATOR . "after_{$ts}.json";
        File::put($afterPath, json_encode($afterSnapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        // 3. Save failed-items report
        $failedPath = $outDir . DIRECTORY_SEPARATOR . "failed_{$ts}.json";
        File::put($failedPath, json_encode([
            'generated_at' => now()->toIso8601String(),
            'dry_run' => $dryRun,
            'mode' => $mode,
            'total' => $total,
            'succeeded' => $succeeded,
            'partial' => $partial,
            'failed_count' => count($failedItems),
            'repair_summary' => $repairCounts,
            'failed_items' => $failedItems,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $this->info("After snapshot saved: {$afterPath}");
        $this->info("Failed-items report saved: {$failedPath}");
        $this->table(
            ['Total', 'Succeeded', 'Partial', 'Failed'],
            [[$total, $succeeded, $partial, count($failedItems)]]
        );
        $this->table(
            ['Repair Action', $dryRun ? 'Planned Count' : 'Applied Count'],
            [
                ['Variant titles updated', $repairCounts['titles_updated']],
                ['Descriptions sanitized', $repairCounts['descriptions_sanitized']],
                ['Non-color values cleared from variant.color', $repairCounts['non_color_cleared']],
                ['Blank variant images backfilled', $repairCounts['blank_images_backfilled']],
                ['Variant stock/available_quantity synced', $repairCounts['stock_cols_synced']],
                ['Missing Amazon tags fixed', $repairCounts['amazon_tags_fixed']],
            ]
        );

        return self::SUCCESS;
    }

    protected function captureSnapshot($products): array
    {
        $rows = [];
        foreach ($products as $p) {
            foreach ($p->variants as $v) {
                $rows[] = [
                    'product_id' => $p->id,
                    'product_name' => $p->name,
                    'product_price' => (float) $p->price,
                    'cost_per_item' => (float) ($p->cost_per_item ?? 0),
                    'is_amazon_product' => (bool) $p->is_amazon_product,
                    'import_source' => $p->import_source,
                    'variant_id' => $v->id,
                    'variant_asin' => $v->amazon_asin,
                    'variant_sku' => $v->sku,
                    'combination_label' => $v->combination_label,
                    'variant_title' => $v->title,
                    'color' => $v->color,
                    'image' => $v->image,
                    'price' => (float) $v->price,
                    'available_quantity' => (int) ($v->available_quantity ?? 0),
                    'stock' => (int) ($v->stock ?? 0),
                ];
            }
        }
        return [
            'captured_at' => now()->toIso8601String(),
            'product_count' => $products->count(),
            'variant_count' => count($rows),
            'rows' => $rows,
        ];
    }
}
