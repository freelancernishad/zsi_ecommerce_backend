<?php

namespace Amazon;

use Illuminate\Support\ServiceProvider;

class AmazonServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Merge module configuration
        $this->mergeConfigFrom(
            __DIR__ . '/Config/amazon.php',
            'amazon'
        );

        // Bind Services as Singletons
        $this->app->singleton(Services\AmazonScraperService::class, function ($app) {
            return new Services\AmazonScraperService();
        });

        $this->app->singleton(Services\AmazonImportService::class, function ($app) {
            return new Services\AmazonImportService($app->make(Services\AmazonScraperService::class));
        });

        $this->app->singleton(Services\AmazonDatasetImportService::class, function () {
            return new Services\AmazonDatasetImportService();
        });

        $this->app->singleton(Services\AmazonCustomScraperService::class, function ($app) {
            return new Services\AmazonCustomScraperService($app->make(Services\AmazonImportService::class));
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Load Module Routes
        $this->loadRoutesFrom(__DIR__ . '/Routes/api.php');
        $this->loadRoutesFrom(__DIR__ . '/Routes/dataset.php');
        $this->loadRoutesFrom(__DIR__ . '/Routes/scraper_api.php');

        // Load Module Database Migrations
        $this->loadMigrationsFrom(__DIR__ . '/Migrations');

        // Register Console Commands
        $this->commands([
            Commands\ProcessAmazonBulkImportCommand::class,
            Commands\RestoreMultiDimAmazonStockCommand::class,
        ]);
    }
}
