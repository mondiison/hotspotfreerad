<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 (2026-12-18): a super-admin-managed catalog of supported MikroTik
 * models (landing page, zero-touch setup warnings, router photos in the
 * app) and real customer testimonials for the landing page.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supported_router_models', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            // Matched (normalized) against RouterOS's own board-name, which
            // the app already records as routers.detected_board_name.
            $table->string('board_name')->nullable();
            $table->string('tier')->nullable();
            $table->string('image_path')->nullable();
            $table->unsignedSmallInteger('ethernet_ports')->nullable();
            $table->string('wifi')->nullable();
            $table->boolean('supports_zerotier')->default(false);
            $table->boolean('needs_device_mode_unlock')->default(false);
            $table->string('min_routeros')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_published')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('testimonials', function (Blueprint $table): void {
            $table->id();
            $table->text('quote');
            $table->string('author_name');
            $table->string('business_name')->nullable();
            $table->string('city')->nullable();
            $table->string('photo_path')->nullable();
            // Only shown publicly once the person agreed to it.
            $table->boolean('has_consent')->default(false);
            $table->boolean('is_published')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('testimonials');
        Schema::dropIfExists('supported_router_models');
    }
};
