<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * International, step 2a (2027-01-01): each tenant has its own country,
 * currency and time zone. Existing tenants keep today's behaviour
 * (Nigeria / NGN / Africa/Lagos).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->string('country', 2)->default('NG')->after('company_name');
            $table->string('currency', 3)->default('NGN')->after('country');
            $table->string('timezone', 64)->default('Africa/Lagos')->after('currency');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropColumn(['country', 'currency', 'timezone']);
        });
    }
};
