<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * client_billing_plans/client_billing_subscriptions both have zero rows
     * in production at the time of this change (confirmed directly before
     * writing it) -- this feature has never actually been used yet, so
     * moving plan ownership from per-tenant to platform-wide (per direct
     * request: "super admin would handle the plans and pricing") carries no
     * real data-migration risk. Keeping the same table/model names
     * (ClientBillingPlan/ClientBillingSubscription) rather than renaming --
     * only the ownership dimension changes.
     */
    public function up(): void
    {
        Schema::table('client_billing_plans', function (Blueprint $table) {
            // Confirmed live on production (2026-12-08): MySQL refuses to
            // drop an index while a foreign key still depends on it
            // ("Cannot drop index ... needed in a foreign key constraint",
            // error 1553) -- the FK itself has to go first. Local dev's
            // SQLite test DB never enforces this ordering, which is why
            // this wasn't caught until it actually ran against MySQL.
            $table->dropForeign(['tenant_id']);
            $table->dropIndex(['tenant_id', 'is_active']);
            $table->dropColumn('tenant_id');
            $table->decimal('annual_price', 10, 2)->nullable()->after('price');
        });

        Schema::table('client_billing_subscriptions', function (Blueprint $table) {
            $table->string('billing_cycle')->default('monthly')->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('client_billing_subscriptions', function (Blueprint $table) {
            $table->dropColumn('billing_cycle');
        });

        Schema::table('client_billing_plans', function (Blueprint $table) {
            $table->dropColumn('annual_price');
            $table->foreignId('tenant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->index(['tenant_id', 'is_active']);
        });
    }
};
