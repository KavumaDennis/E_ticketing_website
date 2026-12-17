<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('event_pulse_settings')) {
            Schema::create('event_pulse_settings', function (Blueprint $table) {
                $table->id();
                $table->foreignId('event_id')->unique()->constrained('events')->cascadeOnDelete();
                $table->boolean('is_enabled')->default(true);
                $table->string('status_override', 20)->nullable(); // upcoming | live | ended | archived
                $table->timestamp('live_starts_at')->nullable();
                $table->timestamp('live_ends_at')->nullable();
                $table->string('broadcast_policy', 32)->default('verified_attendees');
                $table->string('moment_upload_policy', 32)->default('ticket_holders');
                $table->string('viewing_policy', 32)->default('public');
                $table->unsignedSmallInteger('max_concurrent_streams')->default(25);
                $table->boolean('allow_replays')->default(true);
                $table->boolean('archive_moments_visible')->default(true);
                $table->boolean('require_age_confirmation')->default(false);
                $table->timestamp('archived_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('pulse_moments')) {
            Schema::create('pulse_moments', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('media_type', 16); // image | video
                $table->string('media_path');
                $table->string('thumbnail_path')->nullable();
                $table->string('mime_type', 100);
                $table->unsignedBigInteger('file_size')->default(0);
                $table->unsignedInteger('width')->nullable();
                $table->unsignedInteger('height')->nullable();
                $table->unsignedInteger('duration_seconds')->nullable();
                $table->text('caption')->nullable();
                $table->boolean('is_sensitive')->default(false);
                $table->string('moderation_status', 20)->default('approved'); // approved | flagged | removed
                $table->foreignId('moderated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('moderation_reason', 255)->nullable();
                $table->foreignId('promoted_to_trend_id')->nullable()->constrained('trends')->nullOnDelete();
                $table->unsignedInteger('likes_count')->default(0);
                $table->unsignedInteger('reactions_count')->default(0);
                $table->unsignedInteger('comments_count')->default(0);
                $table->unsignedInteger('shares_count')->default(0);
                $table->unsignedInteger('views_count')->default(0);
                $table->softDeletes();
                $table->timestamps();

                $table->index(['event_id', 'moderation_status', 'created_at']);
                $table->index(['user_id', 'created_at']);
            });
        }

        if (! Schema::hasTable('pulse_moment_reactions')) {
            Schema::create('pulse_moment_reactions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('moment_id')->constrained('pulse_moments')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('reaction', 16)->default('heart');
                $table->timestamps();

                $table->unique(['moment_id', 'user_id', 'reaction']);
            });
        }

        if (! Schema::hasTable('pulse_moment_comments')) {
            Schema::create('pulse_moment_comments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('moment_id')->constrained('pulse_moments')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('body', 500);
                $table->string('moderation_status', 20)->default('approved');
                $table->softDeletes();
                $table->timestamps();

                $table->index(['moment_id', 'created_at']);
            });
        }

        if (! Schema::hasTable('pulse_streams')) {
            Schema::create('pulse_streams', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('title', 140)->nullable();
                $table->string('description', 500)->nullable();
                $table->string('status', 20)->default('scheduled'); // scheduled | active | ended | failed
                $table->string('provider', 32)->default('livekit');
                $table->string('provider_room_name', 160)->unique();
                $table->string('provider_stream_id', 160)->nullable();
                $table->string('provider_egress_id', 160)->nullable();
                $table->string('playback_url', 500)->nullable();
                $table->string('replay_url', 500)->nullable();
                $table->string('thumbnail_url', 500)->nullable();
                $table->boolean('allow_replay')->default(false);
                $table->boolean('is_sensitive')->default(false);
                $table->string('moderation_status', 20)->default('approved'); // approved | flagged | terminated
                $table->foreignId('moderated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('moderation_reason', 255)->nullable();
                $table->unsignedInteger('viewer_count')->default(0);
                $table->unsignedInteger('peak_viewer_count')->default(0);
                $table->unsignedInteger('reactions_count')->default(0);
                $table->unsignedInteger('comments_count')->default(0);
                $table->unsignedInteger('shares_count')->default(0);
                $table->timestamp('started_at')->nullable();
                $table->timestamp('ended_at')->nullable();
                $table->timestamp('last_heartbeat_at')->nullable();
                $table->string('failure_reason', 255)->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->index(['event_id', 'status', 'started_at']);
                $table->index(['user_id', 'status']);
            });
        }

        if (! Schema::hasTable('pulse_stream_viewers')) {
            Schema::create('pulse_stream_viewers', function (Blueprint $table) {
                $table->id();
                $table->foreignId('stream_id')->constrained('pulse_streams')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('session_key', 64);
                $table->timestamp('joined_at')->useCurrent();
                $table->timestamp('last_seen_at')->useCurrent();
                $table->timestamp('left_at')->nullable();

                $table->unique(['stream_id', 'session_key']);
                $table->index(['stream_id', 'left_at', 'last_seen_at']);
            });
        }

        if (! Schema::hasTable('pulse_stream_comments')) {
            Schema::create('pulse_stream_comments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('stream_id')->constrained('pulse_streams')->cascadeOnDelete();
                $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('body', 300);
                $table->string('moderation_status', 20)->default('approved');
                $table->softDeletes();
                $table->timestamps();

                $table->index(['stream_id', 'created_at']);
            });
        }

        if (! Schema::hasTable('pulse_stream_reactions')) {
            Schema::create('pulse_stream_reactions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('stream_id')->constrained('pulse_streams')->cascadeOnDelete();
                $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('emoji', 16);
                $table->timestamp('created_at')->useCurrent();

                $table->index(['stream_id', 'created_at']);
            });
        }

        if (! Schema::hasTable('pulse_reports')) {
            Schema::create('pulse_reports', function (Blueprint $table) {
                $table->id();
                $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
                $table->foreignId('reporter_id')->constrained('users')->cascadeOnDelete();
                $table->string('reportable_type', 32); // moment | stream | moment_comment | stream_comment
                $table->unsignedBigInteger('reportable_id');
                $table->string('reason', 64);
                $table->string('details', 500)->nullable();
                $table->string('status', 20)->default('open'); // open | reviewed | dismissed | actioned
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->timestamps();

                $table->index(['event_id', 'status']);
                $table->index(['reportable_type', 'reportable_id']);
            });
        }

        // Allow sharing an active PULSE livestream or moment directly inside Akavaako messaging.
        Schema::table('messages', function (Blueprint $table) {
            if (! Schema::hasColumn('messages', 'pulse_stream_id')) {
                $table->foreignId('pulse_stream_id')->nullable()->after('event_id')->constrained('pulse_streams')->nullOnDelete();
            }
            if (! Schema::hasColumn('messages', 'pulse_moment_id')) {
                $table->foreignId('pulse_moment_id')->nullable()->after('pulse_stream_id')->constrained('pulse_moments')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pulse_moment_id');
            $table->dropConstrainedForeignId('pulse_stream_id');
        });

        Schema::dropIfExists('pulse_reports');
        Schema::dropIfExists('pulse_stream_reactions');
        Schema::dropIfExists('pulse_stream_comments');
        Schema::dropIfExists('pulse_stream_viewers');
        Schema::dropIfExists('pulse_streams');
        Schema::dropIfExists('pulse_moment_comments');
        Schema::dropIfExists('pulse_moment_reactions');
        Schema::dropIfExists('pulse_moments');
        Schema::dropIfExists('event_pulse_settings');
    }
};
