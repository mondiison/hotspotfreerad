<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deleting a router archives it instead (restorable for
 * hotspot.router_archive_retention_days), after a super admin deleted a live
 * router by mistake and had no way back short of re-onboarding it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('routers', function (Blueprint $table): void {
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('routers', function (Blueprint $table): void {
            $table->dropSoftDeletes();
        });
    }
};
