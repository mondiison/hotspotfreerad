<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Testimonial requests (2026-12-31): a super admin sends a one-time link
 * that a tenant or Client fills in themselves. Submissions arrive as
 * unpublished testimonials for review.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('testimonial_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('token', 64)->unique();
            $table->foreignId('tenant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('recipient_name')->nullable();
            $table->string('recipient_email')->nullable();
            $table->foreignId('sent_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::table('testimonials', function (Blueprint $table): void {
            $table->foreignId('testimonial_request_id')->nullable()->after('id')->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('rating')->nullable()->after('quote');
        });
    }

    public function down(): void
    {
        Schema::table('testimonials', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('testimonial_request_id');
            $table->dropColumn('rating');
        });

        Schema::dropIfExists('testimonial_requests');
    }
};
