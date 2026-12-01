<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\Platform\ConfirmPasswordController;
use App\Http\Controllers\Api\Platform\DashboardController;
use App\Http\Controllers\Api\Platform\SubscriptionPlanController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\Platform\SupportMessageController;
use App\Http\Controllers\Api\Platform\TenantAgreementController;
use App\Http\Controllers\Api\Platform\TenantController;
use App\Http\Controllers\Api\Public\GameController as PublicGameController;
use App\Http\Controllers\Api\Public\MenuController as PublicMenuController;
use App\Http\Controllers\Api\Public\OrderController as PublicOrderController;
use App\Http\Controllers\Api\Public\PaymentController as PublicPaymentController;
use App\Http\Controllers\Api\Public\TableScanController;
use App\Http\Controllers\Api\Tenant\DashboardController as TenantDashboardController;
use App\Http\Controllers\Api\Tenant\DiningTableController;
use App\Http\Controllers\Api\Tenant\MenuController as TenantMenuController;
use App\Http\Controllers\Api\Tenant\OrderController as TenantOrderController;
use App\Http\Controllers\Api\Tenant\StaffController;
use Illuminate\Support\Facades\Route;

Route::post('/auth/login', [AuthController::class, 'login']);
Route::get('/auth/me', [AuthController::class, 'me']);
Route::post('/contact', [ContactController::class, 'store']);

Route::middleware('tenant')->prefix('public')->group(function () {
    Route::get('/tables/{qrToken}', TableScanController::class);
    Route::get('/menu', PublicMenuController::class);
    Route::post('/orders', [PublicOrderController::class, 'store']);
    Route::get('/orders/{order}', [PublicOrderController::class, 'show']);
    Route::post('/payments/{order}', PublicPaymentController::class);
    Route::get('/games/{tableSession}', [PublicGameController::class, 'show']);
    Route::post('/games/{tableSession}', [PublicGameController::class, 'update']);
});

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::match(['patch', 'post'], '/profile', [ProfileController::class, 'update']);

    Route::prefix('platform')
        ->middleware('role:platform_super_admin')
        ->group(function () {
            Route::get('/dashboard', DashboardController::class);

            Route::get('/tenants', [TenantController::class, 'index']);
            Route::post('/tenants', [TenantController::class, 'store']);
            Route::get('/tenants/{tenant}', [TenantController::class, 'show']);
            Route::match(['patch', 'post'], '/tenants/{tenant}', [TenantController::class, 'update']);
            Route::delete('/tenants/{tenant}', [TenantController::class, 'destroy']);
            Route::post('/tenants/{tenant}/activate', [TenantController::class, 'activate']);
            Route::post('/tenants/{tenant}/deactivate', [TenantController::class, 'deactivate']);

            Route::get('/tenants/{tenant}/agreement', [TenantAgreementController::class, 'show']);
            Route::get('/tenants/{tenant}/agreement/preview', [TenantAgreementController::class, 'preview']);
            Route::get('/tenants/{tenant}/agreement/pdf', [TenantAgreementController::class, 'pdf']);
            Route::get('/tenants/{tenant}/agreement/signed', [TenantAgreementController::class, 'downloadSigned']);
            Route::post('/tenants/{tenant}/agreement/signed', [TenantAgreementController::class, 'uploadSigned']);

            Route::get('/subscription-plans', [SubscriptionPlanController::class, 'index']);
            Route::patch('/subscription-plans/{subscriptionPlan}', [SubscriptionPlanController::class, 'update']);

            Route::get('/support-messages', [SupportMessageController::class, 'index']);
            Route::get('/support-messages/unread-count', [SupportMessageController::class, 'unreadCount']);
            Route::get('/support-messages/{supportMessage}', [SupportMessageController::class, 'show']);
            Route::patch('/support-messages/{supportMessage}', [SupportMessageController::class, 'update']);

            Route::post('/confirm-password', ConfirmPasswordController::class);
        });

    Route::middleware('tenant')->prefix('tenant')->group(function () {
        Route::middleware('role:super_admin,admin')->group(function () {
            Route::get('/dashboard', TenantDashboardController::class);

            Route::get('/staff', [StaffController::class, 'index']);
            Route::post('/staff', [StaffController::class, 'store']);
            Route::patch('/staff/{staff}', [StaffController::class, 'update']);
            Route::delete('/staff/{staff}', [StaffController::class, 'destroy']);

            Route::get('/tables', [DiningTableController::class, 'index']);
            Route::post('/tables', [DiningTableController::class, 'store']);
            Route::patch('/tables/{diningTable}', [DiningTableController::class, 'update']);
            Route::delete('/tables/{diningTable}', [DiningTableController::class, 'destroy']);
            Route::post('/tables/{diningTable}/regenerate-qr', [DiningTableController::class, 'regenerateQr']);

            Route::get('/menu', [TenantMenuController::class, 'index']);
            Route::post('/menu/categories', [TenantMenuController::class, 'storeCategory']);
            Route::patch('/menu/categories/{menuCategory}', [TenantMenuController::class, 'updateCategory']);
            Route::delete('/menu/categories/{menuCategory}', [TenantMenuController::class, 'destroyCategory']);
            Route::post('/menu/items', [TenantMenuController::class, 'storeItem']);
            Route::patch('/menu/items/{menuItem}', [TenantMenuController::class, 'updateItem']);
            Route::delete('/menu/items/{menuItem}', [TenantMenuController::class, 'destroyItem']);

            Route::get('/orders', [TenantOrderController::class, 'index']);
            Route::get('/orders/{order}', [TenantOrderController::class, 'show']);
        });

        Route::middleware('role:manager,super_admin,admin')->group(function () {
            Route::get('/floor/orders', [TenantOrderController::class, 'index']);
            Route::post('/floor/orders/{order}/transition', [TenantOrderController::class, 'transition']);
        });

        Route::middleware('role:kitchen')->group(function () {
            Route::get('/kitchen/orders', [TenantOrderController::class, 'index']);
            Route::post('/kitchen/orders/{order}/transition', [TenantOrderController::class, 'transition']);
        });

        Route::middleware('role:waiter')->group(function () {
            Route::get('/waiter/orders', [TenantOrderController::class, 'index']);
            Route::post('/waiter/orders/{order}/transition', [TenantOrderController::class, 'transition']);
        });
    });
});
