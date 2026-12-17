<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hashtags (normalized lowercase, unique) + reposts (24h lifetime).
     */
    public function up(): void
    {
        Schema::create('hashtags', function (Blueprint $table) {
            $table->id();
            $table->string('tag', 100)->unique();
            $table->unsignedBigInteger('usages_count')->default(0);
            $table->timestamps();
        });

        Schema::create('post_hashtag', function (Blueprint $table) {
            $table->foreignId('post_id')->constrained('posts')->cascadeOnDelete();
            $table->foreignId('hashtag_id')->constrained('hashtags')->cascadeOnDelete();

            $table->unique(['post_id', 'hashtag_id']);
            $table->index(['hashtag_id']);
        });

        Schema::create('reposts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('post_id')->constrained('posts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->unique(['post_id', 'user_id']);
            $table->index(['expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reposts');
        Schema::dropIfExists('post_hashtag');
        Schema::dropIfExists('hashtags');
    }
};
