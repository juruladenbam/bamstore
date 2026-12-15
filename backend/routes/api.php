<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\CheckoutController;
use App\Http\Controllers\Api\Admin\ProductController as AdminProductController;
use App\Http\Controllers\Api\Admin\CategoryController as AdminCategoryController;
use App\Http\Controllers\Api\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Api\Admin\VendorController as AdminVendorController;
use App\Http\Controllers\Api\Admin\VendorPaymentController as AdminVendorPaymentController;
use App\Http\Controllers\PermissionDebugController;

// Debug Permissions Route (protected by secret key in .env)
Route::get('/debug-permissions', [PermissionDebugController::class, 'index'])
    ->withoutMiddleware(['auth:sanctum']);

Route::get('/user', function (Request $request) {
    $user = $request->user();
    $user->load('roles');
    // Add all permissions (direct + via roles)
    $user->all_permissions = $user->getAllPermissions()->pluck('name');
    return $user;
})->middleware('auth:sanctum');

// Storefront Public Routes
Route::get('/products', [ProductController::class, 'index']);
Route::get('/products/{product}', [ProductController::class, 'show']);
Route::get('/categories', [CategoryController::class, 'index']);
Route::get('/order-activity/export', [\App\Http\Controllers\Api\OrderActivityController::class, 'export']);
Route::get('/order-activity', [\App\Http\Controllers\Api\OrderActivityController::class, 'index']);
Route::post('/history', [\App\Http\Controllers\Api\OrderHistoryController::class, 'index']);
Route::get('/orders/{order}', [\App\Http\Controllers\Api\OrderController::class, 'show']);
Route::get('/members/search', [\App\Http\Controllers\Api\MemberDataController::class, 'search']);
Route::post('/checkout', [CheckoutController::class, 'store']);
Route::post('/coupons/check', [\App\Http\Controllers\Api\CouponController::class, 'check']);
Route::get('/settings', [\App\Http\Controllers\SettingController::class, 'index']);

// Wablas inbound webhook (secret is part of the URL)
Route::post('/webhooks/wablas/{secret}', [\App\Http\Controllers\Api\WablasWebhookController::class, 'handle']);

// Admin Auth
Route::post('/admin/login', [\App\Http\Controllers\Api\AuthController::class, 'login']);

// Admin Routes
Route::middleware('auth:sanctum')->prefix('admin')->group(function () {
    Route::post('/logout', [\App\Http\Controllers\Api\AuthController::class, 'logout']);

    Route::apiResource('products', AdminProductController::class);
    Route::apiResource('categories', AdminCategoryController::class);
    Route::apiResource('vendors', AdminVendorController::class);
    Route::apiResource('vendor-payments', AdminVendorPaymentController::class)->only(['index', 'store', 'destroy']);

    Route::get('/orders', [AdminOrderController::class, 'index']);
    Route::get('/orders/{id}', [AdminOrderController::class, 'show']);
    Route::put('/orders/{id}', [AdminOrderController::class, 'update']);
    Route::put('/orders/{id}/status', [AdminOrderController::class, 'updateStatus']);
    Route::delete('/orders/{id}', [AdminOrderController::class, 'destroy']);

    // Order Item Management
    Route::post('/orders/{id}/items', [AdminOrderController::class, 'addItem']);
    Route::put('/orders/{id}/items/{itemId}', [AdminOrderController::class, 'updateItem']);
    Route::delete('/orders/{id}/items/{itemId}', [AdminOrderController::class, 'removeItem']);

    // Order Edit History & Adjustments
    Route::get('/orders/{id}/history', [AdminOrderController::class, 'getHistory']);
    Route::post('/orders/{id}/resolve-adjustment', [AdminOrderController::class, 'resolveAdjustment']);
    Route::post('/orders/check-stock', [AdminOrderController::class, 'checkStock']);

    Route::get('/dashboard', [\App\Http\Controllers\Api\Admin\DashboardController::class, 'index']);

    Route::get('/reports/recap', [\App\Http\Controllers\Api\Admin\VendorReportController::class, 'recap']);
    Route::get('/reports/finance', [\App\Http\Controllers\Api\Admin\FinancialReportController::class, 'index']);

    Route::post('/settings', [\App\Http\Controllers\SettingController::class, 'update']);

    // Integration Settings (Wablas & AI)
    Route::middleware('permission:manage settings')->prefix('integration-settings')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\Admin\IntegrationSettingController::class, 'index']);
        Route::post('/', [\App\Http\Controllers\Api\Admin\IntegrationSettingController::class, 'update']);
        Route::post('/test-wablas', [\App\Http\Controllers\Api\Admin\IntegrationSettingController::class, 'testWablas']);
        Route::post('/test-gemini', [\App\Http\Controllers\Api\Admin\IntegrationSettingController::class, 'testGemini']);
        Route::post('/register-webhook', [\App\Http\Controllers\Api\Admin\IntegrationSettingController::class, 'registerWebhook']);
    });

    // Wablas groups, manual summary trigger & runs
    Route::middleware('permission:manage settings')->prefix('wablas')->group(function () {
        Route::get('/groups', [\App\Http\Controllers\Api\Admin\WablasGroupController::class, 'index']);
        Route::put('/groups/{id}', [\App\Http\Controllers\Api\Admin\WablasGroupController::class, 'update']);
        Route::post('/summarize', [\App\Http\Controllers\Api\Admin\WablasGroupController::class, 'summarize']);
        Route::get('/runs', [\App\Http\Controllers\Api\Admin\WablasGroupController::class, 'runs']);
    });

    // Chat order candidates review & import
    Route::middleware('permission:manage orders')->prefix('wa-order-candidates')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\Admin\WaOrderCandidateController::class, 'index']);
        Route::post('/merge', [\App\Http\Controllers\Api\Admin\WaOrderCandidateController::class, 'merge']);
        Route::post('/{candidate}/split-all', [\App\Http\Controllers\Api\Admin\WaOrderCandidateController::class, 'splitAll']);
        Route::post('/{candidate}/items/{item}/split', [\App\Http\Controllers\Api\Admin\WaOrderCandidateController::class, 'splitItem']);
        Route::post('/{candidate}/move-items', [\App\Http\Controllers\Api\Admin\WaOrderCandidateController::class, 'moveItems']);
        Route::put('/{candidate}', [\App\Http\Controllers\Api\Admin\WaOrderCandidateController::class, 'update']);
        Route::post('/{candidate}/approve', [\App\Http\Controllers\Api\Admin\WaOrderCandidateController::class, 'approve']);
        Route::post('/{candidate}/reject', [\App\Http\Controllers\Api\Admin\WaOrderCandidateController::class, 'reject']);
        Route::post('/{candidate}/duplicate', [\App\Http\Controllers\Api\Admin\WaOrderCandidateController::class, 'markDuplicate']);
        Route::post('/{candidate}/import', [\App\Http\Controllers\Api\Admin\WaOrderCandidateController::class, 'import']);
        Route::post('/{candidate}/rollback', [\App\Http\Controllers\Api\Admin\WaOrderCandidateController::class, 'rollback']);
        Route::delete('/{candidate}', [\App\Http\Controllers\Api\Admin\WaOrderCandidateController::class, 'destroy']);
    });

    // Chat summaries (daily conversation summaries)
    Route::middleware('permission:manage orders')->prefix('chat-summaries')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\Admin\WaChatSummaryController::class, 'index']);
        Route::delete('/{run}', [\App\Http\Controllers\Api\Admin\WaChatSummaryController::class, 'destroy']);
        Route::delete('/{run}/conversation-summary', [\App\Http\Controllers\Api\Admin\WaChatSummaryController::class, 'clearConversationSummary']);
    });

    // User Management
    Route::middleware(['permission:manage users'])->group(function () {
        Route::apiResource('users', \App\Http\Controllers\Api\Admin\UserController::class);
        Route::get('/roles', [\App\Http\Controllers\Api\Admin\RoleController::class, 'index']);
    });

    // Profile Settings
    Route::put('/profile', [\App\Http\Controllers\Api\Admin\ProfileController::class, 'update']);
    Route::put('/profile/password', [\App\Http\Controllers\Api\Admin\ProfileController::class, 'updatePassword']);

    // Notifications
    Route::get('/notifications', [\App\Http\Controllers\NotificationController::class, 'index']);
    Route::get('/notifications/unread-count', [\App\Http\Controllers\NotificationController::class, 'unreadCount']);
    Route::post('/notifications/read-all', [\App\Http\Controllers\NotificationController::class, 'markAllAsRead']);
    Route::post('/notifications/{id}/read', [\App\Http\Controllers\NotificationController::class, 'markAsRead']);
});
