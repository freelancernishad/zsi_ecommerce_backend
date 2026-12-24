<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\User\Orders\OrderController;
use App\Http\Controllers\User\Orders\ReturnController;
use App\Http\Middleware\AuthenticateUser;

Route::prefix('user/orders')->group(function () {
    Route::middleware(AuthenticateUser::class)->get('/', [OrderController::class, 'index']);
    Route::middleware(\App\Http\Middleware\OptionalAuthenticateUser::class)->group(function () {
        Route::get('/{id}', [OrderController::class, 'show']);
        Route::post('/place-order', [OrderController::class, 'placeOrder']);
        Route::post('/{id}/confirm-payment', [OrderController::class, 'confirmPayment']);
    });
});

Route::prefix('user/returns')->middleware(AuthenticateUser::class)->group(function () {
    Route::get('/', [ReturnController::class, 'index']);
    Route::post('/', [ReturnController::class, 'store']);
});
