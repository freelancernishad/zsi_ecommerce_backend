<?php

use Illuminate\Support\Facades\Route;
use App\Http\Middleware\AuthenticateAdmin;
use App\Http\Controllers\Auth\Admin\AdminAuthController;
use App\Http\Controllers\Auth\Admin\AdminVerificationController;
use App\Http\Controllers\Auth\Admin\AdminPasswordResetController;

Route::prefix('auth/admin')->group(function () {
    Route::post('login', [AdminAuthController::class, 'login'])->name('admin.login')->middleware('throttle:15,1');
    Route::post('refresh', [AdminAuthController::class, 'refresh'])->middleware('throttle:15,1');
    // Logout must work even with an expired token / stale cookie.
    Route::post('logout', [AdminAuthController::class, 'logout']);

    Route::middleware(AuthenticateAdmin::class)->group(function () { // Applying admin middleware
        Route::post('register', [AdminAuthController::class, 'register'])->middleware('admin.role:super_admin');
        Route::post('session-cookie', [AdminAuthController::class, 'sessionCookie']);
        Route::get('me', [AdminAuthController::class, 'me']);
        Route::post('/profile/update', [AdminAuthController::class, 'updateProfile']);
        Route::post('/change-password', [AdminAuthController::class, 'changePassword']);
        Route::get('check-token', [AdminAuthController::class, 'checkToken']);
    });
});

Route::prefix('admin/profile')->middleware(AuthenticateAdmin::class)->group(function () {
    Route::post('/update', [AdminAuthController::class, 'updateProfile']);
    Route::post('/change-password', [AdminAuthController::class, 'changePassword']);
});

// Password reset routes
Route::middleware('throttle:15,1')->group(function () {
    Route::post('admin/password/email', [AdminPasswordResetController::class, 'sendResetLinkEmail']);
    Route::post('admin/password/reset', [AdminPasswordResetController::class, 'reset']);

    Route::post('admin/verify-otp', [AdminVerificationController::class, 'verifyOtp']);
    Route::post('admin/resend/otp', [AdminVerificationController::class, 'resendOtp']);
    Route::get('admin/email/verify/{hash}', [AdminVerificationController::class, 'verifyEmail']);
    Route::post('admin/resend/verification-link', [AdminVerificationController::class, 'resendVerificationLink']);
});
