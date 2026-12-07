<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Part B (customer mobile app) foundation. `phone` (normalized via
 * App\Rules\NigerianPhoneNumber) is the real login identifier -- the same
 * one already collected across hotspot checkout, PPPoE subscribers, and
 * POS devices, so a customer account's own subscription history is
 * resolved by matching this value, not a separate link-up step. `email`
 * exists purely to prove the registrant currently controls something real
 * at signup time (a one-time code emailed, not SMS -- no new provider
 * signup needed, reuses the app's already-configured mail setup) -- it is
 * never a second login method.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('phone')->unique();
            $table->string('name')->nullable();
            $table->string('email');
            $table->timestamp('email_verified_at')->nullable();
            $table->string('pin_hash')->nullable();
            $table->string('otp_hash')->nullable();
            $table->timestamp('otp_expires_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_accounts');
    }
};
