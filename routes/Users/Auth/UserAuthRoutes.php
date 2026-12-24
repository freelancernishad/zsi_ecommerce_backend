<?php


use Illuminate\Support\Facades\Route;
use App\Http\Middleware\AuthenticateUser;
use App\Http\Controllers\Auth\User\AuthUserController;
use App\Http\Controllers\Auth\User\VerificationController;
use App\Http\Controllers\Auth\User\UserPasswordResetController;


Route::prefix('auth/user')->group(function () {
    Route::middleware('throttle:15,1')->group(function () {
        Route::post('login', [AuthUserController::class, 'login'])->name('login');
        Route::post('login/google', [AuthUserController::class, 'login']);
        Route::post('login/apple', [AuthUserController::class, 'login']);
        Route::post('register', [AuthUserController::class, 'register']);
        Route::post('refresh', [AuthUserController::class, 'refresh']);
        Route::post('impersonate/exchange', [AuthUserController::class, 'impersonationExchange']);
    });

    // Logout must work even with an expired token / stale cookie.
    Route::post('logout', [AuthUserController::class, 'logout']);

    Route::middleware(AuthenticateUser::class)->group(function () { // Applying user middleware
        Route::post('session-cookie', [AuthUserController::class, 'sessionCookie']);
        Route::get('me', [AuthUserController::class, 'me']);
        Route::post('change-password', [AuthUserController::class, 'changePassword']);
        Route::get('check-token', [AuthUserController::class, 'checkToken']);
    });
});


// Password reset routes
Route::middleware('throttle:15,1')->group(function () {
    Route::post('user/password/email', [UserPasswordResetController::class, 'sendResetLinkEmail']);
    Route::post('user/password/reset', [UserPasswordResetController::class, 'reset']);
    Route::post('user/password/otp/send', [UserPasswordResetController::class, 'sendOtp']);
    Route::post('user/password/otp/verify', [UserPasswordResetController::class, 'verifyOtp']);
    Route::post('user/password/otp/reset', [UserPasswordResetController::class, 'verifyOtpAndReset']);

    Route::post('/verify-otp', [VerificationController::class, 'verifyOtp']);
    Route::post('/resend/otp', [VerificationController::class, 'resendOtp']);
    Route::get('/email/verify/{hash}', [VerificationController::class, 'verifyEmail']);
    Route::post('/resend/verification-link', [VerificationController::class, 'resendVerificationLink']);
});
