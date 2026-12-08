<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Direct live report (2026-12): the mobile "read-only login" feature only
 * ever hands back a router's internal tunnel IP, which a phone off that
 * VPN genuinely cannot reach. For a WireGuard-only router, the VPS that
 * terminates the tunnel also has a real public IP -- this column backs a
 * per-router, auto-allocated external port the VPS can DNAT-forward to
 * that router's own :22 (SSH only, a deliberately narrower scope than
 * Winbox/WebFig -- see RemoteSshForwardService's own docblock for why).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('routers', function (Blueprint $table): void {
            $table->unsignedInteger('remote_ssh_port')->nullable()->unique()->after('viewer_password');
        });
    }

    public function down(): void
    {
        Schema::table('routers', function (Blueprint $table): void {
            $table->dropColumn('remote_ssh_port');
        });
    }
};
