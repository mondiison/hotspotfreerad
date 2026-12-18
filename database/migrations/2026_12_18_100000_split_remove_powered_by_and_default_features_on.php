<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "all features should start from basic but later we can disable some
 * features from basic plan" + "keep powered by as basic-off" (2026-12-18).
 *
 * Hiding the portal's "Powered by" footer used to ride on the
 * supports_premium_hotspot_templates flag. It now has its own flag
 * (default false -- the footer ad stays the one Basic-off item), backfilled
 * from whatever each plan had before so no paying plan loses it. Premium
 * templates and the setup flyer become on-by-default for every plan,
 * existing ones included; a super admin can still switch either off per
 * plan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_plans', function (Blueprint $table): void {
            $table->boolean('supports_remove_powered_by')->default(false)->after('supports_setup_flyer');
        });

        DB::table('billing_plans')->update([
            'supports_remove_powered_by' => DB::raw('supports_premium_hotspot_templates'),
        ]);

        Schema::table('billing_plans', function (Blueprint $table): void {
            $table->boolean('supports_premium_hotspot_templates')->default(true)->change();
            $table->boolean('supports_setup_flyer')->default(true)->change();
        });

        DB::table('billing_plans')->update([
            'supports_premium_hotspot_templates' => true,
            'supports_setup_flyer' => true,
        ]);
    }

    public function down(): void
    {
        Schema::table('billing_plans', function (Blueprint $table): void {
            $table->boolean('supports_premium_hotspot_templates')->default(false)->change();
            $table->boolean('supports_setup_flyer')->default(false)->change();
            $table->dropColumn('supports_remove_powered_by');
        });
    }
};
