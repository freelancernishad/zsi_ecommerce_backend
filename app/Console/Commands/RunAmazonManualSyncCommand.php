<?php

namespace App\Console\Commands;

use App\Services\AmazonManualSmartSyncJobService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class RunAmazonManualSyncCommand extends Command
{
    protected $signature = 'amazon:run-manual-sync
                            {jobId : The manual sync job ID}
                            {tenantDb : The tenant MySQL database name}';

    protected $description = 'Immediately run a queued Manual Amazon Smart Sync background job for a specific tenant.';

    public function handle(AmazonManualSmartSyncJobService $manualJobService): int
    {
        @set_time_limit(0);
        @ini_set('max_execution_time', '0');

        $jobId = trim((string) $this->argument('jobId'));
        $tenantDb = trim((string) $this->argument('tenantDb'));
        $originalDb = (string) config('database.connections.mysql.database');

        try {
            if ($tenantDb !== '' && $tenantDb !== 'default' && $tenantDb !== $originalDb) {
                config(['database.connections.mysql.database' => $tenantDb]);
                DB::purge('mysql');
                DB::reconnect('mysql');
            }

            $state = $manualJobService->getLatestJobState($tenantDb ?: $originalDb);
            if (!$state || ($state['job_id'] ?? '') !== $jobId) {
                $this->warn("Manual sync job {$jobId} not found for tenant {$tenantDb}.");
                return self::SUCCESS;
            }

            if (($state['status'] ?? '') !== 'queued') {
                $this->info("Manual sync job {$jobId} is already in status: " . ($state['status'] ?? 'unknown'));
                return self::SUCCESS;
            }

            $manualJobService->processJob(
                $jobId,
                (int) ($state['limit'] ?? 20),
                (string) ($state['tier'] ?? 'all'),
                (bool) ($state['force'] ?? true),
                $tenantDb ?: $originalDb,
                (string) ($state['mode'] ?? 'full')
            );

            return self::SUCCESS;
        } catch (\Throwable $e) {
            Log::error("amazon:run-manual-sync ({$jobId} / {$tenantDb}) failed: " . $e->getMessage());
            $this->error($e->getMessage());
            return self::FAILURE;
        } finally {
            if ($originalDb !== '' && (string) config('database.connections.mysql.database') !== $originalDb) {
                config(['database.connections.mysql.database' => $originalDb]);
                DB::purge('mysql');
                DB::reconnect('mysql');
            }
        }
    }
}
