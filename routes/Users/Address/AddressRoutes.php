<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\User\AddressManagement\AddressController;
use App\Http\Middleware\AuthenticateUser;

Route::prefix('user/addresses')->middleware(AuthenticateUser::class)->group(function () {
    Route::get('/', [AddressController::class, 'index']);
    Route::post('/', [AddressController::class, 'store']);
    Route::put('/{id}', [AddressController::class, 'update']);
    Route::delete('/{id}', [AddressController::class, 'destroy']);
});
