<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\v1\Admin\PosController;
use App\Http\Middleware\AuthenticateAdmin;

Route::prefix('admin/pos')->middleware(AuthenticateAdmin::class)->group(function () {
    Route::get('/scan', [PosController::class, 'scanBarcode']);
    Route::get('/products', [PosController::class, 'getProducts']);
    Route::post('/orders', [PosController::class, 'createOrder']);
    Route::post('/tax-preview', [PosController::class, 'taxPreview']);
    Route::get('/shift-summary', [PosController::class, 'getShiftSummary']);
});

// Legacy v1 alias kept for backwards compatibility with older POS clients.
Route::prefix('v1/admin/pos')->middleware(AuthenticateAdmin::class)->group(function () {
    Route::get('/scan', [PosController::class, 'scanBarcode']);
    Route::get('/products', [PosController::class, 'getProducts']);
    Route::post('/orders', [PosController::class, 'createOrder']);
    Route::post('/tax-preview', [PosController::class, 'taxPreview']);
    Route::get('/shift-summary', [PosController::class, 'getShiftSummary']);
});
