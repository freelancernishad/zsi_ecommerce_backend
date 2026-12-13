<?php

use Amazon\Controllers\AmazonScraperApiController;
use App\Http\Middleware\AuthenticateAdmin;
use Illuminate\Support\Facades\Route;

Route::prefix('api/admin/amazon/scraper-api')->middleware(AuthenticateAdmin::class)->group(function () {
    Route::get('/health', [AmazonScraperApiController::class, 'health']);
    Route::get('/search', [AmazonScraperApiController::class, 'search']);
    Route::post('/preview', [AmazonScraperApiController::class, 'preview']);
    Route::post('/enrich-variants', [AmazonScraperApiController::class, 'enrichVariants']);
    Route::post('/import', [AmazonScraperApiController::class, 'import']);
    Route::post('/bulk-sync', [AmazonScraperApiController::class, 'bulkSync']);
});
