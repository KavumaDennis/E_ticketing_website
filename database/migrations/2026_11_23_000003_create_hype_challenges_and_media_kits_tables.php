<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_hype_challenges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title', 140);
            $table->text('description')->nullable();
            $table->string('hashtag', 64)->nullable();
            $table->string('prize_summary', 180);
            $table->unsignedInteger('reward_tokens')->default(2000);
            $table->decimal('reward_cash_ugx', 12, 2)->default(0);
            $table->string('free_ticket_tier', 20)->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps();

            $table->index(['event_id', 'status']);
        });

        Schema::create('event_challenge_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('challenge_id')->constrained('event_hype_challenges')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('trend_id')->nullable()->constrained('trends')->nullOnDelete();
            $table->foreignId('postcard_id')->nullable()->constrained('postcards')->nullOnDelete();
            $table->boolean('is_winner')->default(false);
            $table->unsignedTinyInteger('winner_rank')->nullable();
            $table->timestamp('rewarded_at')->nullable();
            $table->timestamps();

            $table->index(['challenge_id', 'user_id']);
            $table->unique(['challenge_id', 'trend_id']);
        });

        Schema::create('event_media_kit_assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignId('uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title', 120);
            $table->string('asset_type', 24)->default('poster');
            $table->string('file_path', 255);
            $table->string('mime_type', 80)->nullable();
            $table->unsignedBigInteger('file_size')->default(0);
            $table->unsignedInteger('downloads_count')->default(0);
            $table->timestamps();

            $table->index(['event_id', 'asset_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_media_kit_assets');
        Schema::dropIfExists('event_challenge_entries');
        Schema::dropIfExists('event_hype_challenges');
    }
};
