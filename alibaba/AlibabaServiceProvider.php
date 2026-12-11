<?php

namespace Alibaba;

use Alibaba\Commands\ProcessAlibabaBulkImportCommand;
use Alibaba\Commands\SyncAlibabaInventoryCommand;
use Alibaba\Services\AlibabaAuthService;
use Alibaba\Services\AlibabaImportService;
use Alibaba\Services\AlibabaInventoryService;
use Alibaba\Services\AlibabaService;
use Illuminate\Support\ServiceProvider;

class AlibabaServiceProvider extends ServiceProvider
{
    /**
     * Register application services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/Config/alibaba.php', 'alibaba');

        $this->app->singleton(AlibabaAuthService::class);
        $this->app->singleton(AlibabaService::class);
        $this->app->singleton(AlibabaImportService::class);
        $this->app->singleton(AlibabaInventoryService::class);
    }

    /**
     * Bootstrap application services.
     */
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__ . '/Routes/api.php');
        $this->loadMigrationsFrom(__DIR__ . '/Migrations');

        $this->commands([
            ProcessAlibabaBulkImportCommand::class,
            SyncAlibabaInventoryCommand::class,
        ]);
    }
}
