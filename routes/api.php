<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\User\AddressManagement\AddressController;
use App\Http\Controllers\User\Management\UserPaymentMethodController;
use App\Http\Controllers\User\UserManagement\UserController;

// Load SystemSettingsRoutes
if (file_exists($SystemSettingsRoutes = __DIR__.'/Common/SystemSettingsRoutes.php')) {
    require $SystemSettingsRoutes;
}

// Load CommonPublicRoutes
if (file_exists($CommonPublicRoutes = __DIR__.'/Common/CommonPublicRoutes.php')) {
    require $CommonPublicRoutes;
}

// Load AllowedOriginRoutes
if (file_exists($AllowedOriginRoutes = __DIR__.'/Common/AllowedOriginRoutes.php')) {
    require $AllowedOriginRoutes;
}

// Load LocationRoutes
if (file_exists($LocationRoutes = __DIR__.'/Common/LocationRoutes.php')) {
    require $LocationRoutes;
}

// Load UserAuthRoutes
if (file_exists($UserAuthRoutes = __DIR__.'/Users/Auth/UserAuthRoutes.php')) {
    require $UserAuthRoutes;
}

// Load AdminAuthRoutes
if (file_exists($AdminAuthRoutes = __DIR__.'/Admins/Auth/AdminAuthRoutes.php')) {
    require $AdminAuthRoutes;
}

// Load AdminPlanRoutes
if (file_exists($AdminPlanRoutes = __DIR__.'/Admins/Plans/PlanRoutes.php')) {
    require $AdminPlanRoutes;
}


// Load AdminFeatureRoutes
if (file_exists($AdminFeatureRoutes = __DIR__.'/Admins/Plans/FeatureRoutes.php')) {
    require $AdminFeatureRoutes;
}

// Load AdminCouponRoutes
if (file_exists($AdminCouponRoutes = __DIR__.'/Admins/Coupon/CouponRoutes.php')) {
    require $AdminCouponRoutes;
}


// Load NotificationRoutes
if (file_exists($NotificationRoutes = __DIR__.'/Common/NotificationRoutes.php')) {
    require $NotificationRoutes;
}


// Load AdminSupportTickets
if (file_exists($AdminSupportTickets = __DIR__.'/Common/SupportAndConnect/Ticket/Admin/AdminTicketRoutes.php')) {
    require $AdminSupportTickets;
}


// Load UserSupportTickets
if (file_exists($UserSupportTickets = __DIR__.'/Common/SupportAndConnect/Ticket/User/UserTicketRoutes.php')) {
    require $UserSupportTickets;
}


// Load ContactRoutes
if (file_exists($ContactRoutes = __DIR__.'/Common/SupportAndConnect/Contact/ContactRoutes.php')) {
    require $ContactRoutes;
}


// Load MediaRoutes
if (file_exists($MediaRoutes = __DIR__.'/Common/Media/MediaRoutes.php')) {
    require $MediaRoutes;
}


// Load AdminUserRoutes
if (file_exists($AdminUserRoutes = __DIR__.'/Admins/UserManagement/UserManagementRoutes.php')) {
    require $AdminUserRoutes;
}

// Load TwilioRoutes
if (file_exists($TwilioRoutes = __DIR__.'/Common/Twilio/TwilioRoutes.php')) {
    require $TwilioRoutes;
}


// Load UserManagementRoutes
if (file_exists($UserManagementRoutes = __DIR__.'/Users/UserManagement/UserManagementRoutes.php')) {
    require $UserManagementRoutes;
}


// Load PlanPurchaseRoutes
if (file_exists($PlanPurchaseRoutes = __DIR__.'/Users/Subscriptions/PlanPurchaseRoutes.php')) {
    require $PlanPurchaseRoutes;
}


// Load UserPaymentsRoutes
if (file_exists($UserPaymentsRoutes = __DIR__.'/Users/Transaction/UserPaymentsRoutes.php')) {
    require $UserPaymentsRoutes;
}


// Load AdminSubscriptionsRoutes
if (file_exists($AdminSubscriptionsRoutes = __DIR__.'/Admins/Subscriptions/AdminSubscriptionsRoutes.php')) {
    require $AdminSubscriptionsRoutes;
}

// Load EmailTemplateApiRoutes
if (file_exists($EmailTemplateApiRoutes = __DIR__.'/Admins/EmailTemplates/EmailTemplateApiRoutes.php')) {
    require $EmailTemplateApiRoutes;
}



// Load BlogCategoryRoutes
if (file_exists($BlogCategoryRoutes = __DIR__.'/Common/Blogs/BlogCategoryRoutes.php')) {
    require $BlogCategoryRoutes;
}


// Load BlogPostRoutes
if (file_exists($BlogPostRoutes = __DIR__.'/Common/Blogs/BlogPostRoutes.php')) {
    require $BlogPostRoutes;
}

// Load BlogAuthorRoutes
if (file_exists($BlogAuthorRoutes = __DIR__.'/Common/Blogs/BlogAuthorRoutes.php')) {
    require $BlogAuthorRoutes;
}

// Load BlogNewsletterRoutes
if (file_exists($BlogNewsletterRoutes = __DIR__.'/Common/Blogs/BlogNewsletterRoutes.php')) {
    require $BlogNewsletterRoutes;
}

// Load StripeRoutes
if (file_exists($StripeRoutes = __DIR__.'/Gateways/stripe.php')) {
    Route::prefix('payment/stripe')->group(function () use ($StripeRoutes) {
        require $StripeRoutes;
    });
}

// Load ZsiPayRoutes
if (file_exists($ZsiPayRoutes = __DIR__.'/Gateways/zsipay.php')) {
    Route::prefix('payment/zsipay')->group(function () use ($ZsiPayRoutes) {
        require $ZsiPayRoutes;
    });
}

// Load EcommerceCommonRoutes
if (file_exists($EcommerceCommonRoutes = __DIR__.'/Common/EcommerceCommonRoutes.php')) {
    require $EcommerceCommonRoutes;
}

// Load Storefront Image Search Routes
if (file_exists($ImageSearchRoutes = __DIR__.'/Common/ImageSearchRoutes.php')) {
    require $ImageSearchRoutes;
}

// Load HomepageRoutes
if (file_exists($HomepageRoutes = __DIR__.'/Common/HomepageRoutes.php')) {
    require $HomepageRoutes;
}

// Load AdminCategoryRoutes
if (file_exists($AdminCategoryRoutes = __DIR__.'/Admins/Categories/CategoryRoutes.php')) {
    require $AdminCategoryRoutes;
}

// Load AdminProductRoutes
if (file_exists($AdminProductRoutes = __DIR__.'/Admins/Products/ProductRoutes.php')) {
    require $AdminProductRoutes;
}

// Load AdminPriceCompareRoutes
if (file_exists($PriceCompareRoutes = __DIR__.'/Admins/Products/PriceCompareRoutes.php')) {
    require $PriceCompareRoutes;
}

// Load AdminPosRoutes
if (file_exists($AdminPosRoutes = __DIR__.'/Admins/Pos/PosRoutes.php')) {
    require $AdminPosRoutes;
}

// Load AdminOrderRoutes
if (file_exists($AdminOrderRoutes = __DIR__.'/Admins/Orders/OrderRoutes.php')) {
    require $AdminOrderRoutes;
}

// Load AdminBrandRoutes
if (file_exists($AdminBrandRoutes = __DIR__.'/Admins/Brands/BrandRoutes.php')) {
    require $AdminBrandRoutes;
}

// Load AdminPageRoutes
if (file_exists($AdminPageRoutes = __DIR__.'/Admins/Pages/PageRoutes.php')) {
    require $AdminPageRoutes;
}

// Load AdminAIRoutes
if (file_exists($AdminAIRoutes = __DIR__.'/Admins/AI/AIRoutes.php')) {
    require $AdminAIRoutes;
}

// Load UserOrderRoutes
if (file_exists($UserOrderRoutes = __DIR__.'/Users/Orders/OrderRoutes.php')) {
    require $UserOrderRoutes;
}

// Load UserAddressRoutes
if (file_exists($UserAddressRoutes = __DIR__.'/Users/Address/AddressRoutes.php')) {
    require $UserAddressRoutes;
}

// Load UserWishlistRoutes
if (file_exists($UserWishlistRoutes = __DIR__.'/Users/Wishlist/WishlistRoutes.php')) {
    require $UserWishlistRoutes;
}

// Load UserCartRoutes
if (file_exists($UserCartRoutes = __DIR__.'/Users/Cart/CartRoutes.php')) {
    require $UserCartRoutes;
}

// Load AdminSettingsRoutes
if (file_exists($AdminSettingsRoutes = __DIR__.'/Admins/Settings/SettingsRoutes.php')) {
    require $AdminSettingsRoutes;
}

// Load Dedicated Amazon Smart Sync Routes
if (file_exists($AmazonSyncRoutes = __DIR__.'/Admins/Settings/AmazonSyncRoutes.php')) {
    require $AmazonSyncRoutes;
}

    Route::group(['prefix' => 'user', 'middleware' => 'auth:api'], function () {
        Route::put('/profile', [UserController::class, 'updateProfile']);
        Route::get('/addresses', [AddressController::class, 'index']);
        Route::post('/addresses', [AddressController::class, 'store']);
        Route::put('/addresses/{id}', [AddressController::class, 'update']);
        Route::delete('/addresses/{id}', [AddressController::class, 'destroy']);
        
        Route::get('/payment-methods', [UserPaymentMethodController::class, 'index']);
        Route::post('/payment-methods', [UserPaymentMethodController::class, 'store']);
        Route::put('/payment-methods/{id}', [UserPaymentMethodController::class, 'update']);
        Route::delete('/payment-methods/{id}', [UserPaymentMethodController::class, 'destroy']);
    });

// Admin Dashboard & Quick Payments API (Authenticated Admin only)
Route::middleware([\App\Http\Middleware\AttachJwtFromCookie::class, \App\Http\Middleware\AuthenticateAdmin::class])->group(function () {
    Route::get('/admin/dashboard/stats', [\App\Http\Controllers\Admin\AdminEcommerceDashboardController::class, 'index']);
    Route::get('/admin/dashboard/overview', [\App\Http\Controllers\Admin\AdminEcommerceDashboardController::class, 'index']);
    Route::get('/admin/dashboard/category-analytics', [\App\Http\Controllers\Admin\AdminEcommerceDashboardController::class, 'categoryAnalytics']);
    Route::get('/admin/dashboard/full-best-selling', [\App\Http\Controllers\Admin\AdminEcommerceDashboardController::class, 'bestSellingProductsFull']);
    Route::get('/admin/dashboard/full-top-rated', [\App\Http\Controllers\Admin\AdminEcommerceDashboardController::class, 'bestRatedProductsFull']);

    Route::get('/admin/quick-payments', [\App\Http\Controllers\QuickPaymentController::class, 'adminIndex']);
    Route::get('/admin/quick-payments/export', [\App\Http\Controllers\QuickPaymentController::class, 'exportCsv']);
    Route::delete('/admin/quick-payments/{id}', [\App\Http\Controllers\QuickPaymentController::class, 'destroy']);
});

// Quick Payments API (Public, Verification, Webhook & Invoice)
Route::post('/quick-payments', [\App\Http\Controllers\QuickPaymentController::class, 'store'])->middleware('throttle:15,1');
Route::get('/quick-payments/verify-session', [\App\Http\Controllers\QuickPaymentController::class, 'verifySession']);
Route::post('/quick-payments/webhook', [\App\Http\Controllers\QuickPaymentController::class, 'webhook']);
Route::get('/quick-payments/invoice/{id}', [\App\Http\Controllers\QuickPaymentController::class, 'showInvoice']);
Route::get('/quick-payments/invoice/{id}/pdf', [\App\Http\Controllers\QuickPaymentController::class, 'downloadPdf']);

