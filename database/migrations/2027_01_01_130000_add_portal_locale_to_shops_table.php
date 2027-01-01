<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Languages (2027-01-01): the Wi-Fi portal's default language for a shop.
 * Null means "automatic": the customer's phone language, else English.
 * Customers can still switch language on the portal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table): void {
            $table->string('portal_locale', 5)->nullable()->after('contact_phone');
        });
    }

    public function down(): void
    {
        Schema::table('shops', function (Blueprint $table): void {
            $table->dropColumn('portal_locale');
        });
    }
};
