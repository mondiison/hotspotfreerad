<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-28: follow-up to the "Out of sort memory" fixes. These lists are
 * sorted by date but had no index to read that order from, so MySQL sorted
 * whole rows (payments carry full gateway responses in JSON). Indexes for
 * the orders the app and admin actually use.
 */
return new class extends Migration
{
    /** @var array<string, array<int, array<int, string>>> */
    private const INDEXES = [
        'payments' => [['created_at'], ['shop_id', 'created_at'], ['status', 'created_at']],
        'security_activities' => [['created_at']],
        'notifications' => [['notifiable_type', 'notifiable_id', 'created_at']],
        'customer_notifications' => [['customer_account_id', 'created_at']],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            foreach ($indexes as $columns) {
                $name = $table.'_'.implode('_', $columns).'_index';
                if (Schema::hasTable($table) && ! Schema::hasIndex($table, $name)) {
                    Schema::table($table, fn (Blueprint $t) => $t->index($columns, $name));
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            foreach ($indexes as $columns) {
                $name = $table.'_'.implode('_', $columns).'_index';
                if (Schema::hasTable($table) && Schema::hasIndex($table, $name)) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropIndex($name));
                }
            }
        }
    }
};
