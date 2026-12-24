<?php

namespace Walmart\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;
use Walmart\Services\WalmartAuthService;
use Walmart\Services\WalmartInventoryService;

class SyncWalmartInventoryCommand extends Command
{
    protected $signature = 'walmart:sync-inventory
        {--limit=0 : Maximum number of products to sync per database (0 = use configured batch size)}
        {--all-tenants : Run across all configured tenant databases}
        {--database= : Run on a specific tenant database name}
        {--force : Run even if auto-sync is disabled or frequency interval has not elapsed}';

    protected $description = 'Synchronize inventory availability and pricing for imported Walmart products across tenants';

    public function handle(WalmartAuthService $authService, WalmartInventoryService $inventoryService): int
    {
        @set_time_limit(0);

        $limit = max(0, (int) $this->option('limit'));
        $allTenants = (bool) $this->option('all-tenants');
        $specificDb = trim((string) ($this->option('database') ?? ''));
        $forced = (bool) $this->option('force');

        $defaultDriver = (string) Config::get('database.default', 'mysql');
        $originalDb = (string) Config::get('database.connections.mysql.database', '');

        $existingDatabases = [];
        if ($defaultDriver === 'mysql') {
            $existingDatabases = collect(DB::select('SHOW DATABASES'))
                ->map(fn ($row) => array_values((array) $row)[0] ?? null)
                ->filter()
                ->flip()
                ->all();
        }

        if ($specificDb !== '') {
            $targetDbs = [$specificDb];
        } elseif ($allTenants && $defaultDriver === 'mysql') {
            $targetDbs = array_values(array_unique(array_filter(array_merge(
                array_values(config('tenants.domains', [])),
                [config('tenants.fallback'), $originalDb]
            ))));
        } else {
            $targetDbs = [$originalDb ?: 'default'];
        }

        try {
            foreach ($targetDbs as $dbName) {
                if ($defaultDriver === 'mysql') {
                    if (!isset($existingDatabases[$dbName])) {
                        $this->warn("[{$dbName}] Skipping (database does not exist).");
                        continue;
                    }
                    Config::set('database.connections.mysql.database', $dbName);
                    DB::purge('mysql');
                    DB::reconnect('mysql');
                }

                if (!Schema::hasTable('products') || !Schema::hasColumn('products', 'is_walmart_product')) {
                    $this->warn("[{$dbName}] Skipping (Walmart product columns not found).");
                    continue;
                }

                $cfg = $authService->getConfiguration();
                if (!$forced && (empty($cfg['api_enabled']) || empty($cfg['auto_sync_enabled']))) {
                    $this->info("[{$dbName}] Walmart auto-sync is disabled; skipping.");
                    continue;
                }

                if (!$forced && !empty($cfg['last_sync_at'])) {
                    $freqHours = max(1, (int) ($cfg['sync_frequency_hours'] ?? 6));
                    // Carbon 3 returns a signed value: always measure from the past to now.
                    $hoursPassed = (int) floor(Carbon::parse($cfg['last_sync_at'])->diffInHours(now()));
                    if ($hoursPassed < $freqHours) {
                        $this->info("[{$dbName}] Frequency {$freqHours}h not elapsed ({$hoursPassed}h passed); skipping.");
                        continue;
                    }
                }

                try {
                    $effectiveLimit = $limit > 0 ? $limit : (int) ($cfg['sync_batch_size'] ?? 50);
                    $summary = $inventoryService->syncBatch($effectiveLimit, ['_trigger' => 'cron']);
                    $this->info("[{$dbName}] Walmart sync complete. Checked: {$summary['total_checked']}, Success: {$summary['successful']}, Failed: {$summary['failed']}");
                } catch (Throwable $e) {
                    $this->error("[{$dbName}] Walmart sync failed: " . $e->getMessage());
                }
            }
        } finally {
            if ($defaultDriver === 'mysql' && $originalDb !== '') {
                Config::set('database.connections.mysql.database', $originalDb);
                DB::purge('mysql');
                DB::reconnect('mysql');
            }
        }

        return Command::SUCCESS;
    }
}
