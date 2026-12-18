<?php

use App\Http\Controllers\Api\AcceptInviteController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\ForgotPasswordController;
use App\Http\Controllers\Api\Platform\ActivityController as PlatformActivityController;
use App\Http\Controllers\Api\Platform\ConfirmPasswordController;
use App\Http\Controllers\Api\Platform\DashboardController;
use App\Http\Controllers\Api\Platform\FeatureController;
use App\Http\Controllers\Api\Platform\SupportMessageController;
use App\Http\Controllers\Api\Platform\TenantAgreementController;
use App\Http\Controllers\Api\Platform\TenantController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\Public\ComplaintController as PublicComplaintController;
use App\Http\Controllers\Api\Public\GameController as PublicGameController;
use App\Http\Controllers\Api\Public\GameLobbyController as PublicGameLobbyController;
use App\Http\Controllers\Api\Public\GuestBroadcastAuthController;
use App\Http\Controllers\Api\Public\MenuController as PublicMenuController;
use App\Http\Controllers\Api\Public\OrderController as PublicOrderController;
use App\Http\Controllers\Api\Public\PaymentController as PublicPaymentController;
use App\Http\Controllers\Api\Public\QueueController as PublicQueueController;
use App\Http\Controllers\Api\Public\RestaurantQrController;
use App\Http\Controllers\Api\Public\TablePartySizeController;
use App\Http\Controllers\Api\Public\TablePresenceController;
use App\Http\Controllers\Api\Public\TableScanController;
use App\Http\Controllers\Api\ResetPasswordController;
use App\Http\Controllers\Api\Tenant\ActivityController as TenantActivityController;
use App\Http\Controllers\Api\Tenant\ComplaintController as TenantComplaintController;
use App\Http\Controllers\Api\Tenant\DashboardController as TenantDashboardController;
use App\Http\Controllers\Api\Tenant\DiningTableController;
use App\Http\Controllers\Api\Tenant\FloorController;
use App\Http\Controllers\Api\Tenant\InventoryItemController;
use App\Http\Controllers\Api\Tenant\InventoryStockController;
use App\Http\Controllers\Api\Tenant\InventorySummaryController;
use App\Http\Controllers\Api\Tenant\InventoryUsageReportController;
use App\Http\Controllers\Api\Tenant\KitchenUsageController;
use App\Http\Controllers\Api\Tenant\MenuAddonController as TenantMenuAddonController;
use App\Http\Controllers\Api\Tenant\MenuDealController as TenantMenuDealController;
use App\Http\Controllers\Api\Tenant\PaymentMethodController as TenantPaymentMethodController;
use App\Http\Controllers\Api\Tenant\MenuController as TenantMenuController;
use App\Http\Controllers\Api\Tenant\MenuItemRecipeController;
use App\Http\Controllers\Api\Tenant\NotificationController as TenantNotificationController;
use App\Http\Controllers\Api\Tenant\OrderAuditController;
use App\Http\Controllers\Api\Tenant\OrderController as TenantOrderController;
use App\Http\Controllers\Api\Tenant\SalesController;
use App\Http\Controllers\Api\Tenant\QrExportController;
use App\Http\Controllers\Api\Tenant\QueueController as TenantQueueController;
use App\Http\Controllers\Api\Tenant\SeatingForecastController;
use App\Http\Controllers\Api\Tenant\StaffController;
use App\Http\Controllers\Api\Tenant\TableSessionController;
use Illuminate\Support\Facades\Route;

Route::post('/auth/login', [AuthController::class, 'login'])
    ->middleware('throttle:login');
Route::get('/auth/me', [AuthController::class, 'me']);
Route::post('/auth/forgot-password', ForgotPasswordController::class)
    ->middleware('throttle:forgot-password');
Route::post('/auth/reset-password', ResetPasswordController::class)
    ->middleware('throttle:reset-password');
Route::post('/auth/accept-invite', AcceptInviteController::class)
    ->middleware('throttle:accept-invite');
Route::post('/contact', [ContactController::class, 'store'])
    ->middleware('throttle:public-api');

Route::middleware(['tenant', 'tenant.public', 'throttle:public-api'])->prefix('public')->group(function () {
    Route::get('/tables/{qrToken}', TableScanController::class);
    Route::post('/tables/{qrToken}/party-size', TablePartySizeController::class);
    Route::get('/menu', PublicMenuController::class);
    Route::post('/orders', [PublicOrderController::class, 'store']);
    Route::get('/orders/{order}', [PublicOrderController::class, 'show']);
    Route::post('/payments/{order}', PublicPaymentController::class);

    Route::middleware('throttle:game-lobby')->group(function () {
        Route::get('/games/lobby', [PublicGameLobbyController::class, 'lobby']);
        Route::post('/games', [PublicGameLobbyController::class, 'store']);
        // Resolves multiplayer Game id, else falls through to legacy table_session sync.
        Route::get('/games/{game}', [PublicGameLobbyController::class, 'show']);
        Route::post('/games/{game}/join', [PublicGameLobbyController::class, 'join']);
        Route::post('/games/{game}/leave', [PublicGameLobbyController::class, 'leave']);
        Route::post('/games/{game}/invite', [PublicGameLobbyController::class, 'invite']);
        Route::post('/games/{game}/ready', [PublicGameLobbyController::class, 'ready']);
        Route::post('/tables/presence', TablePresenceController::class);
    });
    Route::post('/games/{game}/move', [PublicGameLobbyController::class, 'move'])
        ->middleware('throttle:game-move');

    // Legacy solo game sync (GamesHubPage).
    Route::post('/games/{tableSession}', [PublicGameController::class, 'update']);

    Route::get('/restaurant/{restaurantQrToken}', [RestaurantQrController::class, 'show']);
    Route::post('/restaurant/{restaurantQrToken}/join', [RestaurantQrController::class, 'join'])
        ->middleware('throttle:queue-join');
    Route::get('/queue/{queueToken}', [PublicQueueController::class, 'show']);
    Route::post('/queue/{queueToken}/cancel', [PublicQueueController::class, 'cancel']);
    Route::post('/complaints', [PublicComplaintController::class, 'store'])
        ->middleware('throttle:complaint-create');
    Route::post('/broadcasting/auth', GuestBroadcastAuthController::class);
});

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::match(['patch', 'post'], '/profile', [ProfileController::class, 'update']);

    Route::prefix('platform')
        ->middleware('role:platform_super_admin')
        ->group(function () {
            Route::get('/dashboard', DashboardController::class);
            Route::get('/activity', [PlatformActivityController::class, 'index']);
            Route::get('/activity/export.csv', [PlatformActivityController::class, 'export'])
                ->middleware('throttle:activity-export');
            Route::get('/activity/export.pdf', [PlatformActivityController::class, 'exportPdf'])
                ->middleware('throttle:activity-export');
            Route::get('/tenants/health', [PlatformActivityController::class, 'tenantsHealth']);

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

            Route::get('/features', [FeatureController::class, 'index']);
            Route::post('/features', [FeatureController::class, 'store']);
            Route::patch('/features/{feature}', [FeatureController::class, 'update']);

            Route::get('/support-messages', [SupportMessageController::class, 'index']);
            Route::get('/support-messages/unread-count', [SupportMessageController::class, 'unreadCount']);
            Route::post('/support-messages/read-all', [SupportMessageController::class, 'markAllRead']);
            Route::get('/support-messages/stats', [SupportMessageController::class, 'stats']);
            Route::get('/support-messages/{supportMessage}', [SupportMessageController::class, 'show']);
            Route::patch('/support-messages/{supportMessage}', [SupportMessageController::class, 'update']);

            Route::post('/confirm-password', ConfirmPasswordController::class);
        });

    Route::middleware(['tenant', 'tenant.user', 'feature:mvp'])->prefix('tenant')->group(function () {
        Route::middleware('role:super_admin,admin')->group(function () {
            Route::get('/dashboard', TenantDashboardController::class);
        });

        Route::middleware('role:super_admin,admin,manager')->group(function () {
            Route::get('/activity', [TenantActivityController::class, 'index']);
            Route::get('/activity/summary', [TenantActivityController::class, 'summary']);
            Route::middleware('role:super_admin,admin')->group(function () {
                Route::get('/activity/export.csv', [TenantActivityController::class, 'export'])
                    ->middleware('throttle:activity-export');
                Route::get('/activity/export.pdf', [TenantActivityController::class, 'exportPdf'])
                    ->middleware('throttle:activity-export');
            });
            Route::get('/activity/{activityLog}', [TenantActivityController::class, 'show']);

            Route::get('/menu', [TenantMenuController::class, 'index']);
            Route::post('/menu/categories', [TenantMenuController::class, 'storeCategory']);
            Route::patch('/menu/categories/{menuCategory}', [TenantMenuController::class, 'updateCategory']);
            Route::delete('/menu/categories/{menuCategory}', [TenantMenuController::class, 'destroyCategory']);
            Route::get('/menu/items', [TenantMenuController::class, 'items']);
            Route::post('/menu/items', [TenantMenuController::class, 'storeItem']);
            Route::match(['patch', 'post'], '/menu/items/{menuItem}', [TenantMenuController::class, 'updateItem']);
            Route::delete('/menu/items/{menuItem}', [TenantMenuController::class, 'destroyItem']);
            Route::get('/menu/addons', [TenantMenuAddonController::class, 'index']);
            Route::post('/menu/addons', [TenantMenuAddonController::class, 'store']);
            Route::patch('/menu/addons/{menuAddon}', [TenantMenuAddonController::class, 'update']);
            Route::delete('/menu/addons/{menuAddon}', [TenantMenuAddonController::class, 'destroy']);
            Route::get('/menu/deals', [TenantMenuDealController::class, 'index']);
            Route::post('/menu/deals', [TenantMenuDealController::class, 'store']);
            Route::patch('/menu/deals/{menuDeal}', [TenantMenuDealController::class, 'update']);
            Route::delete('/menu/deals/{menuDeal}', [TenantMenuDealController::class, 'destroy']);

            Route::get('/orders', [TenantOrderController::class, 'index']);
            Route::get('/orders/{order}', [TenantOrderController::class, 'show']);
        });

        Route::middleware('role:super_admin,admin')->group(function () {
            Route::get('/payment-methods', [TenantPaymentMethodController::class, 'index']);
            Route::post('/payment-methods', [TenantPaymentMethodController::class, 'store']);
            Route::patch('/payment-methods/{paymentMethod}', [TenantPaymentMethodController::class, 'update']);
            Route::delete('/payment-methods/{paymentMethod}', [TenantPaymentMethodController::class, 'destroy']);
        });

        Route::middleware('role:super_admin')->group(function () {
            Route::get('/sales', SalesController::class);
            Route::get('/sales/export', [SalesController::class, 'exportPdf']);
        });

        Route::middleware('role:super_admin,admin,manager')->group(function () {
            Route::get('/queue', [TenantQueueController::class, 'index']);
            Route::post('/queue', [TenantQueueController::class, 'store']);
            Route::post('/queue/{entry}/assign', [TenantQueueController::class, 'assign']);
            Route::post('/queue/{entry}/seat', [TenantQueueController::class, 'seat']);
            Route::post('/queue/{entry}/no-show', [TenantQueueController::class, 'noShow']);
            Route::post('/queue/{entry}/cancel', [TenantQueueController::class, 'cancel']);
            Route::get('/seating/forecast', SeatingForecastController::class);

            Route::get('/floors', [FloorController::class, 'index']);
            Route::post('/floors', [FloorController::class, 'store']);
            Route::patch('/floors/{floor}', [FloorController::class, 'update']);
            Route::delete('/floors/{floor}', [FloorController::class, 'destroy']);

            Route::get('/tables', [DiningTableController::class, 'index']);
            Route::post('/tables', [DiningTableController::class, 'store']);
            Route::post('/tables/bulk', [DiningTableController::class, 'bulkStore']);
            Route::patch('/tables/{diningTable}', [DiningTableController::class, 'update']);
            Route::delete('/tables/{diningTable}', [DiningTableController::class, 'destroy']);
            Route::post('/tables/{diningTable}/status', [DiningTableController::class, 'updateStatus']);
            Route::get('/tables/{diningTable}/qr.svg', [QrExportController::class, 'tableSvg']);
            Route::get('/tables/{diningTable}/qr.pdf', [QrExportController::class, 'tablePdf']);

            Route::get('/qr/tables.pdf', [QrExportController::class, 'tablesPdf']);
            Route::get('/qr/restaurant', [QrExportController::class, 'restaurantMeta']);
            Route::get('/qr/restaurant.svg', [QrExportController::class, 'restaurantSvg']);
            Route::get('/qr/restaurant.pdf', [QrExportController::class, 'restaurantPdf']);
            Route::post('/qr/restaurant/regenerate', [QrExportController::class, 'regenerateRestaurant']);

            Route::get('/staff', [StaffController::class, 'index']);
            Route::post('/staff', [StaffController::class, 'store']);
            Route::match(['patch', 'post'], '/staff/{staff}', [StaffController::class, 'update']);
            Route::delete('/staff/{staff}', [StaffController::class, 'destroy']);
            Route::post('/staff/{staff}/invite/resend', [StaffController::class, 'resendInvite']);
            Route::post('/staff/{staff}/invite/revoke', [StaffController::class, 'revokeInvite']);

            Route::post('/orders/{order}/items/{item}/remove', [TenantOrderController::class, 'removeItem']);
            Route::post('/orders/{order}/items', [TenantOrderController::class, 'addItem']);
            Route::get('/orders/{order}/audit', OrderAuditController::class);

            Route::get('/complaints', [TenantComplaintController::class, 'index']);
            Route::get('/complaints/{complaint}', [TenantComplaintController::class, 'show']);
            Route::patch('/complaints/{complaint}', [TenantComplaintController::class, 'update']);
            Route::post('/complaints/{complaint}/resolve', [TenantComplaintController::class, 'resolve']);

            Route::post('/inventory', [InventoryItemController::class, 'store']);
            Route::patch('/inventory/{inventoryItem}', [InventoryItemController::class, 'update']);
            Route::delete('/inventory/{inventoryItem}', [InventoryItemController::class, 'destroy']);
            Route::post('/inventory/{inventoryItem}/purchase', [InventoryStockController::class, 'purchase']);
            Route::post('/inventory/{inventoryItem}/adjust', [InventoryStockController::class, 'adjust']);
            Route::post('/inventory/{inventoryItem}/waste', [InventoryStockController::class, 'waste']);
            Route::put('/menu-items/{menuItem}/recipe', [MenuItemRecipeController::class, 'update']);
            Route::get('/inventory/usage-report', InventoryUsageReportController::class);
        });

        Route::middleware('role:super_admin,admin,manager')->group(function () {
            Route::get('/inventory/summary', InventorySummaryController::class);
            Route::get('/inventory', [InventoryItemController::class, 'index']);
            Route::get('/inventory/{inventoryItem}', [InventoryItemController::class, 'show']);
            Route::get('/inventory/{inventoryItem}/movements', [InventoryStockController::class, 'movements']);
            Route::get('/menu-items/{menuItem}/recipe', [MenuItemRecipeController::class, 'show']);

            Route::get('/kitchen/orders/{order}/usage-suggestions', [KitchenUsageController::class, 'suggestions']);
            Route::post('/kitchen/orders/{order}/usage', [KitchenUsageController::class, 'store']);
        });

        Route::middleware('role:manager,super_admin,admin')->group(function () {
            Route::get('/floor/orders', [TenantOrderController::class, 'index']);
            Route::post('/floor/orders/{order}/transition', [TenantOrderController::class, 'transition']);
        });

        Route::middleware('role:super_admin,admin,manager')->group(function () {
            Route::get('/notifications', [TenantNotificationController::class, 'index']);
            Route::get('/notifications/unread-count', [TenantNotificationController::class, 'unreadCount']);
            Route::post('/notifications/read-all', [TenantNotificationController::class, 'markAllRead']);
            Route::post('/notifications/{notification}/read', [TenantNotificationController::class, 'markRead']);
        });

        Route::middleware('role:super_admin,admin,manager')->group(function () {
            Route::post('/table-sessions/{tableSession}/close', [TableSessionController::class, 'close']);
        });
    });
});
