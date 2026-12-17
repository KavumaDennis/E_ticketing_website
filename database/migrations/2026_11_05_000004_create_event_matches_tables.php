<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A match is the lifecycle record: initiated -> active (temporary chat) ->
 * awaiting_confirmation -> confirmed, or ended / expired.
 *
 * Temporary chat deliberately reuses conversations/messages/attachments so history,
 * voice notes, replies, read receipts and signed media URLs all keep working. The
 * link lives on conversations.match_id; the normal inbox filters it out. Transfer
 * clears that link and records permanent_conversation_id here, which is what makes
 * the move atomic and keeps the original timestamps and attachments untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_matches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('kind', 20)->default('individual');
            $table->foreignId('requester_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('recipient_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->foreignId('matching_group_id')->nullable()->constrained('matching_groups')->nullOnDelete();
            $table->foreignId('match_request_id')->nullable()->constrained('match_requests')->nullOnDelete();
            $table->foreignId('conversation_id')->nullable()->constrained('conversations')->nullOnDelete();
            $table->foreignId('permanent_conversation_id')->nullable()->constrained('conversations')->nullOnDelete();
            $table->string('status', 30)->default('initiated');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->foreignId('ended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expires_at')->nullable();
            $table->string('meeting_point_name', 120)->nullable();
            $table->decimal('meeting_point_latitude', 10, 7)->nullable();
            $table->decimal('meeting_point_longitude', 10, 7)->nullable();
            $table->timestamps();

            $table->index(['event_id', 'status']);
            $table->index(['requester_id', 'status']);
            $table->index(['recipient_id', 'status']);
        });

        Schema::create('match_confirmations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_match_id')->constrained('event_matches')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('confirmed_at')->useCurrent();
            $table->timestamps();

            $table->unique(['event_match_id', 'user_id']);
        });

        Schema::create('match_swipes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('target_type', 20);
            $table->unsignedBigInteger('target_id');
            $table->string('action', 20);
            $table->timestamps();

            $table->unique(['event_id', 'user_id', 'target_type', 'target_id'], 'match_swipes_target_unique');
            $table->index(['event_id', 'target_type', 'target_id', 'action']);
        });

        Schema::create('match_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->boolean('enabled')->default(true);
            $table->boolean('show_groups')->default(true);
            $table->string('gender_preference', 30)->nullable();
            $table->boolean('rediscover_after_end')->default(true);
            $table->timestamps();
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->foreignId('match_id')->nullable()->after('event_id')->constrained('event_matches')->nullOnDelete();
            $table->index('match_id');
        });

        Schema::table('match_requests', function (Blueprint $table) {
            $table->string('target_type', 20)->default('individual')->after('recipient_id');
            $table->foreignId('matching_group_id')->nullable()->after('target_type')->constrained('matching_groups')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('match_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('matching_group_id');
            $table->dropColumn('target_type');
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('match_id');
        });

        Schema::dropIfExists('match_preferences');
        Schema::dropIfExists('match_swipes');
        Schema::dropIfExists('match_confirmations');
        Schema::dropIfExists('event_matches');
    }
};