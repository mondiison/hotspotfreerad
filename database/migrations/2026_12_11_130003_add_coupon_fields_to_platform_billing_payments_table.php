<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BillingController::checkout() stashes which coupon was used and how
 * many free months it's worth here at checkout time, since the gateway
 * only ever sees `amount` (already discounted for percentage/fixed) --
 * PlatformBillingConfirmationService::activateSubscription() reads
 * `coupon_free_months` back once payment is CONFIRMED, to extend the
 * new subscription's period, and records the real CouponRedemption
 * ledger row only then (never at checkout time, so an abandoned
 * checkout never consumes a redemption).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_billing_payments', function (Blueprint $table) {
            $table->foreignId('coupon_id')->nullable()->after('billing_plan_id')->constrained()->nullOnDelete();
            $table->unsignedInteger('coupon_free_months')->default(0)->after('coupon_id');
        });
    }

    public function down(): void
    {
        Schema::table('platform_billing_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('coupon_id');
            $table->dropColumn('coupon_free_months');
        });
    }
};
