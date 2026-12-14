<?php

namespace App\Jobs;

use App\Services\AmazonManualSmartSyncJobService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Background queue job for Admin "Manual Smart Sync Trigger".
 * Executes AmazonSmartSyncService::runSmartSync() asynchronously so web requests
 * return immediately without hitting PHP/Nginx/Cloudflare HTTP timeouts.
 */
class RunAmazonSmartSyncJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 960;

    public function __construct(
        public string $jobId,
        public int $limit,
        public string $tier = 'all',
        public bool $force = true,
        public ?string $tenantDb = null,
    ) {}

    public function handle(AmazonManualSmartSyncJobService $jobService): void
    {
        if ($this->tenantDb && $this->tenantDb !== 'default') {
            $currentDb = (string) config('database.connections.mysql.database');
            if ($currentDb !== $this->tenantDb) {
                config(['database.connections.mysql.database' => $this->tenantDb]);
                DB::purge('mysql');
                DB::reconnect('mysql');
            }
        }

        try {
            $jobService->processJob(
                $this->jobId,
                $this->limit,
                $this->tier,
                $this->force,
                $this->tenantDb
            );
        } catch (\Throwable $e) {
            Log::error("RunAmazonSmartSyncJob ({$this->jobId}) failed: " . $e->getMessage());
            throw $e;
        }
    }
}
