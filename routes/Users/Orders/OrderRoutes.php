<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\User\Orders\OrderController;
use App\Http\Controllers\User\Orders\ReturnController;

Route::prefix('user/orders')->group(function () {
    Route::middleware('auth:api')->get('/', [OrderController::class, 'index']);
    Route::get('/{id}', [OrderController::class, 'show']);
    Route::post('/place-order', [OrderController::class, 'placeOrder']);
});

Route::prefix('user/returns')->middleware('auth:api')->group(function () {
    Route::get('/', [ReturnController::class, 'index']);
    Route::post('/', [ReturnController::class, 'store']);
});
