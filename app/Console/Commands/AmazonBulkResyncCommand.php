<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\AmazonCatalogAuditService;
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
        {--mode=live : "live" calls AmazonSmartSyncService::syncSingleManualProduct; "fallback-only" resolves missing variant titles locally without scraping}';

    protected $description = 'Batch re-sync Amazon products with dry-run mode, before/after snapshots, and a failed-items report';

    public function handle(
        AmazonCatalogAuditService $auditService,
        AmazonSmartSyncService $syncService,
        AmazonVariantTitleResolver $titleResolver
    ): int {
        $dryRun = (bool) $this->option('dry-run');
        $batchSize = max(1, (int) $this->option('batch-size'));
        $limit = max(0, (int) $this->option('limit'));
        $mode = (string) ($this->option('mode') ?: 'live');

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
                    ->orWhere('sku', 'like', 'AMZ-%');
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

        foreach ($products->chunk($batchSize) as $chunkIdx => $chunk) {
            $this->line(sprintf('Processing batch %d (%d products)...', $chunkIdx + 1, $chunk->count()));

            foreach ($chunk as $product) {
                try {
                    if ($dryRun) {
                        $validation = $auditService->validateProduct($product);
                        $siblingDims = $titleResolver->extractSiblingOptionsByDimension($product);
                        $plannedUpdates = 0;
                        foreach ($product->variants as $v) {
                            $optVals = $titleResolver->extractVariantOptionValues($v);
                            $resolved = $titleResolver->resolve($v->title, (string) $product->name, $optVals, $siblingDims);
                            if ($resolved['title'] !== (string) ($v->title ?? '')) {
                                $plannedUpdates++;
                            }
                        }
                        $this->line("  [DRY-RUN] #{$product->id} ({$product->sku}): {$plannedUpdates}/{$product->variants->count()} variant titles would update; valid=" . ($validation['valid'] ? 'yes' : 'no'));
                        $succeeded++;
                        continue;
                    }

                    if ($mode === 'fallback-only') {
                        $siblingDims = $titleResolver->extractSiblingOptionsByDimension($product);
                        $fallbackImg = $product->images->first()?->image_path;
                        foreach ($product->variants as $v) {
                            $optVals = $titleResolver->extractVariantOptionValues($v);
                            $resolved = $titleResolver->resolve($v->title, (string) $product->name, $optVals, $siblingDims);
                            $v->title = Str::limit($resolved['title'], 500, '');
                            if (trim((string) ($v->image ?? '')) === '' && !empty($fallbackImg)) {
                                $v->image = $fallbackImg;
                            }
                            $v->save();
                        }
                        if (!$product->is_amazon_product || empty($product->import_source)) {
                            $product->update([
                                'is_amazon_product' => true,
                                'import_source' => 'amazon',
                            ]);
                        }
                        $succeeded++;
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
            'failed_items' => $failedItems,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $this->info("After snapshot saved: {$afterPath}");
        $this->info("Failed-items report saved: {$failedPath}");
        $this->table(
            ['Total', 'Succeeded', 'Partial', 'Failed'],
            [[$total, $succeeded, $partial, count($failedItems)]]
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
                    'image' => $v->image,
                    'price' => (float) $v->price,
                    'stock' => (int) ($v->available_quantity ?: $v->stock),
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
