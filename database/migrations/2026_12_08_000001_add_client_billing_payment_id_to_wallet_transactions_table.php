<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Backs a new wallet-transaction type: a tenant_admin's commission
     * credit when one of their Clients pays a platform-wide subscription
     * (the platform receives the payment directly; the owning tenant's
     * wallet gets credited a commission cut). Mirrors payment_id's existing
     * shape exactly, just pointed at client_billing_payments instead of
     * payments -- the two are deliberately separate FKs rather than one
     * polymorphic column, matching how wallet_withdrawal_id already sits
     * alongside payment_id rather than being merged into it.
     */
    public function up(): void
    {
        Schema::table('wallet_transactions', function (Blueprint $table) {
            $table->foreignId('client_billing_payment_id')->nullable()->after('payment_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('wallet_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('client_billing_payment_id');
        });
    }
};
