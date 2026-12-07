<?php

use App\Http\Controllers\Api\AnnouncementController;
use App\Http\Controllers\Api\AuditController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BalanceController;
use App\Http\Controllers\Api\BillingController;
use App\Http\Controllers\Api\ChannelController;
use App\Http\Controllers\Api\CodeController;
use App\Http\Controllers\Api\ConfigTransferController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\InviteController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\LogController;
use App\Http\Controllers\Api\ModelCatalogController;
use App\Http\Controllers\Api\ModelController;
use App\Http\Controllers\Api\OAuthController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PlaygroundController;
use App\Http\Controllers\Api\PointsController;
use App\Http\Controllers\Api\PriceController;
use App\Http\Controllers\Api\ProfitController;
use App\Http\Controllers\Api\RealtimeController;
use App\Http\Controllers\Api\SettingController;
use App\Http\Controllers\Api\SubscriptionController;
use App\Http\Controllers\Api\TokenController;
use App\Http\Controllers\Api\ToolController;
use App\Http\Controllers\Api\UsageController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\WalletController;
use App\Http\Controllers\Api\WorkspaceController;
use Illuminate\Support\Facades\Route;

Route::get('public/pricing', [PriceController::class, 'publicIndex']);
Route::get('public/models', [ModelCatalogController::class, 'index']);
Route::get('public/announcements', [AnnouncementController::class, 'publicIndex']);

Route::post('pay/notify', [PaymentController::class, 'notify']);
Route::post('internal/realtime/resolve', [RealtimeController::class, 'resolve']);

Route::prefix('auth')->group(function () {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:20,1');
    Route::post('register', [AuthController::class, 'register'])->middleware('throttle:10,1');
    Route::post('forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
    Route::post('reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:10,1');
    Route::get('verify-email', [AuthController::class, 'verifyEmail']);
    Route::get('oauth/{provider}', [OAuthController::class, 'redirect']);
    Route::get('oauth/{provider}/callback', [OAuthController::class, 'callback']);
    Route::get('settings', [SettingController::class, 'publicSettings']);
});

Route::middleware('api.auth')->group(function () {
    Route::get('me', [AuthController::class, 'me']);
    Route::post('logout', [AuthController::class, 'logout']);
    Route::post('password', [AuthController::class, 'changePassword']);
    Route::put('me/billing-priority', [AuthController::class, 'updateBillingPriority']);
    Route::put('me/preferences', [AuthController::class, 'updatePreferences']);
    Route::post('auth/email/resend', [AuthController::class, 'resendVerification'])->middleware('throttle:3,1');

    Route::get('dashboard', [DashboardController::class, 'user']);
    Route::get('models', [ModelController::class, 'available']);
    Route::get('usage', [UsageController::class, 'stats']);
    Route::get('usage/tokens', [UsageController::class, 'tokens']);
    Route::get('announcements', [AnnouncementController::class, 'index']);
    Route::post('announcements/{announcement}/read', [AnnouncementController::class, 'markRead']);
    Route::get('invite', [InviteController::class, 'summary']);
    Route::get('billing/summary', [BillingController::class, 'summary']);
    Route::get('billing/recharges', [BillingController::class, 'recharges']);
    Route::get('billing/export', [BillingController::class, 'export']);
    Route::get('invoice/profiles', [InvoiceController::class, 'profiles']);
    Route::post('invoice/profiles', [InvoiceController::class, 'storeProfile']);
    Route::put('invoice/profiles/{profile}', [InvoiceController::class, 'updateProfile']);
    Route::delete('invoice/profiles/{profile}', [InvoiceController::class, 'destroyProfile']);
    Route::get('invoices', [InvoiceController::class, 'index']);
    Route::post('invoices', [InvoiceController::class, 'store']);

    Route::apiResource('tokens', TokenController::class)->only(['index', 'store', 'update', 'destroy']);
    Route::get('logs', [LogController::class, 'index']);
    Route::post('redeem', [CodeController::class, 'redeem']);
    Route::get('points/transactions', [PointsController::class, 'transactions']);
    Route::post('points/convert', [PointsController::class, 'convert']);
    Route::get('wallet/transactions', [WalletController::class, 'transactions']);
    Route::post('playground/web-search', [PlaygroundController::class, 'webSearch'])->middleware('throttle:12,1');
    Route::get('playground/preflight', [PlaygroundController::class, 'preflight'])->middleware('throttle:20,1');
    Route::get('playground/tools', [ToolController::class, 'index'])->middleware('throttle:60,1');
    Route::post('playground/tools/execute', [ToolController::class, 'execute'])->middleware('throttle:30,1');
    Route::get('playground/workspace', [WorkspaceController::class, 'index'])->middleware('throttle:60,1');
    Route::get('playground/workspace/file', [WorkspaceController::class, 'preview'])->middleware('throttle:60,1');
    Route::post('playground/workspace/rename', [WorkspaceController::class, 'rename'])->middleware('throttle:30,1');
    Route::post('playground/workspace/delete', [WorkspaceController::class, 'delete'])->middleware('throttle:30,1');
    Route::get('recharge/options', [PaymentController::class, 'options']);
    Route::get('recharge/orders', [PaymentController::class, 'orders']);
    Route::post('recharge/orders', [PaymentController::class, 'create']);
    Route::get('plans', [SubscriptionController::class, 'index']);
    Route::post('plans/{plan}/purchase', [SubscriptionController::class, 'purchase']);

    Route::middleware(['admin', 'admin.audit'])->prefix('admin')->group(function () {
        Route::get('dashboard', [DashboardController::class, 'admin']);
        Route::get('usage/tokens', [UsageController::class, 'adminTokens']);
        Route::get('profit', [ProfitController::class, 'index']);

        Route::get('balances', [BalanceController::class, 'index']);
        Route::post('balances/refresh', [BalanceController::class, 'refresh']);
        Route::put('balances/channels/{channel}', [BalanceController::class, 'updateChannel']);
        Route::post('balances/check-alerts', [BalanceController::class, 'checkAlerts']);
        Route::get('balances/settings', [BalanceController::class, 'settings']);
        Route::put('balances/settings', [BalanceController::class, 'saveSettings']);

        Route::get('users/export', [UserController::class, 'export']);
        Route::apiResource('users', UserController::class)->only(['index', 'show', 'store', 'update', 'destroy']);
        Route::post('users/{user}/quota', [UserController::class, 'adjustQuota']);
        Route::post('users/{user}/balance', [UserController::class, 'adjustBalance']);
        Route::post('users/{user}/points', [UserController::class, 'adjustPoints']);
        Route::post('users/{user}/subscription', [UserController::class, 'grantSubscription']);
        Route::post('users/{user}/subscription/{subscription}/cancel', [UserController::class, 'cancelSubscription']);
        Route::post('users/{user}/subscription/{subscription}/extend', [UserController::class, 'extendSubscription']);
        Route::post('users/{user}/password', [UserController::class, 'resetPassword']);

        Route::get('providers', [ChannelController::class, 'providers']);
        Route::post('channels/probe', [ChannelController::class, 'probe']);
        Route::post('channels/probe/test', [ChannelController::class, 'probeTest']);

        Route::apiResource('channels', ChannelController::class);
        Route::post('channels/{channel}/test', [ChannelController::class, 'test']);
        Route::post('channels/{channel}/health', [ChannelController::class, 'health']);
        Route::post('channels/health/all', [ChannelController::class, 'healthAll']);

        Route::apiResource('prices', PriceController::class)->only(['index', 'store', 'update', 'destroy']);

        Route::get('codes', [CodeController::class, 'index']);
        Route::post('codes', [CodeController::class, 'store']);
        Route::delete('codes/{code}', [CodeController::class, 'destroy']);

        Route::get('announcements', [AnnouncementController::class, 'adminIndex']);
        Route::post('announcements', [AnnouncementController::class, 'store']);
        Route::put('announcements/{announcement}', [AnnouncementController::class, 'update']);
        Route::delete('announcements/{announcement}', [AnnouncementController::class, 'destroy']);
        Route::get('invites', [InviteController::class, 'adminIndex']);
        Route::get('invoices', [InvoiceController::class, 'adminIndex']);
        Route::post('invoices/{invoice}/file', [InvoiceController::class, 'adminUpload']);
        Route::post('invoices/{invoice}/generate', [InvoiceController::class, 'adminGenerate']);
        Route::put('invoices/{invoice}', [InvoiceController::class, 'adminUpdate']);

        Route::get('logs', [LogController::class, 'adminIndex']);
        Route::get('logs/export', [LogController::class, 'adminExport']);
        Route::get('audit-logs', [AuditController::class, 'index']);
        Route::get('settings', [SettingController::class, 'adminIndex']);
        Route::put('settings', [SettingController::class, 'update']);
        Route::post('settings/test-mail', [SettingController::class, 'testMail']);

        Route::get('config/export', [ConfigTransferController::class, 'export']);
        Route::post('config/import', [ConfigTransferController::class, 'import']);

        Route::get('payment/settings', [PaymentController::class, 'adminSettings']);
        Route::put('payment/settings', [PaymentController::class, 'saveSettings']);
        Route::get('payment/orders', [PaymentController::class, 'adminOrders']);
        Route::get('payment/orders/export', [PaymentController::class, 'exportAdminOrders']);
        Route::get('payment/summary', [PaymentController::class, 'adminSummary']);
        Route::post('payment/orders/{order}/simulate', [PaymentController::class, 'simulate']);
        Route::get('plans', [SubscriptionController::class, 'adminIndex']);
        Route::post('plans', [SubscriptionController::class, 'adminStore']);
        Route::put('plans/{plan}', [SubscriptionController::class, 'adminUpdate']);
        Route::post('plans/{plan}/grant', [SubscriptionController::class, 'adminGrant']);
    });
});
