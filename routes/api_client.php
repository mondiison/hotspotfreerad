<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\Client\BillingController;
use App\Http\Controllers\Api\Client\BrandingController;
use App\Http\Controllers\Api\Client\PackageController;
use App\Http\Controllers\Api\Client\PaymentController;
use App\Http\Controllers\Api\Client\PaymentSettingsController;
use App\Http\Controllers\Api\Client\ReportController;
use App\Http\Controllers\Api\Client\RouterController;
use App\Http\Controllers\Api\Client\RouterProvisioningController;
use App\Http\Controllers\Api\Client\ShopController;
use App\Http\Controllers\Api\Client\SupportController;
use App\Http\Controllers\Api\Client\VoucherBatchController;
use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\Api\MeController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Middleware\AuthorizeClientApi;
use Illuminate\Support\Facades\Route;

/*
 * The mobile app's Client-role surface (2026-12-08, Part C of the reseller
 * model) -- a genuinely separate route file/prefix from routes/api.php
 * (the operator/tenant_admin/tenant_staff surface), mirroring the exact
 * pattern routes/api_customer.php already established for a second
 * Sanctum-tokenable audience. Reuses the operator app's existing
 * POST /api/login (role-agnostic, a Client is still a plain User row) --
 * only the routes a token can be USED against differ, gated by
 * AuthorizeClientApi (the mobile sibling of the web AuthorizeClient
 * middleware -- same billing-lapse gate, reused as-is).
 */
Route::middleware(['auth:sanctum', AuthorizeClientApi::class])->group(function (): void {
    Route::post('/logout', [AuthController::class, 'logout'])->name('api.client.logout');
    Route::get('/me', [MeController::class, 'show'])->name('api.client.me');
    Route::post('/profile', [ProfileController::class, 'update'])->name('api.client.profile.update');

    // Security audit (2026-12-12) -- the Client-role mirror of
    // api.devices.*, reusing the exact same role-agnostic DeviceController
    // ($request->user()->tokens() needs no TenantAccess/ClientAccess
    // scoping, a user can only ever act on their own tokens).
    // Phase 4 (2026-12-18): notifications, preferences and push tokens.
    Route::get('/notifications', [NotificationController::class, 'index'])->name('api.client.notifications.index');
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount'])->name('api.client.notifications.unread-count');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('api.client.notifications.read-all');
    Route::post('/notifications/test', [NotificationController::class, 'test'])->name('api.client.notifications.test');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'markRead'])->name('api.client.notifications.read');
    Route::get('/notification-preferences', [NotificationController::class, 'preferences'])->name('api.client.notifications.preferences');
    Route::put('/notification-preferences', [NotificationController::class, 'updatePreferences'])->name('api.client.notifications.preferences-update');
    Route::post('/push-tokens', [NotificationController::class, 'registerPushToken'])->name('api.client.notifications.push-register');
    Route::delete('/push-tokens', [NotificationController::class, 'forgetPushToken'])->name('api.client.notifications.push-forget');
    Route::get('/devices', [DeviceController::class, 'index'])->name('api.client.devices.index');
    Route::delete('/devices/{tokenId}', [DeviceController::class, 'destroy'])->name('api.client.devices.destroy');

    Route::get('/shops', [ShopController::class, 'index'])->name('api.client.shops.index');

    Route::get('/payments', [PaymentController::class, 'index'])->name('api.client.payments.index');

    Route::get('/packages', [PackageController::class, 'index'])->name('api.client.packages.index');
    Route::post('/packages', [PackageController::class, 'store'])->name('api.client.packages.store');
    Route::put('/packages/{package}', [PackageController::class, 'update'])->name('api.client.packages.update');
    Route::delete('/packages/{package}', [PackageController::class, 'destroy'])->name('api.client.packages.destroy');

    Route::get('/voucher-batches', [VoucherBatchController::class, 'index'])->name('api.client.voucher-batches.index');
    Route::get('/vouchers/awaiting-redemption', [VoucherBatchController::class, 'awaitingRedemption'])->name('api.client.vouchers.awaiting-redemption');
    Route::post('/voucher-batches', [VoucherBatchController::class, 'store'])->name('api.client.voucher-batches.store');
    Route::get('/voucher-batches/{voucherBatch}', [VoucherBatchController::class, 'show'])->name('api.client.voucher-batches.show');
    Route::post('/voucher-batches/{voucherBatch}/void-unused', [VoucherBatchController::class, 'voidUnused'])->name('api.client.voucher-batches.void-unused');
    Route::post('/vouchers/{voucher}/mark-sold', [VoucherBatchController::class, 'markVoucherSold'])->name('api.client.vouchers.mark-sold');

    Route::get('/routers', [RouterController::class, 'index'])->name('api.client.routers.index');
    Route::get('/online-sessions', [RouterController::class, 'onlineSessions'])->name('api.client.online-sessions');
    // 2026-12-11: the credentials route is deliberately gone, not gated --
    // see RouterController::class's own docblock for why a Client can
    // never reach it at all now, not just an abort_unless() check.
    Route::post('/routers/{router}/ssid', [RouterController::class, 'updateSsid'])->name('api.client.routers.ssid');
    Route::post('/routers/{router}/mgmt-ssid', [RouterController::class, 'updateMgmtSsid'])->name('api.client.routers.mgmt-ssid');
    Route::post('/routers/{router}/mgmt-wifi-password', [RouterController::class, 'updateMgmtWifiPassword'])->name('api.client.routers.mgmt-wifi-password');
    Route::post('/routers/{router}/pos-ssid', [RouterController::class, 'updatePosSsid'])->name('api.client.routers.pos-ssid');
    Route::post('/routers/{router}/pos-wifi-password', [RouterController::class, 'updatePosWifiPassword'])->name('api.client.routers.pos-wifi-password');

    Route::post('/router-provisioning', [RouterProvisioningController::class, 'store'])->name('api.client.router-provisioning.store');
    Route::get('/router-provisioning/plan-features', [RouterProvisioningController::class, 'planFeatures'])->name('api.client.router-provisioning.plan-features');
    Route::get('/router-provisioning/catalog-match', [RouterProvisioningController::class, 'catalogMatch'])->name('api.client.router-provisioning.catalog-match');
    Route::post('/router-provisioning/{router}/mark-pushed', [RouterProvisioningController::class, 'markBootstrapPushed'])->name('api.client.router-provisioning.mark-pushed');
    Route::post('/router-provisioning/{router}/zerotier-node-id', [RouterProvisioningController::class, 'saveZeroTierNodeId'])->name('api.client.router-provisioning.zerotier-node-id');
    Route::get('/router-provisioning/{router}/status', [RouterProvisioningController::class, 'status'])->name('api.client.router-provisioning.status');
    Route::get('/router-provisioning/{router}/setup-flyer', [RouterProvisioningController::class, 'setupFlyer'])->name('api.client.router-provisioning.setup-flyer');

    Route::get('/billing/plans', [BillingController::class, 'plans'])->name('api.client.billing.plans');
    Route::get('/billing/status', [BillingController::class, 'status'])->name('api.client.billing.status');
    Route::post('/billing/checkout', [BillingController::class, 'checkout'])->name('api.client.billing.checkout');

    Route::get('/shops/{shop}/payment-settings', [PaymentSettingsController::class, 'show'])->name('api.client.payment-settings.show');
    Route::put('/shops/{shop}/payment-settings', [PaymentSettingsController::class, 'update'])->name('api.client.payment-settings.update');

    Route::get('/shops/{shop}/branding', [BrandingController::class, 'show'])->name('api.client.branding.show');
    Route::put('/shops/{shop}/branding', [BrandingController::class, 'update'])->name('api.client.branding.update');

    Route::get('/reports/sales', [ReportController::class, 'sales'])->name('api.client.reports.sales');

    Route::get('/support', [SupportController::class, 'index'])->name('api.client.support.show');
});
