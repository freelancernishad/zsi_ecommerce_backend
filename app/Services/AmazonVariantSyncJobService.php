<?php

namespace App\Services;

use App\Jobs\CompleteAmazonVariantSyncJob;
use App\Models\InventorySyncLog;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\SyncClock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Manages resumable, idempotent background continuation for Amazon product variant syncs.
 *
 * When a web "Sync Now" request hits its wall-clock budget (leaving deferred variants) or
 * encounters an upstream scrape timeout/restriction (e.g. JLab / Lahome), this service
 * persists the remaining variant IDs to local storage and drives them to 100% completion
 * via Laravel Queue + Cron fallback + Admin live-progress polling without requiring manual
 * Retry clicks.
 */
class AmazonVariantSyncJobService
{
    public const STORAGE_DIR = 'amazon_sync_jobs';
    public const DEFAULT_BATCH_SIZE = 8;

    protected function tenantDb(): string
    {
        return (string) (config('database.connections.mysql.database') ?: 'default');
    }

    public function jobPath(int $productId, ?string $tenantDb = null): string
    {
        $tenant = preg_replace('/[^a-zA-Z0-9_-]/', '_', $tenantDb ?: $this->tenantDb());
        return self::STORAGE_DIR . "/product_{$tenant}_{$productId}.json";
    }

    protected function lockKey(int $productId, ?string $tenantDb = null): string
    {
        $tenant = preg_replace('/[^a-zA-Z0-9_-]/', '_', $tenantDb ?: $this->tenantDb());
        return "amz_variant_sync_lock_{$tenant}_{$productId}";
    }

    public function getJobState(int $productId, ?string $tenantDb = null): ?array
    {
        $path = $this->jobPath($productId, $tenantDb);
        if (!Storage::disk('local')->exists($path)) {
            return null;
        }
        $raw = Storage::disk('local')->get($path);
        $data = json_decode((string) $raw, true);
        return is_array($data) ? $data : null;
    }

    public function saveJobState(int $productId, array $state, ?string $tenantDb = null): array
    {
        $state['updated_at'] = now()->toIso8601String();
        $path = $this->jobPath($productId, $tenantDb);
        Storage::disk('local')->put($path, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        return $state;
    }

    public function clearJobState(int $productId, ?string $tenantDb = null): void
    {
        $path = $this->jobPath($productId, $tenantDb);
        if (Storage::disk('local')->exists($path)) {
            Storage::disk('local')->delete($path);
        }
    }

    /**
     * Queue remaining/deferred variants for automatic background completion.
     * Idempotent: merges cleanly if a job is already queued for this product.
     */
    public function enqueueContinuation(
        Product $product,
        array $syncedVariantIds,
        array $pendingVariantIds,
        array $initialFailedVariants = [],
        string $reason = 'deferred_by_web_time_budget',
        bool $fallbackMode = false,
        ?string $snapshotDate = null,
        ?string $upstreamError = null
    ): array {
        $product->loadMissing(['variants']);
        $allVariantIds = $product->variants->pluck('id')->map(fn($id) => (int) $id)->values()->all();
        $syncedSet = array_values(array_unique(array_map('intval', $syncedVariantIds)));
        $pendingSet = array_values(array_unique(array_diff(array_map('intval', $pendingVariantIds), $syncedSet)));

        $tenantDb = $this->tenantDb();
        $existing = $this->getJobState((int) $product->id, $tenantDb);
        $resolvedSnapshotDate = $snapshotDate
            ?: ($product->amazon_synced_at ? \Carbon\Carbon::parse($product->amazon_synced_at)->toIso8601String() : null)
            ?: ($product->updated_at ? $product->updated_at->toIso8601String() : now()->toIso8601String());

        $state = [
            'job_id' => 'amz-sync-' . $product->id . '-' . Str::random(8),
            'product_id' => (int) $product->id,
            'product_name' => (string) $product->name,
            'asin' => (string) ($product->amazon_asin ?? ''),
            'tenant_db' => $tenantDb,
            'status' => empty($pendingSet) ? (empty($initialFailedVariants) ? 'completed' : 'partial') : 'queued',
            'reason' => $reason,
            'fallback_mode' => $fallbackMode,
            'source' => $fallbackMode ? 'stored_snapshot' : 'live_and_snapshot',
            'snapshot_date' => $resolvedSnapshotDate,
            'total_variants' => count($allVariantIds),
            'synced_count' => count($syncedSet),
            'pending_count' => count($pendingSet),
            'failed_count' => count($initialFailedVariants),
            'synced_variant_ids' => $syncedSet,
            'pending_variant_ids' => $pendingSet,
            'failed_variants' => array_values($initialFailedVariants),
            'started_at' => now()->toIso8601String(),
            'updated_at' => now()->toIso8601String(),
            'completed_at' => empty($pendingSet) ? now()->toIso8601String() : null,
            'attempts' => 0,
            'last_error' => $upstreamError ? Str::limit(trim($upstreamError), 240) : null,
            'upstream_error' => $upstreamError ? Str::limit(trim($upstreamError), 240) : null,
        ];

        $saved = $this->saveJobState((int) $product->id, $state, $tenantDb);

        if (!empty($pendingSet)) {
            try {
                CompleteAmazonVariantSyncJob::dispatch((int) $product->id, $tenantDb)->afterResponse();
            } catch (\Throwable $e) {
                Log::warning("Failed to dispatch CompleteAmazonVariantSyncJob for product #{$product->id}: " . $e->getMessage());
            }
        }

        return $saved;
    }

    /**
     * List all active (queued/running) or recently finished (< 30 min) sync jobs for current tenant.
     * Enables Admin UI to survive page reloads and show honest per-product status/partial badges.
     */
    public function listRecentAndActiveJobs(?string $tenantDb = null): array
    {
        $tenant = preg_replace('/[^a-zA-Z0-9_-]/', '_', $tenantDb ?: $this->tenantDb());
        $prefix = self::STORAGE_DIR . "/product_{$tenant}_";
        $files = Storage::disk('local')->files(self::STORAGE_DIR);
        $jobs = [];
        $cutoff = time() - 1800; // 30 minutes for completed/partial; always include queued/running

        foreach ($files as $file) {
            if (!str_starts_with($file, $prefix) || !str_ends_with($file, '.json')) {
                continue;
            }
            $data = json_decode((string) Storage::disk('local')->get($file), true);
            if (!is_array($data) || empty($data['product_id'])) {
                continue;
            }
            $status = (string) ($data['status'] ?? '');
            $isActive = in_array($status, ['queued', 'running'], true) && !empty($data['pending_variant_ids']);
            $mtime = (int) Storage::disk('local')->lastModified($file);
            if ($isActive || $mtime >= $cutoff || $status === 'partial') {
                $jobs[(int) $data['product_id']] = $data;
            }
        }

        return $jobs;
    }

    /**
     * Process a resumable batch of pending variants for a product.
     * Safe across worker restarts and concurrent callers (protected by atomic cache lock).
     */
    public function processNextBatch(
        int $productId,
        ?string $tenantDb = null,
        int $batchSize = self::DEFAULT_BATCH_SIZE,
        float $maxSeconds = 8.0
    ): ?array {
        $tenant = $tenantDb ?: $this->tenantDb();
        $state = $this->getJobState($productId, $tenant);
        if (!$state) {
            return null;
        }
        if (in_array($state['status'] ?? '', ['completed', 'failed'], true) && empty($state['pending_variant_ids'])) {
            return $state;
        }

        $lock = Cache::lock($this->lockKey($productId, $tenant), 45);
        if (!$lock->get()) {
            // Another worker/poll is actively processing a batch — return latest persisted state
            return $this->getJobState($productId, $tenant) ?: $state;
        }

        try {
            // Re-read inside lock for strict idempotency
            $state = $this->getJobState($productId, $tenant) ?: $state;
            $pendingIds = array_values(array_unique(array_map('intval', $state['pending_variant_ids'] ?? [])));
            $syncedIds = array_values(array_unique(array_map('intval', $state['synced_variant_ids'] ?? [])));
            $pendingIds = array_values(array_diff($pendingIds, $syncedIds));

            $product = Product::with(['variants', 'images'])->find($productId);
            if (!$product) {
                $state['status'] = 'failed';
                $state['last_error'] = "Product #{$productId} no longer exists.";
                $state['completed_at'] = now()->toIso8601String();
                return $this->saveJobState($productId, $state, $tenant);
            }

            if (empty($pendingIds)) {
                return $this->finalizeJob($product, $state, $tenant);
            }

            $state['status'] = 'running';
            $state['attempts'] = (int) ($state['attempts'] ?? 0) + 1;
            $this->saveJobState($productId, $state, $tenant);

            $smartSync = app(AmazonSmartSyncService::class);
            $titleResolver = app(AmazonVariantTitleResolver::class);
            $sanitizer = app(AmazonContentSanitizer::class);
            $siblingDims = $titleResolver->extractSiblingOptionsByDimension($product);

            $failedById = [];
            foreach (($state['failed_variants'] ?? []) as $fv) {
                if (!empty($fv['variant_id'])) {
                    $failedById[(int) $fv['variant_id']] = $fv;
                }
            }

            // Sanitize product description once on first batch (handles snapshot/fallback syncs too)
            if ($state['attempts'] === 1 && !empty($product->description)) {
                $cleanDesc = $sanitizer->sanitizeDescriptionForProduct((string) $product->description, (string) $product->name);
                if ($cleanDesc !== (string) $product->description) {
                    $product->description = $cleanDesc;
                    $product->save();
                }
            }

            $batchIds = array_slice($pendingIds, 0, max(1, $batchSize));
            $deadline = microtime(true) + max(2.0, $maxSeconds);
            $processedInBatch = [];
            $liveUpdatedInBatch = 0;

            // Fast live batch fetch via Custom Scraper API when not explicitly forced into snapshot-only fallback
            $batchLiveMap = [];
            if (empty($state['fallback_mode'])) {
                $batchAsins = [];
                foreach ($batchIds as $bId) {
                    $bv = $product->variants->firstWhere('id', $bId);
                    if ($bv) {
                        $bAsin = strtoupper(trim((string) ($bv->amazon_asin ?: $product->amazon_asin)));
                        if ($bAsin !== '') {
                            $batchAsins[] = $bAsin;
                        }
                    }
                }
                if (!empty($batchAsins)) {
                    $batchErr = null;
                    $batchLiveMap = $smartSync->fetchLiveVariantBatchForAsins($batchAsins, null, $batchErr);
                    if (!empty($batchLiveMap)) {
                        $smartSync->applyLiveVariantBatchMap($product, $batchLiveMap, false);
                        $product->load('variants');
                    } elseif ($batchErr && empty($state['upstream_error'])) {
                        $state['upstream_error'] = Str::limit(trim($batchErr), 240);
                        $state['last_error'] = $state['upstream_error'];
                    }
                }
            }

            foreach ($batchIds as $vId) {
                if (!empty($processedInBatch) && microtime(true) >= $deadline) {
                    break;
                }

                /** @var ProductVariant|null $variant */
                $variant = $product->variants->firstWhere('id', $vId);
                if (!$variant) {
                    $processedInBatch[] = $vId;
                    unset($failedById[$vId]);
                    continue;
                }

                try {
                    $vAsin = strtoupper(trim((string) ($variant->amazon_asin ?: $product->amazon_asin)));
                    $alreadyFetchedLive = $vAsin !== '' && isset($batchLiveMap[$vAsin]);

                    if ($alreadyFetchedLive) {
                        // Already applied live price/stock from batch; only reconcile title/image metadata
                        $res = $smartSync->syncSingleVariantFromJobOrSnapshot($product, $variant, $titleResolver, $siblingDims, true);
                        $res['used_snapshot'] = false;
                        $liveUpdatedInBatch++;
                    } else {
                        // Attempt single-variant live sync with graceful fallback to stored snapshot data
                        $res = $smartSync->syncSingleVariantFromJobOrSnapshot($product, $variant, $titleResolver, $siblingDims, (bool) ($state['fallback_mode'] ?? false));
                        if (empty($res['used_snapshot'])) {
                            $liveUpdatedInBatch++;
                        }
                    }

                    $processedInBatch[] = $vId;
                    if (($res['status'] ?? 'failed') === 'success') {
                        $syncedIds[] = $vId;
                        unset($failedById[$vId]);
                    } else {
                        $syncedIds[] = $vId; // Processed; keep named failure for explicit Retry
                        $failedById[$vId] = [
                            'variant_id' => $variant->id,
                            'asin' => $variant->amazon_asin,
                            'sku' => $variant->sku,
                            'label' => $variant->combination_label,
                            'issues' => $res['issues'] ?? ['variant_sync_incomplete'],
                            'reason' => $res['reason'] ?? ($res['error'] ?? 'Variant sync incomplete'),
                        ];
                    }
                } catch (\Throwable $e) {
                    $processedInBatch[] = $vId;
                    $failedById[$vId] = [
                        'variant_id' => $variant->id,
                        'asin' => $variant->amazon_asin,
                        'sku' => $variant->sku,
                        'label' => $variant->combination_label,
                        'issues' => ['sync_exception'],
                        'reason' => $e->getMessage(),
                    ];
                }
            }

            $state['live_synced_count'] = (int) ($state['live_synced_count'] ?? 0) + $liveUpdatedInBatch;
            if ($liveUpdatedInBatch > 0) {
                $state['fallback_mode'] = false;
                $state['source'] = 'live_scraper';
            } elseif (!empty($processedInBatch) && (int) ($state['live_synced_count'] ?? 0) === 0) {
                $state['fallback_mode'] = true;
                $state['source'] = 'stored_snapshot';
            }

            $syncedIds = array_values(array_unique($syncedIds));
            $remainingPending = array_values(array_diff($pendingIds, $processedInBatch));

            $state['synced_variant_ids'] = $syncedIds;
            $state['pending_variant_ids'] = $remainingPending;
            $state['failed_variants'] = array_values($failedById);
            $state['synced_count'] = count($syncedIds);
            $state['pending_count'] = count($remainingPending);
            $state['failed_count'] = count($failedById);

            if (empty($remainingPending)) {
                return $this->finalizeJob($product, $state, $tenant);
            }

            $state['status'] = 'running';
            return $this->saveJobState($productId, $state, $tenant);
        } finally {
            optional($lock)->release();
        }
    }

    /**
     * Finalize product state once all pending variants have been processed.
     */
    protected function finalizeJob(Product $product, array $state, string $tenant): array
    {
        $product->refresh();
        $product->load(['variants', 'images']);

        $isSnapshotFallback = !empty($state['fallback_mode']) || ($state['source'] ?? '') === 'stored_snapshot';

        // Recompute truthful total stock & lowest variant price (never alters intentional negative margin)
        $totalStock = (int) $product->variants->sum(fn($v) => max(0, (int) ($v->available_quantity ?: $v->stock)));
        $product->stock_quantity = $totalStock;
        // CRITICAL: Never stamp amazon_synced_at when only a stale stored snapshot was re-applied,
        // and always use SyncClock::nowForDb() (DB timezone) rather than now() (UTC) to prevent +5h cooldown drift.
        if (!$isSnapshotFallback) {
            $product->amazon_synced_at = SyncClock::nowForDb();
        }
        $product->save();
        $product->syncLowestVariantPrice();

        $failedVariants = array_values($state['failed_variants'] ?? []);
        $finalStatus = $isSnapshotFallback
            ? 'stale_snapshot'
            : (empty($failedVariants) ? 'completed' : 'partial');

        $state['status'] = $finalStatus;
        $state['stale_snapshot'] = $isSnapshotFallback;
        $state['pending_variant_ids'] = [];
        $state['pending_count'] = 0;
        $state['failed_variants'] = $failedVariants;
        $state['failed_count'] = count($failedVariants);
        $state['total_variants'] = $product->variants->count();
        $state['synced_count'] = max(0, $product->variants->count() - count($failedVariants));
        $state['completed_at'] = now()->toIso8601String();
        $state['new_price'] = (float) $product->price;
        $state['new_stock'] = (int) $product->stock_quantity;

        InventorySyncLog::create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'supplier' => 'amazon',
            'supplier_id' => (string) $product->amazon_asin,
            'status' => $finalStatus === 'completed' ? 'success' : 'partial',
            'changes_detected' => !$isSnapshotFallback,
            'old_stock' => $totalStock,
            'new_stock' => $totalStock,
            'old_price' => (float) $product->price,
            'new_price' => (float) $product->price,
            'details' => [
                'engine' => 'amazon_background_variant_continuation',
                'trigger' => 'auto_continuation',
                'fallback_mode' => $isSnapshotFallback,
                'source' => $state['source'] ?? ($isSnapshotFallback ? 'stored_snapshot' : 'live_scraper'),
                'snapshot_date' => $state['snapshot_date'] ?? null,
                'live_synced_count' => (int) ($state['live_synced_count'] ?? 0),
                'total_variants' => $state['total_variants'],
                'synced_count' => $state['synced_count'],
                'failed_variants' => $failedVariants,
            ],
        ]);

        return $this->saveJobState((int) $product->id, $state, $tenant);
    }

    /**
     * Find and process any queued or stale (worker-restarted) sync jobs for the scheduler.
     */
    public function processNextPendingJobForScheduler(): bool
    {
        $files = Storage::disk('local')->files(self::STORAGE_DIR);
        foreach ($files as $file) {
            if (!str_ends_with($file, '.json')) {
                continue;
            }
            $data = json_decode((string) Storage::disk('local')->get($file), true);
            if (!is_array($data) || empty($data['product_id'])) {
                continue;
            }
            $status = (string) ($data['status'] ?? '');
            $pending = $data['pending_variant_ids'] ?? [];
            if (empty($pending)) {
                continue;
            }
            $isQueued = $status === 'queued';
            $isStaleRunning = $status === 'running'
                && (time() - (int) Storage::disk('local')->lastModified($file)) > 60;

            if ($isQueued || $isStaleRunning) {
                $tenantDb = (string) ($data['tenant_db'] ?? '');
                if ($tenantDb !== '' && $tenantDb !== 'default' && $tenantDb !== $this->tenantDb()) {
                    config(['database.connections.mysql.database' => $tenantDb]);
                    DB::purge('mysql');
                    DB::reconnect('mysql');
                }
                $this->processNextBatch((int) $data['product_id'], $tenantDb ?: null, 15, 25.0);
                return true;
            }
        }
        return false;
    }
}
