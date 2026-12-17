<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Places (venues), daily plans, and venue claim requests.
     */
    public function up(): void
    {
        Schema::create('places', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('category', 100)->nullable();
            $table->string('area', 255)->nullable();
            $table->string('address', 500)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->string('photo_url', 1000)->nullable();
            $table->text('description')->nullable();
            $table->boolean('trending')->default(false);
            $table->boolean('claimed')->default(false);
            $table->foreignId('claimed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['name']);
            $table->index(['category']);
            $table->index(['trending']);
        });

        Schema::create('daily_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('title');
            $table->string('subtitle', 500)->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->string('kind', 20)->default('venue');
            $table->foreignId('event_id')->nullable()->constrained('events')->nullOnDelete();
            $table->foreignId('place_id')->nullable()->constrained('places')->nullOnDelete();
            $table->string('visibility', 20)->default('only_me');
            $table->boolean('hidden')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['user_id', 'starts_at']);
        });

        Schema::create('venue_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('place_id')->constrained('places')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('business_name', 255)->nullable();
            $table->string('contact_email', 255)->nullable();
            $table->text('evidence')->nullable();
            $table->string('status', 20)->default('pending');
            $table->timestamps();

            $table->index(['place_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('venue_claims');
        Schema::dropIfExists('daily_plans');
        Schema::dropIfExists('places');
    }
};
