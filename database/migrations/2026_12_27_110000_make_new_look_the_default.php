<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Web redesign sign-off (2026-12-27): the new look becomes the default for
 * every user, existing and new. "Back to the classic look" in the account
 * menu still switches an individual user back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->boolean('new_ui')->default(true)->change());
        DB::table('users')->update(['new_ui' => true]);
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->boolean('new_ui')->default(false)->change());
    }
};
