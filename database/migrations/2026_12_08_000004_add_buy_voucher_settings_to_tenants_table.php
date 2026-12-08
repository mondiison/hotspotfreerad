<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Direct live report (2026-12): a customer's "buy a voucher for later"
 * checkout (see HotspotPaymentConfirmationService::markPaidAndGrantAccess()/
 * VoucherManagementService::createVoucherForPayment()) always generated a
 * fixed 'BUY' prefix + 10-char code, with no way for a tenant to change
 * either. Defaults match the previous hardcoded values exactly, so an
 * already-live tenant generates byte-identical codes until they explicitly
 * change this on their own Brand settings page.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->string('buy_voucher_prefix', 10)->default('BUY')->after('contact_address');
            $table->unsignedTinyInteger('buy_voucher_code_length')->default(10)->after('buy_voucher_prefix');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn(['buy_voucher_prefix', 'buy_voucher_code_length']);
        });
    }
};
