<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-11, direct request: a fully-exhausted voucher batch (every
 * voucher used or void, nothing left to sell/give out) can now be
 * "deleted" -- really a soft archive, not a permanent delete at this
 * point. hotspot:prune-archived-voucher-batches (new scheduled command)
 * permanently deletes a batch once archived_at is older than the
 * superadmin-configurable retention window (VoucherArchiveSettingsService).
 * tenant_admin can restore an archived batch (clear archived_at) any time
 * before that happens.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voucher_batches', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable()->after('notes');
            $table->index('archived_at');
        });
    }

    public function down(): void
    {
        Schema::table('voucher_batches', function (Blueprint $table) {
            $table->dropIndex(['archived_at']);
            $table->dropColumn('archived_at');
        });
    }
};
