<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "custom hotspot login screen, template builder... access to templates
 * should also be plan based" (2026-12-12). `supports_premium_hotspot_templates`
 * mirrors every other single-flag platform-plan feature (supports_wallet,
 * supports_lan, etc.) -- default false, since this is a brand-new premium
 * upsell being ADDED, not an existing universal feature being restricted
 * (the opposite default-true precedent the router feature flags use).
 *
 * `shops.hotspot_template` defaults to the free 'classic_dark' key (the
 * existing portal look, unchanged) so every shop that never touches this
 * keeps rendering exactly as before. `hide_powered_by` is the premium-only
 * "remove the footer ad" toggle -- always forced false server-side for a
 * non-premium tenant regardless of what's stored, see
 * HotspotTemplateService::update()'s own self-heal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_plans', function (Blueprint $table): void {
            $table->boolean('supports_premium_hotspot_templates')->default(false)->after('supports_client_reselling');
        });

        Schema::table('shops', function (Blueprint $table): void {
            $table->string('hotspot_template')->default('classic_dark')->after('portal_banner_path');
            $table->boolean('hide_powered_by')->default(false)->after('hotspot_template');
        });
    }

    public function down(): void
    {
        Schema::table('billing_plans', function (Blueprint $table): void {
            $table->dropColumn('supports_premium_hotspot_templates');
        });

        Schema::table('shops', function (Blueprint $table): void {
            $table->dropColumn(['hotspot_template', 'hide_powered_by']);
        });
    }
};
