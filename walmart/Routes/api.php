<?php

use App\Http\Middleware\AuthenticateAdmin;
use Illuminate\Support\Facades\Route;
use Walmart\Controllers\WalmartController;

Route::prefix('api/admin/walmart')->middleware([AuthenticateAdmin::class, 'admin.role:admin,super_admin'])->group(function () {
    Route::get('/settings', [WalmartController::class, 'getSettings']);
    Route::post('/settings', [WalmartController::class, 'updateSettings'])->middleware('admin.role:super_admin');
    Route::get('/status', [WalmartController::class, 'status']);
    Route::post('/test-connection', [WalmartController::class, 'testConnection']);
    Route::get('/stores', [WalmartController::class, 'nearbyStores']);
    Route::get('/categories', [WalmartController::class, 'categories']);

    Route::get('/search', [WalmartController::class, 'search']);
    Route::get('/preview', [WalmartController::class, 'preview']);
    Route::get('/product/{itemId}', [WalmartController::class, 'detail']);

    Route::post('/import', [WalmartController::class, 'import']);
    Route::post('/bulk-import', [WalmartController::class, 'bulkImport']);
    Route::get('/bulk-import-batches', [WalmartController::class, 'getBulkImportBatches']);
    Route::get('/bulk-import-status/{batchId}', [WalmartController::class, 'getBulkImportStatus']);
    Route::post('/process-batch/{batchId}', [WalmartController::class, 'processBatch']);
    Route::post('/retry-batch/{batchId}', [WalmartController::class, 'processBatch']);
    Route::post('/sync-product/{productId}', [WalmartController::class, 'syncProduct']);
});
