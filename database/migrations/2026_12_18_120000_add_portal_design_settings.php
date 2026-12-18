<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3 (2026-12-18): per-shop portal design settings (custom
 * background, overlay, card style, accent colour, font, heading, block
 * order/visibility) and the plan flag gating them -- default ON for every
 * plan, per "all features start from basic".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table): void {
            $table->json('portal_settings')->nullable()->after('hide_powered_by');
        });

        Schema::table('billing_plans', function (Blueprint $table): void {
            $table->boolean('supports_portal_customization')->default(true)->after('supports_remove_powered_by');
        });
    }

    public function down(): void
    {
        Schema::table('shops', function (Blueprint $table): void {
            $table->dropColumn('portal_settings');
        });

        Schema::table('billing_plans', function (Blueprint $table): void {
            $table->dropColumn('supports_portal_customization');
        });
    }
};
