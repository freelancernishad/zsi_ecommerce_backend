<?php

use App\Http\Controllers\Common\LocationController;
use Illuminate\Support\Facades\Route;

Route::get('common/countries', [LocationController::class, 'getCountries'])->middleware('throttle:60,1');
Route::get('common/states', [LocationController::class, 'getStates'])->middleware('throttle:60,1');
Route::get('common/couriers', [LocationController::class, 'getCouriers']);
