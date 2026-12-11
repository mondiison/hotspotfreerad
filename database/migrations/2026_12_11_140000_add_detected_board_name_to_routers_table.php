<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-11, direct request: "a graphic look alike of router based on
 * the model, showing heart beat of the router." Nothing in this app
 * persists a router's real hardware model anywhere -- RouterOsConnectionService::
 * detectHardware()/systemResource() both already read RouterOS's own
 * board-name field, but only ever return it ephemerally to whichever
 * one-off admin action asked (the wizard's "Detect from live router"
 * panel, the Insight tab's live refresh) -- so there was nothing to
 * show on the show page itself without a persisted copy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('routers', function (Blueprint $table) {
            $table->string('detected_board_name')->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('routers', function (Blueprint $table) {
            $table->dropColumn('detected_board_name');
        });
    }
};
