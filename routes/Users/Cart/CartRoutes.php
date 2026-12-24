<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\User\Cart\CartController;
use App\Http\Middleware\AuthenticateUser;

Route::prefix('user/cart')->middleware(AuthenticateUser::class)->group(function () {
    Route::get('/', [CartController::class, 'index']);
    Route::post('/add', [CartController::class, 'addToCart']);
    Route::post('/sync', [CartController::class, 'syncCart']);
    Route::put('/{id}', [CartController::class, 'updateQuantity']);
    Route::delete('/{id}', [CartController::class, 'removeFromCart']);
    Route::delete('/', [CartController::class, 'clearCart']);
});

Route::post('/user/cart/coupons/validate', [\App\Http\Controllers\User\Cart\UserCouponController::class, 'validateCoupon'])
    ->middleware([\App\Http\Middleware\OptionalAuthenticateUser::class, 'throttle:15,1']);

// Public on purpose: guest checkout must sync stock too. Read-only, no cart mutation.
Route::post('/user/cart/stock-check', [CartController::class, 'stockCheck'])
    ->middleware('throttle:30,1');
