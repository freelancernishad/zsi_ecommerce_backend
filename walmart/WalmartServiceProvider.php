<?php

namespace Walmart;

use Illuminate\Support\ServiceProvider;
use Walmart\Commands\ProcessWalmartBulkImportCommand;
use Walmart\Commands\SyncWalmartInventoryCommand;
use Walmart\Services\WalmartApiService;
use Walmart\Services\WalmartAuthService;
use Walmart\Services\WalmartImageService;
use Walmart\Services\WalmartImportService;
use Walmart\Services\WalmartInventoryService;
use Walmart\Services\WalmartProductService;
use Walmart\Services\WalmartVariantService;

class WalmartServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/Config/walmart.php', 'walmart');

        $this->app->singleton(WalmartAuthService::class);
        $this->app->singleton(WalmartApiService::class);
        $this->app->singleton(WalmartProductService::class);
        $this->app->singleton(WalmartImageService::class);
        $this->app->singleton(WalmartVariantService::class);
        $this->app->singleton(WalmartImportService::class);
        $this->app->singleton(WalmartInventoryService::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__ . '/Routes/api.php');
        $this->loadMigrationsFrom(__DIR__ . '/Migrations');

        $this->commands([
            ProcessWalmartBulkImportCommand::class,
            SyncWalmartInventoryCommand::class,
        ]);
    }
}
