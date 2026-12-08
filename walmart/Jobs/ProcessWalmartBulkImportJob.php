<?php

namespace Walmart\Jobs;

use App\Services\TenantDatabaseManager;
use App\Services\TenantSettingsLoader;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessWalmartBulkImportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 900;
    public int $tries = 1;

    public string $batchId;
    public ?string $tenantDatabase;

    public function __construct(string $batchId, ?string $tenantDatabase = null)
    {
        $this->batchId = $batchId;
        $this->tenantDatabase = $tenantDatabase ?: TenantDatabaseManager::currentDatabase();
    }

    public function handle(): void
    {
        if ($this->tenantDatabase) {
            TenantDatabaseManager::switchByDomainOrDatabase(null, $this->tenantDatabase);
            TenantSettingsLoader::applyForCurrentTenant();
        }

        try {
            Artisan::call('walmart:process-bulk-import', ['batchId' => $this->batchId]);
        } catch (Throwable $e) {
            Log::error("ProcessWalmartBulkImportJob failed for batch {$this->batchId}: " . $e->getMessage());
        }
    }
}
