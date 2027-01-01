<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Regional pricing (2027-01-01): a platform plan keeps its base price
 * (monthly_price + currency) and can also carry a price per currency, e.g.
 * {"USD": 12, "KES": 1500}. See App\Support\PricingRegions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_plans', function (Blueprint $table): void {
            $table->json('regional_prices')->nullable()->after('currency');
        });
    }

    public function down(): void
    {
        Schema::table('billing_plans', function (Blueprint $table): void {
            $table->dropColumn('regional_prices');
        });
    }
};
