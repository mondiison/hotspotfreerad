<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Mirrors bootstrap_pushed_at/auto_provisioned_at's exact shape --
     * tracks whether RouterAutoProvisioningService has already made its one
     * automatic Fresh Infrastructure Script push for a zero-touch-onboarded
     * router that enabled built-in Wi-Fi. Fresh Infrastructure Script is
     * deliberately not idempotent (documented elsewhere in this codebase),
     * so this timestamp is what stops it from being pushed more than once
     * automatically.
     */
    public function up(): void
    {
        Schema::table('routers', function (Blueprint $table) {
            $table->timestamp('fresh_infrastructure_pushed_at')->nullable()->after('bootstrap_pushed_at');
        });
    }

    public function down(): void
    {
        Schema::table('routers', function (Blueprint $table) {
            $table->dropColumn('fresh_infrastructure_pushed_at');
        });
    }
};
