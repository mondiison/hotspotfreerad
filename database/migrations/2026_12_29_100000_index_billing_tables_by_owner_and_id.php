<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-28, live: opening one tenant (Maidata) in the app returned 500 with
 * MySQL "1038 Out of sort memory" on
 * `where tenant_id = ? order by id desc limit 10`. The only index starting
 * with tenant_id was (tenant_id, status), so MySQL filtered by tenant and
 * then sorted whole rows (large JSON payloads included) by id. An index on
 * (owner, id) lets it read the newest rows straight off the index, with no
 * sort at all. The 2026-12-27 fix covered the unfiltered lists only.
 */
return new class extends Migration
{
    private const INDEXES = [
        'platform_billing_payments' => 'tenant_id',
        'tenant_billing_subscriptions' => 'tenant_id',
        'client_billing_payments' => 'client_id',
        'client_billing_subscriptions' => 'client_id',
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $owner) {
            $name = "{$table}_{$owner}_id_index";
            if (Schema::hasTable($table) && Schema::hasColumn($table, $owner) && ! Schema::hasIndex($table, $name)) {
                Schema::table($table, fn (Blueprint $t) => $t->index([$owner, 'id'], $name));
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $owner) {
            $name = "{$table}_{$owner}_id_index";
            if (Schema::hasTable($table) && Schema::hasIndex($table, $name)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropIndex($name));
            }
        }
    }
};
