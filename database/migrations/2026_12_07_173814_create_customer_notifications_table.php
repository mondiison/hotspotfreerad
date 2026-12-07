<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The in-app notification-center/inbox feed. Every push attempt is
 * persisted here regardless of whether the actual FCM send succeeded
 * (`sent_via_push`) -- so the feed is a real history of events, not just
 * "whatever push notifications happened to arrive," which also means a
 * customer who hasn't registered any device yet (or is between
 * reinstalls) still sees everything once they open the app.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_account_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->text('body');
            $table->json('data')->nullable();
            $table->boolean('sent_via_push')->default(false);
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_notifications');
    }
};
