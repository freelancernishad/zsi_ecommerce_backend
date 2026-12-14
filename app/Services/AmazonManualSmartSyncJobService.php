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
    public function enqueue(int $limit, string $tier = 'all', bool $force = true, ?string $tenantDb = null): array
    {
        $tenant = $tenantDb ?: $this->tenantDb();
        $limit = max(1, min(200, $limit));
        $tier = in_array($tier, ['all', 'hot', 'active'], true) ? $tier : 'all';

        $existing = $this->getLatestJobState($tenant);
        if ($existing && in_array($existing['status'] ?? '', ['queued', 'running'], true)) {
            return [
                'already_running' => true,
                'job' => $existing,
            ];
        }

        $config = app(AmazonSmartSyncService::class)->getConfig();
        $jobId = 'amz-manual-' . now()->format('YmdHis') . '-' . Str::lower(Str::random(6));

        $state = [
            'job_id' => $jobId,
            'tenant_db' => $tenant,
            'status' => 'queued',
            'provider' => $config['sync_provider'] ?? 'brightdata_lightweight',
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
            'queued_at' => now()->toIso8601String(),
            'started_at' => null,
            'updated_at' => now()->toIso8601String(),
            'finished_at' => null,
            'message' => 'Queued in background. Sync will start shortly...',
            'error' => null,
        ];

        $saved = $this->saveJobState($state, $tenant);

        RunAmazonSmartSyncJob::dispatch($jobId, $limit, $tier, $force, $tenant);

        return [
            'already_running' => false,
            'job' => $saved,
        ];
    }

    /**
     * Execute the queued manual Smart Sync job under an exclusive per-tenant lock.
     */
    public function processJob(string $jobId, int $limit, string $tier = 'all', bool $force = true, ?string $tenantDb = null): array
    {
        $tenant = $tenantDb ?: $this->tenantDb();
        $lock = Cache::lock($this->lockKey($tenant), 960);

        if (!$lock->get()) {
            return $this->getLatestJobState($tenant) ?? [
                'job_id' => $jobId,
                'status' => 'running',
            ];
        }

        try {
            $state = $this->getLatestJobState($tenant);
            if ($state && ($state['job_id'] ?? '') === $jobId && in_array($state['status'] ?? '', ['completed', 'failed'], true)) {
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
                    'queued_at' => now()->toIso8601String(),
                    'started_at' => now()->toIso8601String(),
                    'finished_at' => null,
                    'message' => 'Running Amazon Smart Sync in background...',
                    'error' => null,
                ];
            } else {
                $state['status'] = 'running';
                $state['started_at'] = $state['started_at'] ?: now()->toIso8601String();
                $state['message'] = 'Running Amazon Smart Sync in background...';
                $state['error'] = null;
            }

            $state = $this->saveJobState($state, $tenant);

            $smartSyncService = app(AmazonSmartSyncService::class);
            $summary = $smartSyncService->runSmartSync(
                $limit,
                $tier,
                $force,
                function (array $progress) use (&$state, $tenant): void {
                    $state['provider'] = $progress['provider'] ?? $state['provider'] ?? null;
                    $state['total_target'] = (int) ($progress['total_target'] ?? $state['total_target']);
                    $state['total_checked'] = (int) ($progress['total_checked'] ?? 0);
                    $state['successful'] = (int) ($progress['successful'] ?? 0);
                    $state['failed'] = (int) ($progress['failed'] ?? 0);
                    $state['skipped_cap'] = (int) ($progress['skipped_cap'] ?? 0);
                    $state['api_requests_made'] = (int) ($progress['api_requests_made'] ?? 0);
                    $state['stock_changes'] = (int) ($progress['stock_changes'] ?? 0);
                    $state['price_changes'] = (int) ($progress['price_changes'] ?? 0);
                    $state['out_of_stock_detected'] = (int) ($progress['out_of_stock_detected'] ?? 0);
                    $state['message'] = "Syncing in background ({$state['total_checked']}/{$state['total_target']} checked)...";
                    $state = $this->saveJobState($state, $tenant);
                }
            );

            $state['status'] = 'completed';
            $state['provider'] = $summary['provider'] ?? $state['provider'] ?? null;
            $state['total_target'] = (int) ($summary['total_target'] ?? $summary['total_checked'] ?? $state['total_target']);
            $state['total_checked'] = (int) ($summary['total_checked'] ?? 0);
            $state['successful'] = (int) ($summary['successful'] ?? 0);
            $state['failed'] = (int) ($summary['failed'] ?? 0);
            $state['skipped_cap'] = (int) ($summary['skipped_cap'] ?? 0);
            $state['api_requests_made'] = (int) ($summary['api_requests_made'] ?? 0);
            $state['stock_changes'] = (int) ($summary['stock_changes'] ?? 0);
            $state['price_changes'] = (int) ($summary['price_changes'] ?? 0);
            $state['out_of_stock_detected'] = (int) ($summary['out_of_stock_detected'] ?? 0);
            $state['finished_at'] = now()->toIso8601String();
            $state['message'] = $summary['message']
                ?? "Amazon Smart Sync completed ({$state['successful']}/{$state['total_checked']} synced).";
            $state['error'] = null;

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
            // Give queue:work 15 seconds to pick it up first
            if ($queuedTs && (time() - $queuedTs) < 15) {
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
                    $tenantDb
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
}
