<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * match_availabilities already is the per-event opt-in record (unique event+user),
 * so Event Matching extends it instead of introducing a parallel eligibility table.
 *
 * status drives discovery: only 'available' rows are shown, and reaching it requires
 * a verified check-in plus a captured event photo/video. The media columns point at
 * the private disk and expire with the event — they are never the user's avatar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('match_availabilities', function (Blueprint $table) {
            $table->timestamp('attendance_verified_at')->nullable()->after('gender_preference');
            $table->json('interests')->nullable()->after('attendance_verified_at');
            $table->string('media_path')->nullable()->after('interests');
            $table->string('media_type', 20)->nullable()->after('media_path');
            $table->unsignedInteger('media_duration_seconds')->nullable()->after('media_type');
            $table->timestamp('media_captured_at')->nullable()->after('media_duration_seconds');
            $table->timestamp('media_expires_at')->nullable()->after('media_captured_at');
            $table->timestamp('onboarding_completed_at')->nullable()->after('media_expires_at');
            $table->string('status', 20)->default('incomplete')->after('onboarding_completed_at');
            $table->timestamp('expires_at')->nullable()->after('status');

            $table->index(['event_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('match_availabilities', function (Blueprint $table) {
            $table->dropIndex(['event_id', 'status']);
            $table->dropColumn([
                'attendance_verified_at',
                'interests',
                'media_path',
                'media_type',
                'media_duration_seconds',
                'media_captured_at',
                'media_expires_at',
                'onboarding_completed_at',
                'status',
                'expires_at',
            ]);
        });
    }
};