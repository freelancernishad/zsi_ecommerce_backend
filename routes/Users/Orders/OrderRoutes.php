<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\User\Orders\OrderController;
use App\Http\Controllers\User\Orders\ReturnController;
use App\Http\Middleware\AuthenticateUser;

Route::prefix('user/orders')->group(function () {
    Route::middleware(AuthenticateUser::class)->get('/', [OrderController::class, 'index']);
    Route::middleware(\App\Http\Middleware\OptionalAuthenticateUser::class)->group(function () {
        Route::get('/{id}', [OrderController::class, 'show'])->middleware('throttle:20,1');
        // Per visitor: 10 a minute and 30 an hour. The third value gives the hour its own counter.
        Route::post('/place-order', [OrderController::class, 'placeOrder'])
            ->middleware(['throttle:10,1', 'throttle:30,60,place-order-hour']);
        Route::post('/{id}/confirm-payment', [OrderController::class, 'confirmPayment'])->middleware('throttle:20,1');
    });
});

Route::prefix('user/returns')->middleware(AuthenticateUser::class)->group(function () {
    Route::get('/', [ReturnController::class, 'index']);
    Route::post('/', [ReturnController::class, 'store']);
});
