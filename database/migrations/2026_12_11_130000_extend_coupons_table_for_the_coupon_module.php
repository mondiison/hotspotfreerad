<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-11, direct request: "build coupon module and connect it to the
 * billing system." A `coupons` table + bare `Coupon` model already
 * existed (2026-06-27, confirmed by grep to have zero references anywhere
 * in the app -- original skeleton scaffolding, never a real feature).
 * Extended here rather than dropped/recreated, matching this codebase's
 * own habit of additive migrations onto an existing table -- `code`/
 * `discount_type` (doubles as this feature's `type`: percentage|fixed|
 * free_period)/`discount_value`/`expires_at` are reused as-is.
 *
 * `max_uses` was a NOT-NULL, default-100 counter -- made nullable here
 * (null = unlimited redemptions), since the table is confirmed empty so
 * there's no ambiguous existing data to reconcile, unlike a similar prior
 * default-lowering migration on `tenants.buy_voucher_code_length`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coupons', function (Blueprint $table) {
            $table->unsignedInteger('max_uses')->nullable()->default(null)->change();
            $table->string('currency', 3)->nullable()->after('discount_value');
            $table->boolean('is_active')->default(true)->after('used_count');
            $table->text('notes')->nullable()->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('coupons', function (Blueprint $table) {
            $table->dropColumn(['currency', 'is_active', 'notes']);
            $table->unsignedInteger('max_uses')->default(100)->change();
        });
    }
};
