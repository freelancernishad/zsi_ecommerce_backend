<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Common\CategoryController;
use App\Http\Controllers\Common\ProductController;
use App\Http\Controllers\Common\BrandController;
use App\Http\Controllers\Common\ActivityController;
use App\Http\Controllers\Common\ReviewController;

Route::prefix('ecommerce')->group(function () {
    Route::get('resolve-path', [ProductController::class, 'resolvePath']);
    Route::get('categories', [CategoryController::class, 'index']);
    Route::get('categories/{slug}', [CategoryController::class, 'show']);
    Route::get('products', [ProductController::class, 'index']);
    Route::get('products/suggestions', [ProductController::class, 'suggestions']);
    Route::get('brands', [BrandController::class, 'index']);
    Route::get('products/filters', [ProductController::class, 'getFilters']);
    Route::get('recommendations/for-you', [ProductController::class, 'recommendedForYou']);
    Route::get('products/{slug}/recommendations', [ProductController::class, 'recommendations']);
    Route::get('products/{slug}/options', [ProductController::class, 'options'])->middleware('throttle:60,1');
    Route::get('products/{slug}', [ProductController::class, 'show']);
    Route::post('products/{slug}/view-sync', [ProductController::class, 'syncOnDetailView'])->middleware('throttle:60,1');
    Route::get('products/{id}/reviews', [ReviewController::class, 'productReviews']);
    Route::post('reviews', [\App\Http\Controllers\Common\ReviewController::class, 'store'])->middleware(\App\Http\Middleware\AuthenticateUser::class);
    Route::get('my-reviews', [\App\Http\Controllers\Common\ReviewController::class, 'index'])->middleware(\App\Http\Middleware\AuthenticateUser::class);
    Route::get('pending-reviews', [\App\Http\Controllers\Common\ReviewController::class, 'pendingReviews'])->middleware(\App\Http\Middleware\AuthenticateUser::class);
    Route::get('settings/{group}', [\App\Http\Controllers\Ecommerce\EcommerceSettingController::class, 'getSettingsByGroup']);
    Route::get('shipping-methods', [\App\Http\Controllers\Ecommerce\EcommerceSettingController::class, 'getShippingMethods']);
    Route::get('tax-rates', [\App\Http\Controllers\Ecommerce\EcommerceSettingController::class, 'getTaxRates']);
    Route::post('track', [ActivityController::class, 'track'])->middleware([\App\Http\Middleware\OptionalAuthenticateUser::class, 'throttle:60,1']);
    Route::get('pages/{slug}', [\App\Http\Controllers\Admin\Pages\PageController::class, 'getBySlug']);
    Route::get('page-meta', [\App\Http\Controllers\Ecommerce\EcommercePageSeoController::class, 'showByPath']);
    Route::post('page-meta/discover', [\App\Http\Controllers\Ecommerce\EcommercePageSeoController::class, 'autoDiscover'])
        ->middleware('throttle:60,1');

    // Multi-Tenant Dynamic Sitemap & Robots.txt Routes
    Route::get('sitemap-index', [\App\Http\Controllers\Ecommerce\EcommerceSeoFilesController::class, 'sitemapIndex']);
    Route::get('sitemap-section/{section}', [\App\Http\Controllers\Ecommerce\EcommerceSeoFilesController::class, 'sitemapSection']);
    Route::get('html-sitemap', [\App\Http\Controllers\Ecommerce\EcommerceSeoFilesController::class, 'htmlSitemap']);
    Route::get('robots-txt', [\App\Http\Controllers\Ecommerce\EcommerceSeoFilesController::class, 'robotsTxt']);
    Route::post('account-deletion-request', [\App\Http\Controllers\Common\SupportAndConnect\ContactMessageController::class, 'accountDeletionRequest'])
        ->middleware('throttle:5,1');
});
