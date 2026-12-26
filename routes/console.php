<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('tenants:migrate {--tenant= : Specific tenant database name (e.g. goldenmarkstore_db)} {--path= : Specific migration path} {--seed : Seed the database with records}', function () {
    $tenantDomains = config('tenants.domains', []);
    $dbNames = array_unique(array_values($tenantDomains));

    $targetTenant = $this->option('tenant');
    if ($targetTenant) {
        $dbNames = array_filter($dbNames, fn($db) => $db === $targetTenant || \Illuminate\Support\Str::contains($db, $targetTenant));
        if (empty($dbNames)) {
            $this->error("✗ No matching tenant database found for: {$targetTenant}");
            return;
        }
    }

    foreach ($dbNames as $dbName) {
        $this->info("--------------------------------------------------");
        $this->info("Running migrations for tenant DB: {$dbName}");
        $this->info("--------------------------------------------------");

        try {
            $options = ['--database' => 'mysql', '--force' => true];
            if ($path = $this->option('path')) {
                $options['--path'] = $path;
            }
            if ($this->option('seed')) {
                $options['--seed'] = true;
            }

            \App\Services\TenantDatabaseManager::runInDatabase($dbName, fn () => $this->call('migrate', $options));
            $this->info("✓ Successfully migrated tenant DB: {$dbName}\n");
        } catch (\Exception $e) {
            $this->error("✗ Failed to migrate {$dbName}: " . $e->getMessage() . "\n");
        }
    }
})->purpose('Run database migrations across all or specific configured tenant databases');

// Schedule automatic processing of pending CJ & Amazon bulk imports
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

// The "still running" locks of the tasks below. The default cache lives in the database of the store
// that is selected at that moment; a task that changes the store would never release its own lock.
Schedule::useCache('file');

Schedule::call(function () {
    $shouldProcess = function (string $file, ?array $data): bool {
        if (!$data || empty($data['batch_id'])) {
            return false;
        }
        $status = $data['status'] ?? '';
        if ($status === 'pending') {
            return true;
        }
        // Recover stale in_progress batches stuck for > 3 minutes with no recent update
        if ($status === 'in_progress' && empty($data['completed_at'])) {
            $lastMod = Storage::disk('local')->lastModified($file);
            if ($lastMod && (time() - $lastMod) > 180) {
                return true;
            }
        }
        return false;
    };

    // Process pending/stale CJ imports
    $cjFiles = Storage::disk('local')->files('cj_imports');
    foreach ($cjFiles as $file) {
        if (str_ends_with($file, '.json')) {
            $data = json_decode(Storage::disk('local')->get($file), true);
            if ($shouldProcess($file, $data)) {
                Artisan::call('cj:process-bulk-import', ['batchId' => $data['batch_id']]);
                break;
            }
        }
    }

    // Process pending/stale Amazon imports
    $amzFiles = Storage::disk('local')->files('amazon_imports');
    foreach ($amzFiles as $file) {
        if (str_ends_with($file, '.json')) {
            $data = json_decode(Storage::disk('local')->get($file), true);
            if ($shouldProcess($file, $data)) {
                Artisan::call('amazon:process-bulk-import', ['batchId' => $data['batch_id']]);
                break;
            }
        }
    }

    // Process pending/stale AliExpress imports
    $aliFiles = Storage::disk('local')->files('aliexpress_imports');
    foreach ($aliFiles as $file) {
        if (str_ends_with($file, '.json')) {
            $data = json_decode(Storage::disk('local')->get($file), true);
            if ($shouldProcess($file, $data)) {
                Artisan::call('aliexpress:process-bulk-import', ['batchId' => $data['batch_id']]);
                break;
            }
        }
    }

    // Process pending/stale Walmart imports
    $wmtFiles = Storage::disk('local')->files('walmart_imports');
    foreach ($wmtFiles as $file) {
        if (str_ends_with($file, '.json')) {
            $data = json_decode(Storage::disk('local')->get($file), true);
            if ($data && !empty($data['batch_id']) && (($data['status'] ?? '') === 'pending' || (($data['status'] ?? '') === 'processing' && empty($data['completed_at']) && (time() - (int) Storage::disk('local')->lastModified($file)) > 180))) {
                Artisan::call('walmart:process-bulk-import', ['batchId' => $data['batch_id']]);
                break;
            }
        }
    }

    // Alibaba imports that no worker picked up, or that stopped halfway. Batches older than a day are
    // left alone: nobody expects those products any more.
    foreach (Storage::disk('local')->files('alibaba_imports') as $file) {
        $data = str_ends_with($file, '.json') ? json_decode((string) Storage::disk('local')->get($file), true) : null;
        if (!empty($data['batch_id']) && in_array($data['status'] ?? '', ['pending', 'processing'], true)
            && ($age = time() - (int) Storage::disk('local')->lastModified($file)) > 180 && $age < 86400) {
            Artisan::call('alibaba:process-bulk-import', ['batchId' => $data['batch_id']]);
            break;
        }
    }

    // Process queued or worker-restarted Amazon variant sync continuation jobs
    app(\App\Services\AmazonVariantSyncJobService::class)->processNextPendingJobForScheduler();

    // Process queued Manual Amazon Smart Sync batches (fallback if queue:work is not running)
    app(\App\Services\AmazonManualSmartSyncJobService::class)->processNextPendingJobForScheduler();
})->everyMinute()->name('process-pending-bulk-imports')->withoutOverlapping(60);

// Queue worker for the background jobs of all stores (bulk e-mail, imports). It ends when nothing is
// waiting and starts again within a minute, so the server needs no other set-up than this scheduler.
Schedule::command('queue:work database --stop-when-empty --max-time=600')
    ->everyMinute()
    ->when(fn () => config('queue.default') === 'database')
    ->withoutOverlapping(30)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/queue_worker.log'))
    ->name('queue-worker');

// Automatic Supplier Inventory, Stock & Variant Sync (Checks hourly, runs according to configured frequency)
Schedule::command('inventory:sync --all-tenants')
    ->hourly()
    ->withoutOverlapping(360)
    ->appendOutputTo(storage_path('logs/inventory_sync.log'))
    ->name('auto-sync-supplier-inventory');

// Dedicated Cost-Optimized Amazon Smart Sync (Checks hourly, respects its own frequency, tiers & daily cap)
Schedule::command('amazon:smart-sync --all-tenants')
    ->hourly()
    ->withoutOverlapping(360)
    ->appendOutputTo(storage_path('logs/amazon_smart_sync.log'))
    ->name('auto-amazon-smart-sync');

// Walmart Retail Inventory & Price Sync (Checks hourly, runs only when enabled per tenant)
Schedule::command('walmart:sync-inventory --all-tenants')
    ->hourly()
    ->withoutOverlapping(360)
    ->appendOutputTo(storage_path('logs/walmart_inventory_sync.log'))
    ->name('auto-sync-walmart-inventory');

// Automatically index visual image signatures for newly imported/published products across all tenant DBs
Schedule::command('products:index-image-signatures --all-tenants')
    ->everyThirtyMinutes()
    ->withoutOverlapping(360)
    ->appendOutputTo(storage_path('logs/image_signature_index.log'))
    ->name('auto-index-product-image-signatures');

// Stripe charge <-> order reconciliation safety net (#13)
Schedule::command('orders:reconcile-stripe --all-tenants --fix')
    ->dailyAt('03:30')
    ->withoutOverlapping(360)
    ->appendOutputTo(storage_path('logs/stripe_reconcile.log'))
    ->name('reconcile-stripe-orders');



