<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Canonical Postcards storage.
     *
     * Postcards unify the former social `posts` (45-minute lifetime) and
     * `experiences` (24-hour story) features. Legacy tables are kept intact by
     * the companion backfill migration so their content remains recoverable.
     */
    public function up(): void
    {
        Schema::create('postcards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('event_id')->nullable()->constrained('events')->nullOnDelete();
            $table->foreignId('place_id')->nullable()->constrained('places')->nullOnDelete();
            $table->string('kind', 20)->default('postcard');
            $table->text('caption')->nullable();
            $table->string('privacy', 20)->default('public');
            $table->boolean('is_recap')->default(false);
            $table->boolean('verified_attendance')->default(false);
            $table->string('location')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedBigInteger('legacy_post_id')->nullable()->unique();
            $table->unsignedBigInteger('legacy_experience_id')->nullable()->unique();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['expires_at', 'deleted_at']);
            $table->index(['user_id', 'created_at']);
            $table->index(['kind', 'created_at']);
        });

        Schema::create('postcard_media', function (Blueprint $table) {
            $table->id();
            $table->foreignId('postcard_id')->constrained('postcards')->cascadeOnDelete();
            $table->string('path');
            $table->string('type', 20)->default('image');
            $table->unsignedInteger('order')->default(0);
            $table->timestamps();

            $table->index(['postcard_id', 'order']);
        });

        Schema::create('postcard_likes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('postcard_id')->constrained('postcards')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['postcard_id', 'user_id']);
        });

        Schema::create('postcard_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('postcard_id')->constrained('postcards')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('postcard_comments')->cascadeOnDelete();
            $table->string('comment', 500);
            $table->timestamps();

            $table->index(['postcard_id', 'parent_id']);
        });

        Schema::create('hashtag_postcard', function (Blueprint $table) {
            $table->foreignId('postcard_id')->constrained('postcards')->cascadeOnDelete();
            $table->foreignId('hashtag_id')->constrained('hashtags')->cascadeOnDelete();

            $table->unique(['postcard_id', 'hashtag_id']);
            $table->index(['hashtag_id']);
        });

        Schema::create('postcard_reposts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('postcard_id')->constrained('postcards')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->unique(['postcard_id', 'user_id']);
            $table->index(['expires_at']);
        });

        Schema::create('postcard_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('postcard_id')->constrained('postcards')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('viewed_at')->useCurrent();
            $table->timestamps();

            $table->unique(['postcard_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('postcard_views');
        Schema::dropIfExists('postcard_reposts');
        Schema::dropIfExists('hashtag_postcard');
        Schema::dropIfExists('postcard_comments');
        Schema::dropIfExists('postcard_likes');
        Schema::dropIfExists('postcard_media');
        Schema::dropIfExists('postcards');
    }
};
