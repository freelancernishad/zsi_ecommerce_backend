<?php

use App\Http\Controllers\Gateways\ZsiPayController;
use Illuminate\Support\Facades\Route;

Route::post('/checkout', [ZsiPayController::class, 'checkout'])->middleware('throttle:30,1');
Route::post('/webhook', [ZsiPayController::class, 'webhook']);
Route::get('/verify/{trackId}', [ZsiPayController::class, 'verifySession'])->middleware('throttle:30,1');
Route::post('/verify/{trackId}', [ZsiPayController::class, 'verifySession'])->middleware('throttle:30,1');
