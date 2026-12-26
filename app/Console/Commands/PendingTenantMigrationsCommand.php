<?php

namespace App\Console\Commands;

use App\Services\TenantDatabaseManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Shows which database updates each store still needs. Changes nothing without --run. */
class PendingTenantMigrationsCommand extends Command
{
    protected $signature = 'tenants:pending
        {--run : Run the missing updates, store after store, and stop at the first error}
        {--path= : Only the migrations in this folder}';

    protected $description = 'Show (and with --run, run) the missing migrations of every configured store database';

    public function handle(): int
    {
        $original = config('database.connections.mysql.database');
        $open = 0;

        try {
            foreach (TenantDatabaseManager::allowedDatabases() as $database) {
                config(['database.connections.mysql.database' => $database]);
                DB::purge('mysql');

                try {
                    $pending = $this->pending();
                } catch (Throwable $e) {
                    if (str_contains($e->getMessage(), 'Unknown database')) {
                        $this->warn("{$database}: skipped, this database does not exist on this server.");
                        continue;
                    }
                    throw $e;
                }

                $this->line("<info>{$database}</info>: " . ($pending ? count($pending) . ' missing' : 'up to date'));
                foreach ($pending as $name) {
                    $this->line("  {$name}");
                }

                if ($pending && $this->option('run')) {
                    $options = ['--database' => 'mysql', '--force' => true];
                    if ($this->option('path')) {
                        $options['--path'] = $this->option('path');
                    }
                    if ($this->call('migrate', $options) !== 0) {
                        throw new \RuntimeException('The migration did not finish.');
                    }
                } else {
                    $open += count($pending);
                }
            }
        } catch (Throwable $e) {
            $this->error("Stopped at {$database}: " . $e->getMessage());
            $this->line('The stores after it were not touched. Fix the error and start the command again.');

            return self::FAILURE;
        } finally {
            config(['database.connections.mysql.database' => $original]);
            DB::purge('mysql');
        }

        if ($open) {
            $this->line('Nothing was changed. Make a backup of every store, then start the command again with --run.');
        }

        return self::SUCCESS;
    }

    /** @return string[] */
    private function pending(): array
    {
        $migrator = app('migrator');
        $paths = $this->option('path')
            ? [base_path($this->option('path'))]
            : array_merge([database_path('migrations')], $migrator->paths());

        return $migrator->usingConnection('mysql', function () use ($migrator, $paths) {
            $repository = $migrator->getRepository();
            $ran = $repository->repositoryExists() ? $repository->getRan() : [];

            return array_values(array_diff(array_keys($migrator->getMigrationFiles($paths)), $ran));
        });
    }
}
