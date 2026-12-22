<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\Admin\BrandController;
use App\Http\Middleware\AuthenticateAdmin;

Route::middleware([AuthenticateAdmin::class, 'admin.role:admin,super_admin'])->prefix('admin')->group(function () {
    Route::apiResource('brands', BrandController::class);
});
