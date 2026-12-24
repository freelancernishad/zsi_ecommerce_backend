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
        public string $mode = 'full',
    ) {}

    public function handle(AmazonManualSmartSyncJobService $jobService): void
    {
        $originalDb = (string) config('database.connections.mysql.database');
        $switched = false;
        if ($this->tenantDb && $this->tenantDb !== 'default' && $originalDb !== $this->tenantDb) {
            config(['database.connections.mysql.database' => $this->tenantDb]);
            DB::purge('mysql');
            DB::reconnect('mysql');
            $switched = true;
        }

        try {
            $jobService->processJob(
                $this->jobId,
                $this->limit,
                $this->tier,
                $this->force,
                $this->tenantDb,
                $this->mode
            );
        } catch (\Throwable $e) {
            Log::error("RunAmazonSmartSyncJob ({$this->jobId}) failed: " . $e->getMessage());
            throw $e;
        } finally {
            if ($switched && $originalDb !== '') {
                config(['database.connections.mysql.database' => $originalDb]);
                DB::purge('mysql');
                DB::reconnect('mysql');
            }
        }
    }
}
