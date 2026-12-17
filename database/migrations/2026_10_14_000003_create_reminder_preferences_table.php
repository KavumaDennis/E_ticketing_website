<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-user My Day reminder preferences.
     *
     * Randomized scheduling stays on-device; the server only stores and
     * validates the user's settings.
     */
    public function up(): void
    {
        Schema::create('reminder_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->boolean('enabled')->default(true);
            $table->unsignedTinyInteger('count')->default(3);
            $table->unsignedTinyInteger('start_hour')->default(8);
            $table->unsignedTinyInteger('end_hour')->default(22);
            $table->boolean('sound_enabled')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reminder_preferences');
    }
};
