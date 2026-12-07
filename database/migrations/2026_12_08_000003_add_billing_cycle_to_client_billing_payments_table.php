<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * So ClientBillingConfirmationService::activateSubscription() can read
     * back which cycle a checkout was for directly off the payment row,
     * rather than digging through payload -- mirrors
     * client_billing_subscriptions.billing_cycle's exact shape.
     */
    public function up(): void
    {
        Schema::table('client_billing_payments', function (Blueprint $table) {
            $table->string('billing_cycle')->default('monthly')->after('amount');
        });
    }

    public function down(): void
    {
        Schema::table('client_billing_payments', function (Blueprint $table) {
            $table->dropColumn('billing_cycle');
        });
    }
};
