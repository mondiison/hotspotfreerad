<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2026-12-31: which characters a voucher code is made of, chosen under
 * "Advanced" when generating a batch. The tenant's last choice is
 * remembered for next time; each batch records what it was made with.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('voucher_character_set', 20)->nullable()->after('buy_voucher_code_length');
        });
        Schema::table('voucher_batches', function (Blueprint $table) {
            $table->string('character_set', 20)->nullable()->after('code_length');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', fn (Blueprint $table) => $table->dropColumn('voucher_character_set'));
        Schema::table('voucher_batches', fn (Blueprint $table) => $table->dropColumn('character_set'));
    }
};
