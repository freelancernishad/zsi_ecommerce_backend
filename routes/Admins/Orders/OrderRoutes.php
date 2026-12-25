<?php
use Illuminate\Support\Facades\Route;
use App\Http\Middleware\AuthenticateAdmin;
use App\Http\Controllers\Admin\Orders\OrderController;

Route::prefix('admin/orders')->middleware([AuthenticateAdmin::class, 'admin.role:admin,super_admin'])->group(function () {
    Route::get('/tax-reports', [\App\Http\Controllers\Admin\Reports\AdminTaxReportController::class, 'index']);
    Route::get('/stats', [OrderController::class, 'stats']);
    Route::get('/supplier-queue', [OrderController::class, 'supplierQueue']);
    Route::get('/export', [OrderController::class, 'exportCsv']);
    Route::get('/', [OrderController::class, 'index']);
    Route::post('/', [OrderController::class, 'store']);
    Route::post('/tax-preview', [OrderController::class, 'taxPreview']);
    Route::get('/{id}', [OrderController::class, 'show']);
    Route::put('/{id}', [OrderController::class, 'update']);
    Route::put('/{id}/status', [OrderController::class, 'updateStatus']);
    Route::post('/{id}/refund', [OrderController::class, 'refund']);
    Route::post('/{id}/refund-done', [OrderController::class, 'refundDone']);
    Route::post('/{id}/history', [OrderController::class, 'addStatusHistory']);
    Route::post('/{id}/timeline', [OrderController::class, 'addStatusHistory']);
});

Route::prefix('admin/returns')->middleware([AuthenticateAdmin::class, 'admin.role:admin,super_admin'])->group(function () {
    Route::get('/', [\App\Http\Controllers\Admin\Orders\AdminReturnController::class, 'index']);
    Route::put('/{id}/status', [\App\Http\Controllers\Admin\Orders\AdminReturnController::class, 'updateStatus']);
});

Route::prefix('admin/reviews')->middleware([AuthenticateAdmin::class, 'admin.role:admin,super_admin'])->group(function () {
    Route::get('/', [\App\Http\Controllers\Admin\Reviews\AdminReviewController::class, 'index']);
    Route::put('/{id}/status', [\App\Http\Controllers\Admin\Reviews\AdminReviewController::class, 'updateStatus']);
    Route::delete('/{id}', [\App\Http\Controllers\Admin\Reviews\AdminReviewController::class, 'destroy']);
});
