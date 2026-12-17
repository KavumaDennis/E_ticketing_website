<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Allow users to follow hashtags so discovery & topic screens can surface
     * personalized tags and follower counts.
     */
    public function up(): void
    {
        if (! Schema::hasTable('hashtag_follows')) {
            Schema::create('hashtag_follows', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('hashtag_id')->constrained('hashtags')->cascadeOnDelete();
                $table->timestamps();

                $table->unique(['user_id', 'hashtag_id']);
                $table->index(['hashtag_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hashtag_follows');
    }
};
