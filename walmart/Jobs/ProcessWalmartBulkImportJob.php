<?php

namespace Walmart\Jobs;

use App\Jobs\Middleware\RunInStoreDatabase;
use App\Services\TenantDatabaseManager;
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

    public function middleware(): array
    {
        return [new RunInStoreDatabase($this->tenantDatabase)];
    }

    public function handle(): void
    {
        try {
            Artisan::call('walmart:process-bulk-import', ['batchId' => $this->batchId]);
        } catch (Throwable $e) {
            Log::error("ProcessWalmartBulkImportJob failed for batch {$this->batchId}: " . $e->getMessage());
        }
    }
}
