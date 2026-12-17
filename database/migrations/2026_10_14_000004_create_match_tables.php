<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Event Match: opt-in availability + approve-first match requests.
     */
    public function up(): void
    {
        Schema::create('match_availabilities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('party_type', 20)->default('solo');
            $table->string('note', 280)->nullable();
            $table->string('gender_preference', 30)->nullable();
            $table->timestamps();

            $table->unique(['event_id', 'user_id']);
            $table->index(['event_id', 'party_type']);
        });

        Schema::create('match_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignId('requester_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
            $table->string('intro', 500)->nullable();
            $table->string('photo_path')->nullable();
            $table->string('status', 20)->default('pending');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->boolean('reported')->default(false);
            $table->string('report_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['recipient_id', 'status']);
            $table->index(['requester_id', 'status']);
            $table->index(['event_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_requests');
        Schema::dropIfExists('match_availabilities');
    }
};
