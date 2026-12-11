<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-11, direct request: "i'm also thinking if the feature hotspot,
 * lan, staff, pos, pppoe, can be based on plan, so not every tenant could
 * be able to check the options when provisioning a router." Scoped to
 * LAN/Staff/POS/PPPoE specifically, not hotspot -- hotspot has no
 * enable_hotspot toggle anywhere in this codebase at all (it's always on,
 * the one core feature every tenant's router provisioning assumes), so
 * there's no existing mechanism to gate and doing so would be a much
 * bigger architectural change than this request asked for; the other four
 * already are optional, router-wizard-visible toggles, which is exactly
 * what makes them a natural fit to gate per plan.
 *
 * Every column defaults true -- an existing billing_plans row (and every
 * tenant already on one) keeps working exactly as before; a super_admin
 * has to explicitly turn one off for a specific plan to restrict it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_plans', function (Blueprint $table) {
            $table->boolean('supports_lan')->default(true)->after('supports_client_reselling');
            $table->boolean('supports_staff_wifi')->default(true)->after('supports_lan');
            $table->boolean('supports_pos')->default(true)->after('supports_staff_wifi');
            $table->boolean('supports_pppoe')->default(true)->after('supports_pos');
        });
    }

    public function down(): void
    {
        Schema::table('billing_plans', function (Blueprint $table) {
            $table->dropColumn(['supports_lan', 'supports_staff_wifi', 'supports_pos', 'supports_pppoe']);
        });
    }
};
