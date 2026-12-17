<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_wishlist_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('preferred_ticket_type', 16)->default('regular'); // regular | vip | vvip
            $table->unsignedTinyInteger('desired_quantity')->default(1);
            $table->unsignedSmallInteger('fulfilled_quantity')->default(0);
            $table->string('note', 280)->nullable();
            $table->string('visibility', 20)->default('followers'); // public | followers | friends | private
            $table->string('status', 20)->default('active'); // active | fulfilled
            $table->timestamp('fulfilled_at')->nullable();
            $table->foreignId('fulfilled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'event_id']);
            $table->index(['user_id', 'status', 'visibility']);
            $table->index(['event_id', 'status']);
        });

        Schema::create('ticket_gift_orders', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('gifter_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
            $table->string('message', 500)->nullable();
            $table->boolean('is_anonymous')->default(false);
            $table->decimal('base_total', 12, 2)->default(0);
            $table->decimal('service_fee', 12, 2)->default(0);
            $table->decimal('total', 12, 2)->default(0);
            $table->string('currency', 5)->default('UGX');
            $table->string('payment_method', 32)->default('flutterwave');
            $table->string('external_id', 120)->unique();
            $table->string('flw_ref', 120)->nullable();
            $table->string('status', 20)->default('pending'); // pending | paid | failed
            $table->unsignedInteger('tokens_applied')->default(0);
            $table->unsignedInteger('tokens_awarded')->default(0);
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->index(['gifter_id', 'status']);
            $table->index(['recipient_id', 'status']);
        });

        Schema::table('ticket_purchases', function (Blueprint $table) {
            $table->foreignId('gifted_by_user_id')->nullable()->after('user_id')->constrained('users')->nullOnDelete();
            $table->foreignId('gift_order_id')->nullable()->after('gifted_by_user_id')->constrained('ticket_gift_orders')->nullOnDelete();
            $table->foreignId('wishlist_item_id')->nullable()->after('gift_order_id')->constrained('event_wishlist_items')->nullOnDelete();
            $table->string('gift_message', 500)->nullable()->after('wishlist_item_id');
            $table->boolean('is_anonymous_gift')->default(false)->after('gift_message');
        });
    }

    public function down(): void
    {
        Schema::table('ticket_purchases', function (Blueprint $table) {
            $table->dropColumn(['is_anonymous_gift', 'gift_message']);
            $table->dropConstrainedForeignId('wishlist_item_id');
            $table->dropConstrainedForeignId('gift_order_id');
            $table->dropConstrainedForeignId('gifted_by_user_id');
        });

        Schema::dropIfExists('ticket_gift_orders');
        Schema::dropIfExists('event_wishlist_items');
    }
};
