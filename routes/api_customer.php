<?php

use App\Http\Controllers\Api\Customer\AuthController;
use App\Http\Controllers\Api\Customer\SubscriptionController;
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
});
