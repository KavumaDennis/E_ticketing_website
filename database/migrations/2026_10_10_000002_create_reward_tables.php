<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Append-only reward ledger. amount is signed (>0 credit, <0 debit) and
        // balance_after mirrors users.reward_balance at the time of the entry.
        // idempotency_key makes earn/spend operations safe to replay.
        Schema::create('reward_ledger', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->enum('type', ['earn', 'spend', 'reversal', 'adjustment']);
            $table->integer('amount');
            $table->unsignedInteger('balance_after');
            $table->nullableMorphs('source');
            $table->string('idempotency_key', 120)->nullable()->unique();
            $table->string('reason', 160)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });

        // Reputation history. score_after is users.reputation_score after the event.
        // The unique index makes rule+subject pairs replay-safe (subject columns
        // are NULL for account-level events, which every SQL engine treats as distinct).
        Schema::create('reputation_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event', 60);
            $table->nullableMorphs('subject');
            $table->integer('points');
            $table->unsignedInteger('score_after');
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'event', 'subject_type', 'subject_id'], 'reputation_events_user_event_subject_unique');
        });

        // One redemption row per purchase (unique) ties a spend ledger entry to a
        // TicketPurchase so failed/refunded payments can restore the exact amount.
        Schema::create('reward_redemptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ticket_purchase_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reward_ledger_id')->constrained('reward_ledger')->cascadeOnDelete();
            $table->unsignedInteger('amount');
            $table->enum('status', ['active', 'reversed'])->default('active');
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();
            $table->unique('ticket_purchase_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reward_redemptions');
        Schema::dropIfExists('reputation_events');
        Schema::dropIfExists('reward_ledger');
    }
};
