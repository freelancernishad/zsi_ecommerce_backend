<?php

namespace App\Jobs;

use App\Services\AmazonVariantSyncJobService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Resumable, idempotent background job that completes deferred Amazon product variants
 * after an admin "Sync Now" request returns its fast partial/queued response.
 */
class CompleteAmazonVariantSyncJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 120;

    public function __construct(
        public int $productId,
        public ?string $tenantDb = null,
    ) {}

    public function handle(AmazonVariantSyncJobService $jobService): void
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
            $state = $jobService->processNextBatch($this->productId, $this->tenantDb, 12, 35.0);
            if ($state && !empty($state['pending_variant_ids']) && in_array($state['status'] ?? '', ['queued', 'running'], true)) {
                // Re-dispatch cleanly in small resumable chunks so worker restarts never lose progress
                self::dispatch($this->productId, $this->tenantDb)->delay(now()->addSeconds(2));
            }
        } catch (\Throwable $e) {
            Log::warning("CompleteAmazonVariantSyncJob failed for product #{$this->productId}: " . $e->getMessage());
            throw $e;
        }
    }
}
