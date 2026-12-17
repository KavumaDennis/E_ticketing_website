<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Durable Memories: an owned, long-lived record of a moment or event recap.
     *
     * Memories are independent of Postcard expiry. Media rows may originate
     * from a linked Postcard (`postcard_media_id`) so cleanup commands can
     * preserve files a Memory still displays.
     */
    public function up(): void
    {
        Schema::create('memories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('event_id')->nullable()->constrained('events')->nullOnDelete();
            $table->string('intent', 24)->default('freeform');
            $table->string('title', 120)->nullable();
            $table->text('note')->nullable();
            $table->string('privacy', 16)->default('private');
            $table->date('memory_date')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index('privacy');
        });

        Schema::create('memory_media', function (Blueprint $table) {
            $table->id();
            $table->foreignId('memory_id')->constrained('memories')->cascadeOnDelete();
            $table->foreignId('postcard_media_id')->nullable()->constrained('postcard_media')->nullOnDelete();
            $table->string('path');
            $table->string('type', 16)->default('image');
            $table->unsignedInteger('order')->default(0);
            $table->timestamps();

            $table->unique(['memory_id', 'postcard_media_id']);
            $table->index('path');
        });

        Schema::create('memory_postcards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('memory_id')->constrained('memories')->cascadeOnDelete();
            $table->foreignId('postcard_id')->constrained('postcards')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['memory_id', 'postcard_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('memory_postcards');
        Schema::dropIfExists('memory_media');
        Schema::dropIfExists('memories');
    }
};
