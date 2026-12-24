<?php

use App\Http\Controllers\Admin\Settings\ShippingMethodController;
use App\Http\Controllers\Admin\Settings\TaxController;
use App\Http\Middleware\AuthenticateAdmin;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/settings')->middleware([AuthenticateAdmin::class, 'admin.role:write,super_admin'])->group(function () {
    // Tax Routes
    Route::get('/taxes', [TaxController::class, 'index']);
    Route::post('/taxes', [TaxController::class, 'store']);
    Route::get('/taxes/{id}', [TaxController::class, 'show']);
    Route::put('/taxes/{id}', [TaxController::class, 'update']);
    Route::patch('/taxes/{id}', [TaxController::class, 'update']);
    Route::delete('/taxes/{id}', [TaxController::class, 'destroy']);

    // Stripe Tax Registrations (API Sync)
    Route::get('/stripe-tax-registrations', [\App\Http\Controllers\Admin\Settings\AdminStripeTaxRegistrationController::class, 'index']);
    Route::post('/stripe-tax-registrations', [\App\Http\Controllers\Admin\Settings\AdminStripeTaxRegistrationController::class, 'store']);
    Route::post('/stripe-tax-registrations/bulk', [\App\Http\Controllers\Admin\Settings\AdminStripeTaxRegistrationController::class, 'bulkAdd']);

    // Stripe Payment Method Domains (Apple Pay / Wallet Multi-Tenant Verification)
    Route::get('/stripe-payment-domains', [\App\Http\Controllers\Admin\Settings\AdminStripePaymentDomainController::class, 'index']);
    Route::post('/stripe-payment-domains/register', [\App\Http\Controllers\Admin\Settings\AdminStripePaymentDomainController::class, 'register']);
    Route::post('/stripe-payment-domains/{id}/validate', [\App\Http\Controllers\Admin\Settings\AdminStripePaymentDomainController::class, 'validateDomain']);

    // Shipping Method Routes
    Route::get('/shipping-methods', [ShippingMethodController::class, 'index']);
    Route::post('/shipping-methods', [ShippingMethodController::class, 'store']);
    Route::get('/shipping-methods/{id}', [ShippingMethodController::class, 'show']);
    Route::put('/shipping-methods/{id}', [ShippingMethodController::class, 'update']);
    Route::patch('/shipping-methods/{id}', [ShippingMethodController::class, 'update']);
    Route::delete('/shipping-methods/{id}', [ShippingMethodController::class, 'destroy']);

    // Site Wide Settings Routes (Universal & Scalable)
    Route::get('/site-settings/{group}', [\App\Http\Controllers\Admin\Settings\AdminSiteSettingController::class, 'index']);
    Route::post('/site-settings/update', [\App\Http\Controllers\Admin\Settings\AdminSiteSettingController::class, 'update']);
    Route::post('/site-settings/upload-font', [\App\Http\Controllers\Admin\Settings\AdminSiteSettingController::class, 'uploadFont']);

    // Page Meta & Schema (JSON-LD) SEO Routes
    Route::get('/page-meta', [\App\Http\Controllers\Admin\Settings\AdminPageSeoMetaController::class, 'index']);
    Route::get('/page-meta/product-overrides', [\App\Http\Controllers\Admin\Settings\AdminPageSeoMetaController::class, 'productOverrides']);
    Route::post('/page-meta', [\App\Http\Controllers\Admin\Settings\AdminPageSeoMetaController::class, 'upsert']);
    Route::put('/page-meta/{id}', [\App\Http\Controllers\Admin\Settings\AdminPageSeoMetaController::class, 'upsert']);
    Route::delete('/page-meta/{id}', [\App\Http\Controllers\Admin\Settings\AdminPageSeoMetaController::class, 'destroy']);
    Route::post('/page-meta/sync', [\App\Http\Controllers\Admin\Settings\AdminPageSeoMetaController::class, 'sync']);

    // Multi-Tenant Dynamic Sitemap & Robots.txt Admin Routes
    Route::get('/sitemap', [\App\Http\Controllers\Admin\Settings\AdminSeoFilesController::class, 'getSitemap']);
    Route::post('/sitemap', [\App\Http\Controllers\Admin\Settings\AdminSeoFilesController::class, 'saveSitemap']);
    Route::post('/sitemap/regenerate', [\App\Http\Controllers\Admin\Settings\AdminSeoFilesController::class, 'regenerateSitemap']);
    Route::get('/robots', [\App\Http\Controllers\Admin\Settings\AdminSeoFilesController::class, 'getRobots']);
    Route::post('/robots', [\App\Http\Controllers\Admin\Settings\AdminSeoFilesController::class, 'saveRobots']);

    // Inventory Auto-Sync & Stock Monitoring Routes
    Route::prefix('inventory-sync')->group(function () {
        Route::get('/status', [\App\Http\Controllers\Admin\InventorySyncController::class, 'status']);
        Route::post('/settings', [\App\Http\Controllers\Admin\InventorySyncController::class, 'updateSettings']);
        Route::post('/trigger', [\App\Http\Controllers\Admin\InventorySyncController::class, 'triggerSync']);
        Route::get('/logs', [\App\Http\Controllers\Admin\InventorySyncController::class, 'logs']);
        Route::get('/detail-view-logs', [\App\Http\Controllers\Admin\InventorySyncController::class, 'detailViewLogs']);
        Route::get('/out-of-stock', [\App\Http\Controllers\Admin\InventorySyncController::class, 'outOfStock']);
        Route::post('/retry-product', [\App\Http\Controllers\Admin\InventorySyncController::class, 'retryProduct']);
        Route::get('/product-status/{productId}', [\App\Http\Controllers\Admin\InventorySyncController::class, 'productSyncStatus']);
        Route::get('/active-jobs', [\App\Http\Controllers\Admin\InventorySyncController::class, 'activeSyncJobs']);
        Route::post('/retry-failed', [\App\Http\Controllers\Admin\InventorySyncController::class, 'retryFailed']);
    });
});
