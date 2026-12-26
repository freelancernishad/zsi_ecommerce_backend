<?php

namespace App\Jobs\Middleware;

use App\Services\TenantDatabaseManager;

/**
 * One worker handles the jobs of all stores: run each job with the database and settings of its
 * own store, then go back, so that nothing of this store is left for the next job.
 */
final class RunInStoreDatabase
{
    public function __construct(private readonly ?string $database)
    {
    }

    public function handle(object $job, callable $next): mixed
    {
        return TenantDatabaseManager::runInDatabase($this->database, fn () => $next($job), true);
    }
}
