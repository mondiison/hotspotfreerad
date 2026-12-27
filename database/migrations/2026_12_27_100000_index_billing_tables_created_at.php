<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-27, live: admin/billing returned 500 with MySQL "1038 Out of sort
 * memory". The page sorted platform_billing_payments by created_at with no
 * index, so MySQL loaded whole rows (including the large JSON payload) into
 * its sort buffer. The pages now sort by id; these indexes keep any other
 * date sort on the billing tables cheap.
 */
return new class extends Migration
{
    private const TABLES = [
        'platform_billing_payments',
        'tenant_billing_subscriptions',
        'client_billing_payments',
        'client_billing_subscriptions',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table) && ! Schema::hasIndex($table, $table.'_created_at_index')) {
                Schema::table($table, fn (Blueprint $t) => $t->index('created_at'));
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table) && Schema::hasIndex($table, $table.'_created_at_index')) {
                Schema::table($table, fn (Blueprint $t) => $t->dropIndex(['created_at']));
            }
        }
    }
};
