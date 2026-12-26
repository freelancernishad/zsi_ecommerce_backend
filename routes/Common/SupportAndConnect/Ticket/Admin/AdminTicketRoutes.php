<?php


use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Common\SupportAndConnect\Admin\AdminSupportTicketApiController;
use App\Http\Middleware\AuthenticateAdmin;

Route::prefix('admin')->group(function () {
    Route::middleware([AuthenticateAdmin::class, 'admin.role:admin,super_admin'])->group(function () {

        // Support ticket routes
        Route::get('/support/stats', [AdminSupportTicketApiController::class, 'stats']);
        Route::get('/support/export', [AdminSupportTicketApiController::class, 'exportCsv']);
        Route::get('/support', [AdminSupportTicketApiController::class, 'index']);
        Route::get('/support/{ticket}', [AdminSupportTicketApiController::class, 'show']);
        Route::get('/support/{ticket}/attachment/{reply?}', [AdminSupportTicketApiController::class, 'attachment']);
        Route::post('/support/{ticket}/reply', [AdminSupportTicketApiController::class, 'reply']);
        Route::patch('/support/{ticket}/status', [AdminSupportTicketApiController::class, 'updateStatus']);



    });

});
