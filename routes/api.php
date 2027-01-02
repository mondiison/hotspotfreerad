<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BrandController;
use App\Http\Controllers\Api\ContentFilterController;
use App\Http\Controllers\Api\CustomerContactController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\HotspotTemplateController;
use App\Http\Controllers\Api\MeController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PackageController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PlatformAdminController;
use App\Http\Controllers\Api\PlatformBillingController;
use App\Http\Controllers\Api\PosDeviceController;
use App\Http\Controllers\Api\PppoeSubscriberController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\RouterConsoleController;
use App\Http\Controllers\Api\RouterProvisioningController;
use App\Http\Controllers\Api\ShopController;
use App\Http\Controllers\Api\SubscriptionController;
use App\Http\Controllers\Api\TenantController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\VoucherBatchController;
use App\Http\Middleware\AuthorizeTenantStaff;
use Illuminate\Support\Facades\Route;

/*
 * The Flutter companion app's API surface -- Phase 1 (vouchers +
 * printing). AuthorizeTenantStaff is reused as-is from the web admin
 * (it's already generic over any route name, keyed through
 * StaffPermissions::forRoute()), so a staff member's access here is
 * governed by the exact same permission map the web sidebar already
 * enforces -- see StaffPermissions' own api.* entries.
 */
// Security audit (2026-12-12): this had zero rate limiting -- the one
// gap in the customer-app-already-throttled pattern routes/api_customer.php
// established. Reuses the same email+IP-keyed `login` limiter the web
// login route uses (AppServiceProvider::registerRateLimiters()).
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login')->name('api.login');

Route::middleware(['auth:sanctum', AuthorizeTenantStaff::class])->group(function (): void {
    Route::post('/logout', [AuthController::class, 'logout'])->name('api.logout');
    Route::get('/me', [MeController::class, 'show'])->name('api.me');
    // Super admins manage tenants from the app (2026-12-27); the controller checks the role.
    Route::get('/tenants', [TenantController::class, 'index'])->name('api.tenants.index');
    Route::post('/tenants', [TenantController::class, 'store'])->name('api.tenants.store');
    Route::get('/tenants/{tenant:id}', [TenantController::class, 'show'])->name('api.tenants.show');
    Route::post('/tenants/{tenant:id}/payments', [TenantController::class, 'recordPayment'])->name('api.tenants.payments');
    Route::post('/tenants/{tenant:id}/renewal-coupon', [TenantController::class, 'setRenewalCoupon'])->name('api.tenants.renewal-coupon');
    Route::post('/tenants/{tenant:id}/remind', [TenantController::class, 'sendReminder'])->name('api.tenants.remind');
    Route::post('/tenants/{tenant:id}/plan', [TenantController::class, 'setPlan'])->name('api.tenants.plan');
    Route::post('/tenants/{tenant:id}/end-date', [TenantController::class, 'setEndDate'])->name('api.tenants.end-date');
    Route::post('/tenants/{tenant:id}/active', [TenantController::class, 'setActive'])->name('api.tenants.active');
    Route::post('/tenants/{tenant:id}/reset-link', [TenantController::class, 'sendResetLink'])->name('api.tenants.reset-link');
    // Super-admin platform screens (2026-12-28); the controller checks the role.
    Route::get('/platform/withdrawals', [PlatformAdminController::class, 'withdrawals'])->name('api.platform.withdrawals');
    Route::post('/platform/withdrawals/{withdrawal}', [PlatformAdminController::class, 'updateWithdrawal'])->name('api.platform.withdrawals.update');
    Route::get('/platform/billing', [PlatformAdminController::class, 'billing'])->name('api.platform.billing');
    Route::get('/platform/security-activity', [PlatformAdminController::class, 'securityActivity'])->name('api.platform.security-activity');
    Route::get('/platform/email-settings', [PlatformAdminController::class, 'emailSettings'])->name('api.platform.email-settings');
    Route::put('/platform/email-settings', [PlatformAdminController::class, 'updateEmailSettings'])->name('api.platform.email-settings.update');
    Route::get('/platform/renewal-coupon', [PlatformAdminController::class, 'renewalCoupon'])->name('api.platform.renewal-coupon');
    Route::put('/platform/renewal-coupon', [PlatformAdminController::class, 'updateRenewalCoupon'])->name('api.platform.renewal-coupon.update');

    // Own profile from the app (2026-12-27): name, photo, password.
    Route::post('/profile', [ProfileController::class, 'update'])->name('api.profile.update');

    // Security audit (2026-12-12): "active devices, revoke this one" --
    // see DeviceController's own docblock. Shared-account routes like
    // api.me/api.logout above, allowed unconditionally since a user can
    // only ever act on their own tokens.
    // Phase 4 (2026-12-18): notifications, preferences and push tokens.
    Route::get('/notifications', [NotificationController::class, 'index'])->name('api.notifications.index');
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount'])->name('api.notifications.unread-count');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('api.notifications.read-all');
    Route::post('/notifications/test', [NotificationController::class, 'test'])->name('api.notifications.test');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'markRead'])->name('api.notifications.read');
    Route::get('/notification-preferences', [NotificationController::class, 'preferences'])->name('api.notifications.preferences');
    Route::put('/notification-preferences', [NotificationController::class, 'updatePreferences'])->name('api.notifications.preferences-update');
    Route::post('/push-tokens', [NotificationController::class, 'registerPushToken'])->name('api.notifications.push-register');
    Route::delete('/push-tokens', [NotificationController::class, 'forgetPushToken'])->name('api.notifications.push-forget');
    Route::get('/devices', [DeviceController::class, 'index'])->name('api.devices.index');
    Route::delete('/devices/{tokenId}', [DeviceController::class, 'destroy'])->name('api.devices.destroy');
    Route::get('/shops', [ShopController::class, 'index'])->name('api.shops.index');

    // "the kpi and stats on the mobile app have not change" (2026-12-12) --
    // the Home screen's own window onto the same "Needs Your Attention"
    // oversight figures the web admin dashboard already shows.
    Route::get('/dashboard/attention', [DashboardController::class, 'attention'])->name('api.dashboard.attention');
    Route::get('/dashboard/glance', [DashboardController::class, 'glance'])->name('api.dashboard.glance');
    // The tenant's own platform subscription (2026-12-27); tenant admins only.
    Route::get('/platform-billing', [PlatformBillingController::class, 'status'])->name('api.platform-billing.status');

    // "report section with statistic of expenses, income per shop filter
    // available" (2026-12-11) -- the operator app's own window onto the
    // same SalesReportService the web admin/reports/sales page already
    // uses, including its shop_id filter.
    Route::get('/reports/sales', [ReportController::class, 'sales'])->name('api.reports.sales');

    // "tenant admin should be able to register shop, and add register/
    // assigned user to a shop" (2026-12-11) -- both deliberately NOT added
    // to StaffPermissions::ROUTE_PERMISSIONS (see that file's own comment),
    // so tenant_staff is denied by default; each controller action also
    // explicitly checks isSuperAdmin()/isTenantAdmin() as a second layer.
    Route::post('/shops', [ShopController::class, 'store'])->name('api.shop-management.store');
    // 2026-12-26: edit a shop and the tenant brand from the app, same reach.
    Route::get('/shops/{shop}/settings', [ShopController::class, 'show'])->name('api.shop-management.show');
    Route::put('/shops/{shop}', [ShopController::class, 'update'])->name('api.shop-management.update');
    Route::get('/brand', [BrandController::class, 'show'])->name('api.brand.show');
    Route::post('/brand', [BrandController::class, 'update'])->name('api.brand.update');
    Route::get('/users', [UserController::class, 'index'])->name('api.user-management.index');
    Route::post('/users', [UserController::class, 'store'])->name('api.user-management.store');

    Route::get('/shops/{shop}/content-filter', [ContentFilterController::class, 'show'])->name('api.content-filter.show');
    Route::put('/shops/{shop}/content-filter', [ContentFilterController::class, 'update'])->name('api.content-filter.update');
    Route::get('/shops/{shop}/hotspot-template', [HotspotTemplateController::class, 'show'])->name('api.hotspot-template.show');
    Route::post('/shops/{shop}/hotspot-template', [HotspotTemplateController::class, 'update'])->name('api.hotspot-template.update');
    Route::get('/shops/{shop}/hotspot-template/preview-url', [HotspotTemplateController::class, 'previewUrl'])->name('api.hotspot-template.preview-url');
    Route::post('/shops/{shop}/hotspot-template/design', [HotspotTemplateController::class, 'updateDesign'])->name('api.hotspot-template.design');
    Route::post('/shops/{shop}/hotspot-template/background', [HotspotTemplateController::class, 'uploadBackground'])->name('api.hotspot-template.background');
    Route::delete('/shops/{shop}/hotspot-template/background', [HotspotTemplateController::class, 'removeBackground'])->name('api.hotspot-template.background-remove');

    // Plans for tenant admins/operators on mobile (2026-12-18).
    Route::get('/packages', [PackageController::class, 'index'])->name('api.packages.index');
    Route::post('/packages', [PackageController::class, 'store'])->name('api.packages.store');
    Route::put('/packages/{package}', [PackageController::class, 'update'])->name('api.packages.update');
    Route::delete('/packages/{package}', [PackageController::class, 'destroy'])->name('api.packages.destroy');

    Route::get('/pppoe-subscribers', [PppoeSubscriberController::class, 'index'])->name('api.pppoe-subscribers.index');
    Route::post('/pppoe-subscribers', [PppoeSubscriberController::class, 'store'])->name('api.pppoe-subscribers.store');
    Route::get('/pppoe-subscribers/packages', [PppoeSubscriberController::class, 'packages'])->name('api.pppoe-subscribers.packages');
    Route::post('/pppoe-subscribers/{pppoeSubscriber}/renew', [PppoeSubscriberController::class, 'renew'])->name('api.pppoe-subscribers.renew');
    Route::post('/pppoe-subscribers/{pppoeSubscriber}/sync', [PppoeSubscriberController::class, 'sync'])->name('api.pppoe-subscribers.sync');

    Route::get('/pos-devices', [PosDeviceController::class, 'index'])->name('api.pos-devices.index');
    Route::post('/pos-devices', [PosDeviceController::class, 'store'])->name('api.pos-devices.store');
    Route::post('/pos-devices/{posDevice}/renew', [PosDeviceController::class, 'renew'])->name('api.pos-devices.renew');
    Route::post('/pos-devices/{posDevice}/sync', [PosDeviceController::class, 'sync'])->name('api.pos-devices.sync');
    Route::get('/pos-devices/{posDevice}/history', [PosDeviceController::class, 'history'])->name('api.pos-devices.history');

    Route::get('/subscriptions', [SubscriptionController::class, 'index'])->name('api.subscriptions.index');
    Route::post('/subscriptions/{subscription}/change-mac', [SubscriptionController::class, 'changeMac'])->name('api.subscriptions.change-mac');
    Route::get('/customer-contacts', [CustomerContactController::class, 'index'])->name('api.customer-contacts.index');

    Route::get('/voucher-batches', [VoucherBatchController::class, 'index'])->name('api.voucher-batches.index');
    Route::post('/voucher-batches', [VoucherBatchController::class, 'store'])->name('api.voucher-batches.store');
    Route::get('/voucher-batches/{voucherBatch}', [VoucherBatchController::class, 'show'])->name('api.voucher-batches.show');
    Route::post('/voucher-batches/{voucherBatch}/void-unused', [VoucherBatchController::class, 'voidUnused'])->name('api.voucher-batches.void-unused');
    Route::get('/voucher-batches/{voucherBatch}/archive-challenge', [VoucherBatchController::class, 'archiveChallenge'])->name('api.voucher-batches.archive-challenge');
    Route::post('/voucher-batches/{voucherBatch}/archive', [VoucherBatchController::class, 'archiveBatch'])->name('api.voucher-batches.archive');
    Route::post('/voucher-batches/{voucherBatch}/restore', [VoucherBatchController::class, 'restoreBatch'])->name('api.voucher-batches.restore');
    Route::post('/vouchers/{voucher}/mark-sold', [VoucherBatchController::class, 'markVoucherSold'])->name('api.vouchers.mark-sold');
    Route::get('/vouchers/awaiting-redemption', [VoucherBatchController::class, 'awaitingRedemption'])->name('api.vouchers.awaiting-redemption');

    // Reseller model Phase 3 (2026-11-14): zero-touch router provisioning.
    // Deliberately NOT added to StaffPermissions::ROUTE_PERMISSIONS -- that
    // omission is what makes these tenant_admin-only (super_admin too, both
    // bypass the map entirely); tenant_staff is denied by default for any
    // route missing from it, the same way admin.billing/admin.tenants are.
    Route::post('/router-provisioning', [RouterProvisioningController::class, 'store'])->name('api.router-provisioning.store');
    Route::get('/router-provisioning/plan-features', [RouterProvisioningController::class, 'planFeatures'])->name('api.router-provisioning.plan-features');
    Route::get('/router-provisioning/catalog-match', [RouterProvisioningController::class, 'catalogMatch'])->name('api.router-provisioning.catalog-match');
    Route::post('/router-provisioning/{router}/mark-pushed', [RouterProvisioningController::class, 'markBootstrapPushed'])->name('api.router-provisioning.mark-pushed');
    Route::post('/router-provisioning/{router}/zerotier-node-id', [RouterProvisioningController::class, 'saveZeroTierNodeId'])->name('api.router-provisioning.zerotier-node-id');
    Route::get('/router-provisioning/{router}/status', [RouterProvisioningController::class, 'status'])->name('api.router-provisioning.status');
    Route::get('/router-provisioning/{router}/setup-flyer', [RouterProvisioningController::class, 'setupFlyer'])->name('api.router-provisioning.setup-flyer');

    // Remote access (2026-11-18): hands tenant_admin the router's tunnel IP
    // plus a dedicated, read-only RouterOS login for their own Winbox/SSH/
    // WebFig client, and a narrow, server-mediated SSID-change action for
    // the one genuinely safe write this feature offers. Deliberately NOT
    // added to StaffPermissions::ROUTE_PERMISSIONS -- same precedent as
    // router-provisioning above, tenant_admin/super_admin only.
    //
    // index()/onlineSessions() are the one exception (2026-12-11, "the
    // user only see the data of that shop (voucher/transaction/router/
    // expenses)") -- plain read-only router status, named under their own
    // api.router-list prefix specifically so granting it the ROUTERS staff
    // permission below can never also widen reach to credentials()/
    // updateSsid()/updateMgmtSsid()/updateMgmtWifiPassword(), which all
    // still share the undisturbed api.routers prefix and so stay
    // tenant_admin/super_admin only exactly as before.
    Route::get('/routers', [RouterConsoleController::class, 'index'])->name('api.router-list.index');
    Route::get('/online-sessions', [RouterConsoleController::class, 'onlineSessions'])->name('api.router-list.online-sessions');
    Route::get('/routers/{router}/overview', [RouterConsoleController::class, 'overview'])->name('api.router-list.overview');
    Route::get('/routers/{router}/availability', [RouterConsoleController::class, 'availability'])->name('api.router-list.availability');
    Route::get('/routers/{router}/metrics', [RouterConsoleController::class, 'metrics'])->name('api.router-list.metrics');
    Route::get('/routers/{router}/network-clients', [RouterConsoleController::class, 'networkClients'])->name('api.router-list.network-clients');
    Route::get('/routers/{router}/network-clients/{network}', [RouterConsoleController::class, 'networkClientDevices'])->name('api.router-list.network-client-devices');
    Route::get('/routers/{router}/unregistered-devices/{network}', [RouterConsoleController::class, 'unregisteredDevices'])->name('api.router-list.unregistered-devices');
    Route::get('/routers/{router}/credentials', [RouterConsoleController::class, 'credentials'])->name('api.routers.credentials');
    Route::get('/routers/{router}/network-doc', [RouterConsoleController::class, 'networkDoc'])->name('api.routers.network-doc');
    Route::post('/routers/{router}/network-doc/live-check', [RouterConsoleController::class, 'networkDocLiveCheck'])->name('api.routers.network-doc-live-check');
    Route::get('/routers/{router}/network-doc/pdf', [RouterConsoleController::class, 'networkDocPdf'])->name('api.routers.network-doc-pdf');
    Route::post('/routers/{router}/ssid', [RouterConsoleController::class, 'updateSsid'])->name('api.routers.ssid');
    Route::post('/routers/{router}/anti-tethering', [RouterConsoleController::class, 'updateAntiTethering'])->name('api.routers.anti-tethering');
    Route::post('/routers/{router}/mgmt-ssid', [RouterConsoleController::class, 'updateMgmtSsid'])->name('api.routers.mgmt-ssid');
    Route::post('/routers/{router}/mgmt-wifi-password', [RouterConsoleController::class, 'updateMgmtWifiPassword'])->name('api.routers.mgmt-wifi-password');
    Route::post('/routers/{router}/pos-ssid', [RouterConsoleController::class, 'updatePosSsid'])->name('api.routers.pos-ssid');
    Route::post('/routers/{router}/pos-wifi-password', [RouterConsoleController::class, 'updatePosWifiPassword'])->name('api.routers.pos-wifi-password');

    // "Tenant should be able to track expenses and see/export report"
    // (2026-12-11) -- mapped to StaffPermissions::EXPENSES above, same
    // permission key admin.expenses/admin.expense-categories already use.
    Route::get('/expenses', [ExpenseController::class, 'index'])->name('api.expenses.index');
    Route::post('/expenses', [ExpenseController::class, 'store'])->name('api.expenses.store');
    Route::get('/expenses/summary', [ExpenseController::class, 'summary'])->name('api.expenses.summary');
    Route::get('/expense-categories', [ExpenseController::class, 'categories'])->name('api.expenses.categories');
    Route::post('/expenses/{expense}/cancel-recurring', [ExpenseController::class, 'cancelRecurring'])->name('api.expenses.cancel-recurring');

    // "Transactions is missing in the features" (2026-12-11) -- mapped to
    // StaffPermissions::PAYMENTS above, same permission key admin.payments
    // already uses.
    Route::get('/payments', [PaymentController::class, 'index'])->name('api.payments.index');
    Route::post('/payments/{paymentId}/reprovision', [PaymentController::class, 'reprovision'])->name('api.payments.reprovision');
    Route::post('/payments/{paymentId}/recover-access', [PaymentController::class, 'recoverAccess'])->name('api.payments.recover-access');
    Route::post('/payments/{paymentId}/verify', [PaymentController::class, 'verify'])->name('api.payments.verify');
});
