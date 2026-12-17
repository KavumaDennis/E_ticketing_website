<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Meetup location sharing. One row per participant per match, because consent is
 * individual: precise coordinates are only ever returned when every participant's
 * row is 'active'. Coordinates stay nullable so a pending request stores no position,
 * and expires_at lets the event-end sweep stop sharing without a client round trip.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('match_location_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_match_id')->constrained('event_matches')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 20)->default('requested');
            $table->timestamp('consented_at')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->decimal('accuracy_metres', 8, 2)->nullable();
            $table->decimal('heading_degrees', 6, 2)->nullable();
            $table->timestamp('shared_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->unique(['event_match_id', 'user_id']);
            $table->index(['event_match_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_location_shares');
    }
};