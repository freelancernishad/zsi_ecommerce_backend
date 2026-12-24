<?php

use Amazon\Controllers\AmazonDatasetImportController;
use App\Http\Middleware\AuthenticateAdmin;
use Illuminate\Support\Facades\Route;

Route::prefix('api/admin/amazon/dataset')->middleware([AuthenticateAdmin::class, 'admin.role:admin,super_admin'])->group(function () {
    Route::get('/config', [AmazonDatasetImportController::class, 'config']);
    Route::post('/preview', [AmazonDatasetImportController::class, 'preview']);
    Route::post('/preview/start', [AmazonDatasetImportController::class, 'startPreview']);
    Route::get('/preview/status/{jobId}', [AmazonDatasetImportController::class, 'previewStatus']);
    Route::post('/enrich-variant', [AmazonDatasetImportController::class, 'enrichVariant']);
    Route::post('/import', [AmazonDatasetImportController::class, 'import']);
});
