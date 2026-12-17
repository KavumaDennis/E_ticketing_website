<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Attendance privacy, the configurable reward catalogue and the recognition
 * records. Reward values live in reward_rules so an administrator can change
 * them without shipping a mobile build; achievement definitions are rows too,
 * so the app renders whatever the backend currently has enabled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Who may see that this user is attending an event:
            // everyone | following | mutual | only_me.
            $table->string('attendance_visibility', 20)->default('everyone')->after('dm_privacy_mode');
            $table->boolean('show_upcoming_events')->default(true)->after('attendance_visibility');
            $table->boolean('show_on_leaderboards')->default(true)->after('show_upcoming_events');
        });

        // One row per earning rule. `key` is what the code references; the
        // numbers and caps are editable in the database.
        Schema::create('reward_rules', function (Blueprint $table) {
            $table->id();
            $table->string('key', 60)->unique();
            $table->string('name', 120);
            $table->string('category', 40);
            $table->unsignedInteger('tokens')->default(0);
            $table->integer('reputation')->default(0);
            // attendance | content | community | recommendation | recognition
            $table->string('condition_type', 40);
            $table->json('condition_params')->nullable();
            $table->boolean('is_repeatable')->default(true);
            $table->unsignedInteger('cooldown_hours')->nullable();
            $table->unsignedInteger('daily_cap')->nullable();
            $table->unsignedInteger('max_per_user')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'category']);
        });

        // Badge catalogue. criteria_type + criteria_params tell the evaluator
        // how to measure progress; artwork is a stable key/slug the app maps.
        Schema::create('achievement_definitions', function (Blueprint $table) {
            $table->id();
            $table->string('key', 60)->unique();
            $table->string('name', 120);
            $table->string('description', 280);
            $table->string('category', 30);
            // attendance | community | content | recognition
            $table->string('criteria_type', 40);
            $table->json('criteria_params')->nullable();
            $table->string('artwork', 60)->nullable();
            $table->unsignedInteger('reputation_points')->default(0);
            $table->unsignedInteger('tokens')->default(0);
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'category']);
        });

        Schema::create('user_achievements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('achievement_id')->constrained('achievement_definitions')->cascadeOnDelete();
            // unlock_at is the qualifying record's timestamp, not when the row happened to be written.
            $table->timestamp('unlocked_at');
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'achievement_id']);
            $table->index(['user_id', 'unlocked_at']);
        });

        // Reputation ladder. name/colour/min_score are all editable.
        Schema::create('reputation_levels', function (Blueprint $table) {
            $table->id();
            $table->string('key', 40)->unique();
            $table->string('name', 60);
            $table->unsignedInteger('min_score')->default(0);
            $table->string('color', 20)->nullable();
            $table->string('icon', 40)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        // Rule-level audit: one row per award decision. This is what caps,
        // cooldowns and "already rewarded for this subject" checks read, so a
        // rule with zero tokens and only reputation still has a trail.
        Schema::create('reward_awards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('rule_key', 60);
            $table->nullableMorphs('subject');
            $table->unsignedInteger('tokens')->default(0);
            $table->integer('reputation')->default(0);
            $table->string('idempotency_key', 120)->unique();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'rule_key', 'created_at']);
        });

        // Organiser recognition: a human award, kept apart from automatic rules.
        Schema::create('organizer_awards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organizer_id')->constrained('organizers')->cascadeOnDelete();
            $table->foreignId('event_id')->nullable()->constrained('events')->nullOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('awarded_by')->constrained('users')->cascadeOnDelete();
            $table->string('title', 120);
            $table->string('note', 280)->nullable();
            $table->string('achievement_key', 60)->nullable();
            $table->unsignedInteger('tokens')->default(0);
            $table->integer('reputation')->default(0);
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });

        // Recommendation attribution: who recommended which event to whom,
        // and whether that recommendation ever converted to a paid ticket.
        Schema::create('event_recommendations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('referrer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('message_id')->nullable()->constrained('messages')->nullOnDelete();
            $table->timestamp('converted_at')->nullable();
            $table->timestamps();

            $table->unique(['event_id', 'referrer_id', 'recipient_id'], 'event_recommendations_unique');
            $table->index(['event_id', 'recipient_id', 'converted_at']);
        });

        // Leaderboard windows and reputation history are read by (user, time).
        Schema::table('reputation_events', function (Blueprint $table) {
            $table->index(['user_id', 'created_at'], 'reputation_events_user_created_index');
        });

        Schema::table('ticket_check_ins', function (Blueprint $table) {
            $table->index(['user_id', 'checked_in_at'], 'ticket_check_ins_user_checked_index');
        });
    }

    public function down(): void
    {
        Schema::table('ticket_check_ins', function (Blueprint $table) {
            $table->dropIndex('ticket_check_ins_user_checked_index');
        });

        Schema::table('reputation_events', function (Blueprint $table) {
            $table->dropIndex('reputation_events_user_created_index');
        });

        Schema::dropIfExists('event_recommendations');
        Schema::dropIfExists('organizer_awards');
        Schema::dropIfExists('reward_awards');
        Schema::dropIfExists('reputation_levels');
        Schema::dropIfExists('user_achievements');
        Schema::dropIfExists('achievement_definitions');
        Schema::dropIfExists('reward_rules');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['attendance_visibility', 'show_upcoming_events', 'show_on_leaderboards']);
        });
    }
};
