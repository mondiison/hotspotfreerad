<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An append-only ledger, not a mutable counter -- the same "ledger over
 * counter" precedent wallet_transactions/trial_redemptions already
 * established in this codebase -- so "one redemption per tenant" and the
 * global max_uses cap can both be enforced by a real query
 * (CouponService::resolveForCheckout()) instead of trusting a column
 * that could drift. `payload` snapshots the coupon's own type/value at
 * the moment of redemption, so editing or deleting a coupon later never
 * rewrites what a tenant actually received.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coupon_redemptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coupon_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tenant_billing_subscription_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('discount_amount', 10, 2)->default(0);
            $table->unsignedInteger('free_months_granted')->default(0);
            $table->json('payload')->nullable();
            $table->timestamps();

            $table->index(['coupon_id', 'tenant_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('coupon_redemptions');
    }
};
