<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "refine the idea of flier at the end to premium marketing tool but
 * optional and can be skipped" (2026-12-13) -- the mobile zero-touch
 * setup flow's shareable "setup complete" flyer (client/shop/router name,
 * enabled features, a link back to the platform's own marketing site) is
 * gated per-plan the exact same way `supports_premium_hotspot_templates`
 * already is: default false, since this is a brand-new premium upsell
 * being ADDED, not an existing universal feature being restricted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_plans', function (Blueprint $table): void {
            $table->boolean('supports_setup_flyer')->default(false)->after('supports_premium_hotspot_templates');
        });
    }

    public function down(): void
    {
        Schema::table('billing_plans', function (Blueprint $table): void {
            $table->dropColumn('supports_setup_flyer');
        });
    }
};
