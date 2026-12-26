<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Content filter (2026-12-26): a shop blocks adult/malware sites, ready-made
 * categories (betting, social media, streaming) and its own list of
 * websites. Plan flag defaults on, like every other feature.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_plans', function (Blueprint $table): void {
            $table->boolean('supports_content_filter')->default(true)->after('supports_anti_tethering');
        });

        Schema::table('shops', function (Blueprint $table): void {
            $table->json('content_filter')->nullable();
            $table->timestamp('content_filter_updated_at')->nullable();
        });

        Schema::table('routers', function (Blueprint $table): void {
            $table->timestamp('content_filter_synced_at')->nullable();
            $table->string('content_filter_sync_error', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('billing_plans', fn (Blueprint $table) => $table->dropColumn('supports_content_filter'));
        Schema::table('shops', fn (Blueprint $table) => $table->dropColumn(['content_filter', 'content_filter_updated_at']));
        Schema::table('routers', fn (Blueprint $table) => $table->dropColumn(['content_filter_synced_at', 'content_filter_sync_error']));
    }
};
