<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Common\Blogs\BlogNewsletter\BlogNewsletterController;

Route::prefix('blogs/newsletter')->group(function () {
    Route::post('/subscribe', [BlogNewsletterController::class, 'subscribe'])
        ->middleware('throttle:5,1');
});
