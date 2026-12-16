<?php

namespace App\Services;

use App\Jobs\RunAmazonSmartSyncJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Manages asynchronous background execution & live progress tracking for
 * Admin "Manual Smart Sync Trigger" batches.
 *
 * Persists job state in local storage so:
 * - The admin HTTP trigger returns immediately (zero gateway timeout)
 * - Live progress survives page reloads and tab switches
 * - Both Laravel Queue workers (`queue:work`) and the 1-minute scheduler fallback
 *   can safely execute queued batches without duplicate processing.
 */
class AmazonManualSmartSyncJobService
{
    public const STORAGE_DIR = 'amazon_manual_sync_jobs';

    protected function tenantDb(): string
    {
        return (string) (config('database.connections.mysql.database') ?: 'default');
    }

    public function jobPath(?string $tenantDb = null): string
    {
        $tenant = preg_replace('/[^a-zA-Z0-9_-]/', '_', $tenantDb ?: $this->tenantDb());
        return self::STORAGE_DIR . "/manual_{$tenant}.json";
    }

    protected function lockKey(?string $tenantDb = null): string
    {
        $tenant = preg_replace('/[^a-zA-Z0-9_-]/', '_', $tenantDb ?: $this->tenantDb());
        return "amz_manual_smart_sync_lock_{$tenant}";
    }

    public function getLatestJobState(?string $tenantDb = null): ?array
    {
        $path = $this->jobPath($tenantDb);
        if (!Storage::disk('local')->exists($path)) {
            return null;
        }

        $raw = Storage::disk('local')->get($path);
        $data = json_decode((string) $raw, true);
        if (!is_array($data)) {
            return null;
        }

        // If a running job hasn't updated for > 16 minutes, treat it as stale/failed
        if (($data['status'] ?? '') === 'running' && !empty($data['updated_at'])) {
            $updatedTs = strtotime((string) $data['updated_at']);
            if ($updatedTs && (time() - $updatedTs) > 960) {
                $data['status'] = 'failed';
                $data['error'] = 'Background sync worker timed out or stopped unexpectedly.';
                $data['message'] = $data['error'];
                $data['finished_at'] = now()->toIso8601String();
                $this->saveJobState($data, $tenantDb);
            }
        }

        return $data;
    }

    public function saveJobState(array $state, ?string $tenantDb = null): array
    {
        $state['updated_at'] = now()->toIso8601String();
        $path = $this->jobPath($tenantDb);
        Storage::disk('local')->put($path, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        return $state;
    }

    /**
     * Queue a new manual Smart Sync batch in the background.
     * Prevents duplicate concurrent runs for the same tenant.
     */
    public function enqueue(
        int $limit,
        string $tier = 'all',
        bool $force = true,
        ?string $tenantDb = null,
        string $mode = 'full',
        array $targetProductIds = []
    ): array {
        $tenant = $tenantDb ?: $this->tenantDb();
        $cleanTargetIds = array_values(array_unique(array_filter(array_map('intval', $targetProductIds))));
        $limit = !empty($cleanTargetIds) ? count($cleanTargetIds) : max(1, min(500, $limit));
        $tier = in_array($tier, ['all', 'hot', 'active'], true) ? $tier : 'all';
        $mode = in_array($mode, ['full', 'price_stock'], true) ? $mode : 'full';

        $existing = $this->getLatestJobState($tenant);
        if ($existing && in_array($existing['status'] ?? '', ['queued', 'running'], true)) {
            return [
                'already_running' => true,
                'job' => $existing,
            ];
        }

        $smartSyncService = app(AmazonSmartSyncService::class);
        $config = $smartSyncService->getConfig();
        $activeProvider = !empty(trim((string) ($config['custom_scraper_api_url'] ?? '')))
            ? 'custom_scraper_api'
            : ($config['sync_provider'] ?? 'custom_scraper_api');
        $jobId = 'amz-manual-' . now()->format('YmdHis') . '-' . Str::lower(Str::random(6));

        $state = [
            'job_id' => $jobId,
            'tenant_db' => $tenant,
            'mode' => $mode,
            'status' => 'queued',
            'provider' => $activeProvider,
            'tier' => $tier,
            'limit' => $limit,
            'force' => $force,
            'total_target' => $limit,
            'total_checked' => 0,
            'successful' => 0,
            'failed' => 0,
            'skipped_cap' => 0,
            'api_requests_made' => 0,
            'stock_changes' => 0,
            'price_changes' => 0,
            'out_of_stock_detected' => 0,
            'processed_product_ids' => [],
            'target_product_ids' => $cleanTargetIds,
            'control' => null,
            'queued_at' => now()->toIso8601String(),
            'started_at' => null,
            'updated_at' => now()->toIso8601String(),
            'finished_at' => null,
            'message' => 'Queued in background. Sync will start shortly...',
            'error' => null,
        ];

        // Clear any orphaned lock from a previously killed worker before dispatching the new batch
        Cache::lock($this->lockKey($tenant))->forceRelease();

        $saved = $this->saveJobState($state, $tenant);

        RunAmazonSmartSyncJob::dispatch($jobId, $limit, $tier, $force, $tenant, $mode);
        $spawned = $this->spawnImmediateBackgroundRunner($jobId, $tenant);
        // Never overwrite a state that the spawned runner already transitioned to 'running'
        $latestAfterSpawn = $this->getLatestJobState($tenant);
        if ($latestAfterSpawn && ($latestAfterSpawn['job_id'] ?? '') === $jobId) {
            if (($latestAfterSpawn['status'] ?? '') === 'queued') {
                $latestAfterSpawn['runner_mode'] = $spawned ? 'cli_spawn' : 'cron_fallback';
                $latestAfterSpawn['message'] = $spawned
                    ? 'Starting background sync...'
                    : 'Queued in background (waiting for cron worker)...';
                $saved = $this->saveJobState($latestAfterSpawn, $tenant);
            } else {
                $saved = $latestAfterSpawn;
            }
        }

        return [
            'already_running' => false,
            'job' => $saved,
        ];
    }

    /**
     * Pause a queued or running manual sync batch for the current tenant.
     */
    public function pause(?string $tenantDb = null): array
    {
        $tenant = $tenantDb ?: $this->tenantDb();
        $state = $this->getLatestJobState($tenant);
        if (!$state) {
            return ['status' => 'idle', 'message' => 'No active manual sync job found.'];
        }
        if (!in_array($state['status'] ?? '', ['queued', 'running'], true)) {
            return $state;
        }
        $wasQueued = ($state['status'] ?? '') === 'queued';
        $state['control'] = 'pause';
        $state['status'] = 'paused';
        $state['message'] = $wasQueued
            ? 'Paused before starting. Click Resume to continue.'
            : 'Pausing after current product finishes...';
        return $this->saveJobState($state, $tenant);
    }

    /**
     * Resume a paused manual sync batch for the current tenant.
     */
    public function resume(?string $tenantDb = null): array
    {
        $tenant = $tenantDb ?: $this->tenantDb();
        $state = $this->getLatestJobState($tenant);
        if (!$state || ($state['status'] ?? '') !== 'paused') {
            return $state ?? ['status' => 'idle', 'message' => 'No paused manual sync job to resume.'];
        }
        $remaining = max(1, (int) ($state['limit'] ?? 20) - (int) ($state['total_checked'] ?? 0));
        $state['control'] = null;
        $state['status'] = 'queued';
        $state['queued_at'] = now()->toIso8601String();
        $state['finished_at'] = null;
        $state['message'] = "Resumed in background ({$remaining} remaining)...";
        // Clear any orphaned lock from a previously killed worker before dispatching the new batch
        Cache::lock($this->lockKey($tenant))->forceRelease();

        $saved = $this->saveJobState($state, $tenant);

        RunAmazonSmartSyncJob::dispatch(
            (string) $saved['job_id'],
            $remaining,
            (string) ($saved['tier'] ?? 'all'),
            (bool) ($saved['force'] ?? true),
            $tenant,
            (string) ($saved['mode'] ?? 'full')
        );
        $spawned = $this->spawnImmediateBackgroundRunner((string) $saved['job_id'], $tenant);
        $latestAfterSpawn = $this->getLatestJobState($tenant);
        if ($latestAfterSpawn && ($latestAfterSpawn['job_id'] ?? '') === ($saved['job_id'] ?? '')) {
            if (($latestAfterSpawn['status'] ?? '') === 'queued') {
                $latestAfterSpawn['runner_mode'] = $spawned ? 'cli_spawn' : 'cron_fallback';
                $saved = $this->saveJobState($latestAfterSpawn, $tenant);
            } else {
                $saved = $latestAfterSpawn;
            }
        }

        return $saved;
    }

    /**
     * Cancel a queued, running, or paused manual sync batch for the current tenant.
     */
    public function cancel(?string $tenantDb = null): array
    {
        $tenant = $tenantDb ?: $this->tenantDb();
        $state = $this->getLatestJobState($tenant);
        if (!$state) {
            return ['status' => 'idle', 'message' => 'No active manual sync job found.'];
        }
        if (!in_array($state['status'] ?? '', ['queued', 'running', 'paused'], true)) {
            return $state;
        }
        $state['control'] = 'cancel';
        $state['status'] = 'cancelled';
        $state['finished_at'] = now()->toIso8601String();
        $state['message'] = "Cancelled by admin ({$state['successful']}/{$state['total_checked']} synced).";
        Cache::lock($this->lockKey($tenant))->forceRelease();
        return $this->saveJobState($state, $tenant);
    }

    /**
     * Execute the queued manual Smart Sync job under an exclusive per-tenant lock.
     */
    public function processJob(string $jobId, int $limit, string $tier = 'all', bool $force = true, ?string $tenantDb = null, string $mode = 'full'): array
    {
        $tenant = $tenantDb ?: $this->tenantDb();
        $mode = in_array($mode, ['full', 'price_stock'], true) ? $mode : 'full';
        $lock = Cache::lock($this->lockKey($tenant), 960);

        if (!$lock->get()) {
            return $this->getLatestJobState($tenant) ?? [
                'job_id' => $jobId,
                'status' => 'running',
            ];
        }

        try {
            $state = $this->getLatestJobState($tenant);
            if ($state && ($state['job_id'] ?? '') === $jobId && in_array($state['status'] ?? '', ['completed', 'failed', 'cancelled', 'paused'], true)) {
                return $state;
            }

            if (!$state || ($state['job_id'] ?? '') !== $jobId) {
                $state = [
                    'job_id' => $jobId,
                    'tenant_db' => $tenant,
                    'status' => 'running',
                    'tier' => $tier,
                    'limit' => $limit,
                    'force' => $force,
                    'total_target' => $limit,
                    'total_checked' => 0,
                    'successful' => 0,
                    'failed' => 0,
                    'skipped_cap' => 0,
                    'api_requests_made' => 0,
                    'stock_changes' => 0,
                    'price_changes' => 0,
                    'out_of_stock_detected' => 0,
                    'processed_product_ids' => [],
                    'control' => null,
                    'queued_at' => now()->toIso8601String(),
                    'started_at' => now()->toIso8601String(),
                    'finished_at' => null,
                    'message' => 'Running Amazon Smart Sync in background...',
                    'error' => null,
                ];
            } else {
                $state['status'] = 'running';
                $state['control'] = null;
                $state['started_at'] = $state['started_at'] ?: now()->toIso8601String();
                $state['message'] = 'Running Amazon Smart Sync in background...';
                $state['error'] = null;
            }

            $baseChecked = (int) ($state['total_checked'] ?? 0);
            $baseSuccessful = (int) ($state['successful'] ?? 0);
            $baseFailed = (int) ($state['failed'] ?? 0);
            $baseSkipped = (int) ($state['skipped_cap'] ?? 0);
            $baseApiCalls = (int) ($state['api_requests_made'] ?? 0);
            $baseStockChanges = (int) ($state['stock_changes'] ?? 0);
            $basePriceChanges = (int) ($state['price_changes'] ?? 0);
            $baseOos = (int) ($state['out_of_stock_detected'] ?? 0);
            $baseProcessedIds = is_array($state['processed_product_ids'] ?? null)
                ? array_values(array_map('intval', $state['processed_product_ids']))
                : [];
            $targetProductIds = is_array($state['target_product_ids'] ?? null)
                ? array_values(array_map('intval', $state['target_product_ids']))
                : [];

            $state = $this->saveJobState($state, $tenant);

            $controlCheck = function () use ($tenant, $jobId): ?string {
                $latest = $this->getLatestJobState($tenant);
                if (!$latest || ($latest['job_id'] ?? '') !== $jobId) {
                    return null;
                }
                if (($latest['control'] ?? null) === 'cancel' || ($latest['status'] ?? '') === 'cancelled') {
                    return 'cancelled';
                }
                if (($latest['control'] ?? null) === 'pause' || ($latest['status'] ?? '') === 'paused') {
                    return 'paused';
                }
                return null;
            };

            $smartSyncService = app(AmazonSmartSyncService::class);
            $effectiveMode = in_array(($state['mode'] ?? $mode), ['full', 'price_stock'], true)
                ? (string) ($state['mode'] ?? $mode)
                : 'full';
            $state['mode'] = $effectiveMode;

            $progressCallback = function (array $progress) use (
                &$state,
                $tenant,
                $baseChecked,
                $baseSuccessful,
                $baseFailed,
                $baseSkipped,
                $baseApiCalls,
                $baseStockChanges,
                $basePriceChanges,
                $baseOos,
                $baseProcessedIds
            ): void {
                $latest = $this->getLatestJobState($tenant);
                $state['control'] = $latest['control'] ?? $state['control'] ?? null;
                $state['provider'] = $progress['provider'] ?? $state['provider'] ?? null;
                $state['total_target'] = max($baseChecked + (int) ($progress['total_target'] ?? 0), (int) ($state['total_target'] ?? 0));
                $state['total_checked'] = $baseChecked + (int) ($progress['total_checked'] ?? 0);
                $state['successful'] = $baseSuccessful + (int) ($progress['successful'] ?? 0);
                $state['failed'] = $baseFailed + (int) ($progress['failed'] ?? 0);
                $state['skipped_cap'] = $baseSkipped + (int) ($progress['skipped_cap'] ?? 0);
                $state['api_requests_made'] = $baseApiCalls + (int) ($progress['api_requests_made'] ?? 0);
                $state['stock_changes'] = $baseStockChanges + (int) ($progress['stock_changes'] ?? 0);
                $state['price_changes'] = $basePriceChanges + (int) ($progress['price_changes'] ?? 0);
                $state['out_of_stock_detected'] = $baseOos + (int) ($progress['out_of_stock_detected'] ?? 0);
                $state['processed_product_ids'] = array_values(array_unique(array_merge(
                    $baseProcessedIds,
                    is_array($progress['processed_product_ids'] ?? null) ? $progress['processed_product_ids'] : []
                )));
                if (($state['control'] ?? null) === 'pause') {
                    $state['status'] = 'paused';
                    $state['message'] = "Pausing ({$state['total_checked']}/{$state['total_target']} checked)...";
                } elseif (($state['control'] ?? null) === 'cancel') {
                    $state['status'] = 'cancelled';
                    $state['message'] = "Cancelling ({$state['total_checked']}/{$state['total_target']} checked)...";
                } else {
                    $modeLabel = ($state['mode'] ?? 'full') === 'price_stock' ? 'Price & Stock' : 'Full Resync';
                    $currentInfo = !empty($progress['current_product'])
                        ? ' — ' . \Illuminate\Support\Str::limit((string) $progress['current_product'], 48)
                        : '';
                    $state['message'] = "Syncing {$modeLabel} ({$state['total_checked']}/{$state['total_target']} checked){$currentInfo}";
                }
                $state = $this->saveJobState($state, $tenant);
            };

            $summary = $effectiveMode === 'price_stock'
                ? $smartSyncService->runSmartSync($limit, $tier, $force, $progressCallback)
                : $smartSyncService->runBulkFullResync(
                    $limit,
                    $tier,
                    $force,
                    $progressCallback,
                    $controlCheck,
                    $baseProcessedIds,
                    $targetProductIds
                );

            $stoppedReason = $summary['stopped_reason'] ?? $controlCheck();
            $state['provider'] = $summary['provider'] ?? $state['provider'] ?? null;
            $state['total_target'] = max($baseChecked + (int) ($summary['total_target'] ?? 0), (int) ($state['total_target'] ?? 0));
            $state['total_checked'] = $baseChecked + (int) ($summary['total_checked'] ?? 0);
            $state['successful'] = $baseSuccessful + (int) ($summary['successful'] ?? 0);
            $state['failed'] = $baseFailed + (int) ($summary['failed'] ?? 0);
            $state['skipped_cap'] = $baseSkipped + (int) ($summary['skipped_cap'] ?? 0);
            $state['api_requests_made'] = $baseApiCalls + (int) ($summary['api_requests_made'] ?? 0);
            $state['stock_changes'] = $baseStockChanges + (int) ($summary['stock_changes'] ?? 0);
            $state['price_changes'] = $basePriceChanges + (int) ($summary['price_changes'] ?? 0);
            $state['out_of_stock_detected'] = $baseOos + (int) ($summary['out_of_stock_detected'] ?? 0);
            $state['processed_product_ids'] = array_values(array_unique(array_merge(
                $baseProcessedIds,
                is_array($summary['processed_product_ids'] ?? null) ? $summary['processed_product_ids'] : []
            )));
            $state['error'] = null;

            if ($stoppedReason === 'cancelled') {
                $state['status'] = 'cancelled';
                $state['finished_at'] = now()->toIso8601String();
                $state['message'] = "Cancelled ({$state['successful']}/{$state['total_checked']} synced).";
            } elseif ($stoppedReason === 'paused') {
                $state['status'] = 'paused';
                $state['finished_at'] = null;
                $state['message'] = "Paused ({$state['successful']}/{$state['total_checked']} synced). Click Resume to continue.";
            } elseif ($stoppedReason === 'daily_cap_reached') {
                $state['status'] = 'failed';
                $state['control'] = null;
                $state['finished_at'] = now()->toIso8601String();
                $capMsg = !empty($summary['message'])
                    ? (string) $summary['message']
                    : 'Daily request cap reached. Sync skipped to protect budget.';
                $state['error'] = $capMsg;
                $state['message'] = $capMsg;
            } else {
                $state['status'] = 'completed';
                $state['control'] = null;
                $state['finished_at'] = now()->toIso8601String();
                $defaultMsg = ($state['mode'] ?? 'full') === 'price_stock'
                    ? "Price & Stock Sync completed ({$state['successful']}/{$state['total_checked']} synced)."
                    : "Full Amazon Resync completed ({$state['successful']}/{$state['total_checked']} synced).";
                $state['message'] = ($state['total_checked'] === 0 && !empty($summary['message']))
                    ? (string) $summary['message']
                    : $defaultMsg;
            }

            if ((int) ($state['total_checked'] ?? 0) > 0) {
                try {
                    $existingHistory = json_decode((string) \App\Models\SiteSetting::getValue('auto_sync_run_history', '[]', 'amazon_sync'), true);
                    if (!is_array($existingHistory)) {
                        $existingHistory = [];
                    }
                    // Replace existing entry for the same job_id (e.g. pause -> resume -> completed)
                    $existingHistory = array_values(array_filter(
                        $existingHistory,
                        fn($row) => ($row['job_id'] ?? null) !== $jobId
                    ));
                    array_unshift($existingHistory, [
                        'job_id' => $jobId,
                        'run_type' => ($state['mode'] ?? 'full') === 'price_stock' ? 'manual_price_stock' : 'manual_full_resync',
                        'status' => $state['status'],
                        'started_at' => $state['started_at'] ?? now()->toIso8601String(),
                        'finished_at' => $state['finished_at'] ?? now()->toIso8601String(),
                        'provider' => $state['provider'] ?? 'custom_scraper_api',
                        'total_checked' => (int) ($state['total_checked'] ?? 0),
                        'successful' => (int) ($state['successful'] ?? 0),
                        'failed' => (int) ($state['failed'] ?? 0),
                        'api_requests_made' => (int) ($state['api_requests_made'] ?? 0),
                        'price_changes' => (int) ($state['price_changes'] ?? 0),
                        'stock_changes' => (int) ($state['stock_changes'] ?? 0),
                        'message' => $state['message'] ?? null,
                    ]);
                    \App\Models\SiteSetting::setValue(
                        'auto_sync_run_history',
                        json_encode(array_slice($existingHistory, 0, 30), JSON_UNESCAPED_SLASHES),
                        'amazon_sync'
                    );
                } catch (\Throwable) {
                    // Never fail job completion on history persistence
                }
            }

            return $this->saveJobState($state, $tenant);
        } catch (\Throwable $e) {
            $state = $this->getLatestJobState($tenant) ?? [
                'job_id' => $jobId,
                'tenant_db' => $tenant,
            ];
            $state['status'] = 'failed';
            $state['error'] = $e->getMessage();
            $state['message'] = 'Manual sync failed: ' . $e->getMessage();
            $state['finished_at'] = now()->toIso8601String();
            $this->saveJobState($state, $tenant);

            Log::error("AmazonManualSmartSyncJobService ({$jobId}) failed: " . $e->getMessage());
            throw $e;
        } finally {
            optional($lock)->release();
        }
    }

    /**
     * Scheduler safety net: if no dedicated `queue:work` worker picked up a queued
     * manual sync job within 15 seconds, the every-minute cron scheduler runs it.
     */
    public function processNextPendingJobForScheduler(): void
    {
        if (!Storage::disk('local')->exists(self::STORAGE_DIR)) {
            return;
        }

        $originalDb = (string) config('database.connections.mysql.database');
        $files = Storage::disk('local')->files(self::STORAGE_DIR);

        foreach ($files as $file) {
            if (!str_ends_with($file, '.json')) {
                continue;
            }

            $data = json_decode((string) Storage::disk('local')->get($file), true);
            if (!is_array($data) || empty($data['job_id'])) {
                continue;
            }

            if (($data['status'] ?? '') !== 'queued') {
                continue;
            }

            $queuedTs = !empty($data['queued_at']) ? strtotime((string) $data['queued_at']) : 0;
            // Give queue:work or immediate background runner 5 seconds to pick it up first
            if ($queuedTs && (time() - $queuedTs) < 5) {
                continue;
            }

            $tenantDb = !empty($data['tenant_db']) ? (string) $data['tenant_db'] : $originalDb;

            try {
                if ($tenantDb && $tenantDb !== 'default' && $tenantDb !== (string) config('database.connections.mysql.database')) {
                    config(['database.connections.mysql.database' => $tenantDb]);
                    DB::purge('mysql');
                    DB::reconnect('mysql');
                }

                $this->processJob(
                    (string) $data['job_id'],
                    (int) ($data['limit'] ?? 20),
                    (string) ($data['tier'] ?? 'all'),
                    (bool) ($data['force'] ?? true),
                    $tenantDb,
                    (string) ($data['mode'] ?? 'full')
                );
                break; // Process one pending manual batch per scheduler tick
            } catch (\Throwable $e) {
                Log::warning("Scheduler fallback for manual Amazon Smart Sync ({$data['job_id']}) failed: " . $e->getMessage());
            } finally {
                if ($originalDb && (string) config('database.connections.mysql.database') !== $originalDb) {
                    config(['database.connections.mysql.database' => $originalDb]);
                    DB::purge('mysql');
                    DB::reconnect('mysql');
                }
            }
        }
    }

    /**
     * Immediately launch a detached CLI background process so manual sync starts
     * within ~1 second on cPanel and localhost without waiting for cron or queue:work.
     * Protected by exclusive per-tenant Cache::lock in processJob().
     */
    protected function spawnImmediateBackgroundRunner(string $jobId, string $tenantDb): bool
    {
        $phpBinary = $this->getPhpCliBinary();
        $artisanPath = base_path('artisan');
        $safeJobId = preg_replace('/[^a-zA-Z0-9_-]/', '', $jobId);
        $safeTenant = preg_replace('/[^a-zA-Z0-9_-]/', '', $tenantDb);
        if ($safeJobId === '' || $safeTenant === '') {
            return false;
        }

        $cmd = sprintf(
            '%s %s amazon:run-manual-sync %s %s',
            escapeshellarg($phpBinary),
            escapeshellarg($artisanPath),
            escapeshellarg($safeJobId),
            escapeshellarg($safeTenant)
        );

        $logFile = storage_path('logs/amazon_manual_sync_runner.log');
        $disabled = array_map('trim', explode(',', (string) (ini_get('disable_functions') ?: '')));

        try {
            if (str_starts_with(strtoupper(PHP_OS), 'WIN')) {
                if (!in_array('popen', $disabled, true) && function_exists('popen')) {
                    $winCmd = "\"{$phpBinary}\" \"{$artisanPath}\" amazon:run-manual-sync {$safeJobId} {$safeTenant}";
                    @pclose(@popen("start \"\" /B {$winCmd}", 'r'));
                    return true;
                }
            } else {
                $escapedLog = escapeshellarg($logFile);
                $bgCmd = "nohup {$cmd} >> {$escapedLog} 2>&1 < /dev/null &";
                if (!in_array('exec', $disabled, true) && function_exists('exec')) {
                    @exec($bgCmd);
                    return true;
                } elseif (!in_array('shell_exec', $disabled, true) && function_exists('shell_exec')) {
                    @shell_exec($bgCmd);
                    return true;
                } elseif (!in_array('popen', $disabled, true) && function_exists('popen')) {
                    @pclose(@popen($bgCmd, 'r'));
                    return true;
                }
            }
        } catch (\Throwable $e) {
            Log::warning("spawnImmediateBackgroundRunner ({$safeJobId}) failed: " . $e->getMessage());
        }

        return false;
    }

    /**
     * Resolve the proper PHP CLI binary executable (avoids php-fpm / lsphp on cPanel).
     */
    protected function getPhpCliBinary(): string
    {
        $phpBinary = PHP_BINARY;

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
}
