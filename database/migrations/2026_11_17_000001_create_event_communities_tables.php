<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Event communities are the existing group conversation (conversations.event_id)
 * plus the organiser-controlled access window and moderation record. Membership
 * lives in conversation_participants, still the one place a thread member is
 * recorded — buying a ticket only makes someone eligible, it never adds them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_communities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->unique()->constrained('events')->cascadeOnDelete();
            $table->foreignId('conversation_id')->nullable()->unique()->constrained('conversations')->nullOnDelete();
            $table->boolean('is_enabled')->default(true);
            // Null open_at means "as soon as the event exists"; null close_at means
            // "keep it open until the organiser archives it after the event".
            $table->timestamp('open_at')->nullable();
            $table->timestamp('close_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->boolean('announcement_only')->default(false);
            // Null = every paid ticket tier is eligible. Otherwise a list such as ["vip","vvip"].
            $table->json('eligible_ticket_types')->nullable();
            $table->json('settings')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['is_enabled', 'archived_at']);
        });

        // Append-only moderation trail: removals, bans, deleted messages, dismissed reports.
        Schema::create('community_moderation_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('community_id')->constrained('event_communities')->cascadeOnDelete();
            $table->foreignId('actor_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('target_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('message_id')->nullable()->constrained('messages')->nullOnDelete();
            $table->string('action', 40);
            $table->string('reason', 280)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['community_id', 'created_at']);
            $table->index('target_user_id');
        });

        Schema::table('conversation_participants', function (Blueprint $table) {
            $table->timestamp('joined_at')->nullable()->after('role');
            $table->timestamp('banned_at')->nullable()->after('joined_at');
            $table->string('ban_reason', 280)->nullable()->after('banned_at');
        });
    }

    public function down(): void
    {
        Schema::table('conversation_participants', function (Blueprint $table) {
            $table->dropColumn(['joined_at', 'banned_at', 'ban_reason']);
        });

        Schema::dropIfExists('community_moderation_actions');
        Schema::dropIfExists('event_communities');
    }
};
