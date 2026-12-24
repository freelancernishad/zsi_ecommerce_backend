<?php
use Illuminate\Support\Facades\Route;
use App\Http\Middleware\AuthenticateAdmin;
use App\Http\Controllers\Admin\Products\ProductController;
use App\Http\Controllers\Admin\Products\ProductImportController;

Route::prefix('admin/products')->middleware(AuthenticateAdmin::class)->group(function () {
    Route::get('/', [ProductController::class, 'index']);
    Route::post('/', [ProductController::class, 'store']);
    Route::post('/export', [ProductController::class, 'export']);
    Route::post('/import-seo', [ProductController::class, 'importSeo']);
    Route::post('/import-shopify', [ProductImportController::class, 'importShopify']);
    Route::post('/fix-inverted-prices', [ProductImportController::class, 'fixInvertedPrices']);

    // Inventory Management
    Route::get('/inventory', [\App\Http\Controllers\Admin\Products\InventoryController::class, 'index']);
    Route::put('/inventory/{id}/quantity', [\App\Http\Controllers\Admin\Products\InventoryController::class, 'updateQuantity']);
    Route::post('/inventory/bulk-update', [\App\Http\Controllers\Admin\Products\InventoryController::class, 'bulkUpdateQuantity']);
    Route::get('/inventory/export', [\App\Http\Controllers\Admin\Products\InventoryController::class, 'exportCsv']);
    Route::post('/inventory/import-csv', [\App\Http\Controllers\Admin\Products\InventoryController::class, 'importCsv']);

    // Individual actions
    Route::get('/{id}', [ProductController::class, 'show']);
    Route::put('/{id}', [ProductController::class, 'update']);
    Route::delete('/{id}', [ProductController::class, 'destroy']);
    Route::post('/{id}/restore', [ProductController::class, 'restore']);
    Route::delete('/{id}/force', [ProductController::class, 'forceDestroy']);

    // Bulk actions
    Route::post('/bulk-status', [ProductController::class, 'bulkUpdateStatus']);
    Route::post('/bulk-campaign', [ProductController::class, 'bulkUpdateCampaign']);
    Route::post('/bulk-delete', [ProductController::class, 'bulkDestroy']);
    Route::post('/bulk-restore', [ProductController::class, 'bulkRestore']);
    Route::post('/bulk-force-delete', [ProductController::class, 'bulkForceDestroy']);
    Route::post('/bulk-category', [ProductController::class, 'bulkAssignCategory']);
    Route::post('/bulk-fix-suggested-categories', [ProductController::class, 'bulkFixSuggestedCategories']);
    Route::post('/bulk-profit-margin', [ProductController::class, 'bulkUpdateProfitMargin']);
});
