<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A coupon with no rows here at all is valid for every active billing
 * plan -- a row only ever RESTRICTS, never grants, so an empty pivot is
 * "unrestricted," not "invalid for everything."
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coupon_billing_plan', function (Blueprint $table) {
            $table->foreignId('coupon_id')->constrained()->cascadeOnDelete();
            $table->foreignId('billing_plan_id')->constrained()->cascadeOnDelete();
            $table->primary(['coupon_id', 'billing_plan_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('coupon_billing_plan');
    }
};
