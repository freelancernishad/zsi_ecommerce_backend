<?php

use Illuminate\Support\Facades\Route;
use App\Http\Middleware\AuthenticateAdmin;
use App\Http\Controllers\Common\Blogs\BlogAuthor\BlogAuthorController;

Route::prefix('admin')->group(function () {
    Route::middleware(AuthenticateAdmin::class)->group(function () {
        Route::prefix('blogs/authors')->group(function () {
            Route::get('/', [BlogAuthorController::class, 'index']);
            Route::post('/', [BlogAuthorController::class, 'store']);
            Route::get('/{id}', [BlogAuthorController::class, 'show']);
            Route::put('/{id}', [BlogAuthorController::class, 'update']);
            Route::post('/{id}', [BlogAuthorController::class, 'update']);
            Route::delete('/{id}', [BlogAuthorController::class, 'destroy']);
        });
    });
});

Route::prefix('blogs/authors')->group(function () {
    Route::get('/', [BlogAuthorController::class, 'index']);
    Route::get('/{id}', [BlogAuthorController::class, 'show']);
});
