<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-11, direct request ("reduce the length of recovery voucher and
 * BUY-voucher, 6 digits should be enough since it has prefix... or make
 * configurable by tenant admin"): TenantBrandService/VoucherManagementService
 * already lower their own application-level fallback from 10 to 6
 * (TenantBrandService::MIN_VOUCHER_CODE_LENGTH), but that fallback never
 * actually fires -- the column itself has had a hardcoded ->default(10)
 * since it was first added (2026_12_08_000004_...), so every tenant's
 * buy_voucher_code_length is already 10, never null, from the moment the
 * row is created.
 *
 * Backfills every row still sitting at the untouched 10 down to 6 -- this
 * can't distinguish "never touched" from "an admin deliberately typed 10
 * back in" (both look identical in the column), but the risk is accepted
 * as low given this only governs a cosmetic voucher-code length, not
 * anything security-sensitive; an admin who does want 10 can simply
 * re-save it from the Brand settings page.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->unsignedTinyInteger('buy_voucher_code_length')->default(6)->change();
        });

        DB::table('tenants')->where('buy_voucher_code_length', 10)->update(['buy_voucher_code_length' => 6]);
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->unsignedTinyInteger('buy_voucher_code_length')->default(10)->change();
        });
    }
};
