<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_squad_drops', function (Blueprint $table) {
            $table->id();
            $table->string('code', 16)->unique();
            $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignId('leader_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 100);
            $table->unsignedTinyInteger('target_size')->default(4);
            $table->unsignedTinyInteger('current_paid_count')->default(0);
            $table->string('perk_type', 32)->default('tokens_cashback');
            $table->unsignedInteger('perk_tokens_per_member')->default(1500);
            $table->string('status', 20)->default('open');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('unlocked_at')->nullable();
            $table->timestamps();

            $table->index(['event_id', 'status']);
        });

        Schema::create('event_squad_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('squad_drop_id')->constrained('event_squad_drops')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('ticket_purchase_id')->nullable()->constrained('ticket_purchases')->nullOnDelete();
            $table->string('status', 20)->default('joined');
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('perk_awarded_at')->nullable();
            $table->timestamps();

            $table->unique(['squad_drop_id', 'user_id']);
        });

        Schema::table('ticket_purchases', function (Blueprint $table) {
            if (! Schema::hasColumn('ticket_purchases', 'squad_drop_id')) {
                $table->unsignedBigInteger('squad_drop_id')->nullable()->after('commission_clears_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('ticket_purchases', function (Blueprint $table) {
            if (Schema::hasColumn('ticket_purchases', 'squad_drop_id')) {
                $table->dropColumn('squad_drop_id');
            }
        });
        Schema::dropIfExists('event_squad_members');
        Schema::dropIfExists('event_squad_drops');
    }
};
