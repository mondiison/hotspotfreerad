<?php

use App\Http\Controllers\Api\Customer\AuthController;
use App\Http\Controllers\Api\Customer\CheckoutController;
use App\Http\Controllers\Api\Customer\DeviceTokenController;
use App\Http\Controllers\Api\Customer\NotificationController;
use App\Http\Controllers\Api\Customer\PackageController;
use App\Http\Controllers\Api\Customer\ShopController;
use App\Http\Controllers\Api\Customer\SubscriptionController;
use App\Http\Controllers\Api\Customer\VoucherController;
use App\Http\Middleware\EnsureCustomerToken;
use Illuminate\Support\Facades\Route;

/*
 * The customer mobile app's API -- deliberately a completely separate
 * route file/prefix from the operator app's routes/api.php, so a customer
 * token is never even reachable from the same route table a misrouted
 * check might accidentally match against. See EnsureCustomerToken for the
 * second, construction-level guarantee this never crosses with the
 * operator app's auth.
 */
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:6,1')->name('api.customer.register');
Route::post('/resend-otp', [AuthController::class, 'resendOtp'])->middleware('throttle:6,1')->name('api.customer.resend-otp');
Route::post('/complete-registration', [AuthController::class, 'completeRegistration'])->middleware('throttle:6,1')->name('api.customer.complete-registration');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1')->name('api.customer.login');

Route::middleware(['auth:sanctum', EnsureCustomerToken::class])->group(function (): void {
    Route::post('/logout', [AuthController::class, 'logout'])->name('api.customer.logout');
    Route::get('/me', [AuthController::class, 'me'])->name('api.customer.me');
    Route::get('/subscriptions', [SubscriptionController::class, 'index'])->name('api.customer.subscriptions');

    Route::post('/device-tokens', [DeviceTokenController::class, 'store'])->name('api.customer.device-tokens.store');
    Route::delete('/device-tokens', [DeviceTokenController::class, 'destroy'])->name('api.customer.device-tokens.destroy');

    Route::get('/notifications', [NotificationController::class, 'index'])->name('api.customer.notifications.index');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'markRead'])->name('api.customer.notifications.read');

    Route::get('/shops', [ShopController::class, 'index'])->name('api.customer.shops.index');
    Route::get('/shops/{shop}/packages', [PackageController::class, 'index'])->name('api.customer.shops.packages');
    Route::post('/checkout', [CheckoutController::class, 'store'])->name('api.customer.checkout');
    Route::get('/vouchers', [VoucherController::class, 'index'])->name('api.customer.vouchers.index');
    Route::post('/vouchers/redeem', [VoucherController::class, 'redeem'])->name('api.customer.vouchers.redeem');
});
