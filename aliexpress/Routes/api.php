<?php

use Illuminate\Support\Facades\Route;
use App\Http\Middleware\AuthenticateAdmin;
use AliExpress\Controllers\AliExpressController;

Route::prefix('api/admin/aliexpress')->middleware([AuthenticateAdmin::class, 'admin.role:admin,super_admin'])->group(function () {
    Route::get('/status', [AliExpressController::class, 'status']);
    Route::get('/oauth-url', [AliExpressController::class, 'oauthUrl'])->middleware('admin.role:super_admin');
    Route::post('/exchange-token', [AliExpressController::class, 'exchangeToken'])->middleware('admin.role:super_admin');
    Route::post('/refresh-token', [AliExpressController::class, 'refreshToken'])->middleware('admin.role:super_admin');
    Route::get('/categories', [AliExpressController::class, 'categories']);
    Route::get('/search', [AliExpressController::class, 'search']);
    Route::get('/parse', [AliExpressController::class, 'parse']);
    Route::get('/product/{productId}', [AliExpressController::class, 'detail']);
    Route::post('/import', [AliExpressController::class, 'import']);
    Route::post('/bulk-import', [AliExpressController::class, 'bulkImport']);
    Route::get('/bulk-import-batches', [AliExpressController::class, 'getBulkImportBatches']);
    Route::get('/bulk-import-status/{batchId}', [AliExpressController::class, 'getBulkImportStatus']);
    Route::post('/process-batch/{batchId}', [AliExpressController::class, 'processBatch']);
});
