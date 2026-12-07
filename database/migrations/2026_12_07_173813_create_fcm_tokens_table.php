<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One customer account -> many registered devices. `token` alone is
 * unique (an FCM registration token already identifies one specific
 * app-install on one specific device globally, regardless of which
 * account currently holds it) -- re-registering an already-known token
 * updates its owner rather than creating a duplicate row, which matters
 * for a shared/reused device logging into a different account later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fcm_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_account_id')->constrained()->cascadeOnDelete();
            $table->string('token')->unique();
            $table->string('device_name')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fcm_tokens');
    }
};
