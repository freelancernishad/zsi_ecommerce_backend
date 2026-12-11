<?php

use Alibaba\Controllers\AlibabaController;
use App\Http\Middleware\AuthenticateAdmin;
use Illuminate\Support\Facades\Route;

Route::prefix('api/admin/alibaba')->middleware(AuthenticateAdmin::class)->group(function () {
    Route::get('/settings', [AlibabaController::class, 'getSettings']);
    Route::post('/settings', [AlibabaController::class, 'updateSettings']);
    Route::get('/status', [AlibabaController::class, 'status']);
    Route::post('/test-connection', [AlibabaController::class, 'testConnection']);

    Route::get('/oauth-url', [AlibabaController::class, 'oauthUrl']);
    Route::post('/exchange-token', [AlibabaController::class, 'exchangeToken']);
    Route::post('/refresh-token', [AlibabaController::class, 'refreshToken']);

    Route::get('/search', [AlibabaController::class, 'search']);
    Route::get('/parse', [AlibabaController::class, 'parse']);
    Route::get('/product/{productId}', [AlibabaController::class, 'detail']);
    Route::get('/inventory/{productId}', [AlibabaController::class, 'inventory']);
    Route::get('/recommendations/{productId}', [AlibabaController::class, 'recommendations']);

    Route::post('/orders/create', [AlibabaController::class, 'createOrder']);
    Route::get('/orders/{tradeId}/tracking', [AlibabaController::class, 'orderTracking']);

    Route::post('/import', [AlibabaController::class, 'import']);
    Route::post('/bulk-import', [AlibabaController::class, 'bulkImport']);
    Route::get('/bulk-import-batches', [AlibabaController::class, 'getBulkImportBatches']);
    Route::get('/bulk-import-status/{batchId}', [AlibabaController::class, 'getBulkImportStatus']);
    Route::post('/process-batch/{batchId}', [AlibabaController::class, 'processBatch']);
    Route::post('/sync-product/{productId}', [AlibabaController::class, 'syncProduct']);
});
