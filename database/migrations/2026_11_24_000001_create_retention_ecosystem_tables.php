<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Verified "I Was Actually There" Event Passport Stamps
        Schema::create('event_passport_stamps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignId('ticket_check_in_id')->nullable()->constrained('ticket_check_ins')->nullOnDelete();
            $table->string('stamp_code', 32)->unique();
            $table->string('city', 80)->nullable();
            $table->string('country', 80)->nullable();
            $table->unsignedTinyInteger('vibe_peak_score')->default(0);
            $table->string('rarity', 24)->default('standard'); // standard, early_bird, vip, on_fire
            $table->string('highlight_media_url', 500)->nullable();
            $table->timestamp('issued_at')->useCurrent();
            $table->timestamps();

            $table->unique(['user_id', 'event_id']);
            $table->index(['user_id', 'issued_at']);
        });

        // 2. Daily Vibe Drop & Weekend Plan Polls ("Vote My Move")
        Schema::create('vibe_polls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('question', 180);
            $table->string('poll_type', 24)->default('weekend_move'); // weekend_move, vibe_check
            $table->string('city', 80)->nullable();
            $table->string('status', 20)->default('active'); // active, closed
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'expires_at']);
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('vibe_poll_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('poll_id')->constrained('vibe_polls')->cascadeOnDelete();
            $table->foreignId('event_id')->nullable()->constrained('events')->nullOnDelete();
            $table->string('label', 140);
            $table->unsignedInteger('votes_count')->default(0);
            $table->timestamps();
        });

        Schema::create('vibe_poll_votes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('poll_id')->constrained('vibe_polls')->cascadeOnDelete();
            $table->foreignId('option_id')->constrained('vibe_poll_options')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['poll_id', 'user_id']);
        });

        // 3. Wishlist Group Chip-In Pools ("Crowd-Fund My Ticket")
        Schema::create('wishlist_gift_pools', function (Blueprint $table) {
            $table->id();
            $table->foreignId('wishlist_item_id')->constrained('event_wishlist_items')->cascadeOnDelete();
            $table->foreignId('recipient_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('ticket_tier', 20)->default('regular'); // regular, vip, vvip
            $table->decimal('target_amount', 12, 2);
            $table->decimal('raised_amount', 12, 2)->default(0);
            $table->string('currency', 5)->default('UGX');
            $table->string('occasion_label', 80)->nullable(); // e.g. My Birthday, Dream Show
            $table->string('status', 20)->default('open'); // open, funded, expired
            $table->foreignId('fulfilled_purchase_id')->nullable()->constrained('ticket_purchases')->nullOnDelete();
            $table->timestamp('funded_at')->nullable();
            $table->timestamps();

            $table->unique('wishlist_item_id');
            $table->index(['recipient_user_id', 'status']);
        });

        Schema::create('wishlist_pool_contributions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pool_id')->constrained('wishlist_gift_pools')->cascadeOnDelete();
            $table->foreignId('contributor_user_id')->constrained('users')->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->unsignedInteger('tokens_used')->default(0);
            $table->string('message', 300)->nullable();
            $table->boolean('is_anonymous')->default(false);
            $table->string('payment_reference', 80)->nullable();
            $table->string('status', 20)->default('completed');
            $table->timestamps();

            $table->index(['pool_id', 'created_at']);
        });

        // 4. Vibe Map "Flash Boost Drops" (Organizer real-time venue heat boosts)
        Schema::create('vibe_flash_drops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignId('organizer_id')->constrained('organizers')->cascadeOnDelete();
            $table->string('title', 140);
            $table->string('perk_type', 32)->default('discount_percent'); // discount_percent, free_drink, vip_upgrade, express_entry
            $table->unsignedTinyInteger('discount_percent')->default(0);
            $table->unsignedInteger('max_claims')->default(25);
            $table->unsignedInteger('claims_count')->default(0);
            $table->decimal('radius_km', 6, 2)->default(15.0);
            $table->string('status', 20)->default('active'); // active, ended, exhausted
            $table->timestamp('starts_at')->useCurrent();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['event_id', 'status']);
            $table->index(['status', 'expires_at']);
        });

        Schema::create('vibe_flash_drop_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('drop_id')->constrained('vibe_flash_drops')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('claim_code', 32)->unique();
            $table->timestamp('claimed_at')->useCurrent();
            $table->timestamp('redeemed_at')->nullable();
            $table->timestamps();

            $table->unique(['drop_id', 'user_id']);
        });

        // 5. "In-The-Crowd" Live Event Icebreakers
        Schema::create('event_crowd_prompts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('prompt_type', 28)->default('shoutout'); // stage_check, table_split, dj_rating, shoutout
            $table->string('body', 240);
            $table->string('zone_label', 60)->nullable(); // e.g. Main Stage, VIP Deck, Bar
            $table->boolean('is_verified_attendee')->default(false);
            $table->unsignedInteger('fire_count')->default(0);
            $table->unsignedInteger('ice_count')->default(0);
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['event_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_crowd_prompts');
        Schema::dropIfExists('vibe_flash_drop_claims');
        Schema::dropIfExists('vibe_flash_drops');
        Schema::dropIfExists('wishlist_pool_contributions');
        Schema::dropIfExists('wishlist_gift_pools');
        Schema::dropIfExists('vibe_poll_votes');
        Schema::dropIfExists('vibe_poll_options');
        Schema::dropIfExists('vibe_polls');
        Schema::dropIfExists('event_passport_stamps');
    }
};
