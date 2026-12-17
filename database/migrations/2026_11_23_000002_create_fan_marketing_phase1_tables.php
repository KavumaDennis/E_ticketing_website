<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'referral_code')) {
                $table->string('referral_code', 32)->nullable()->unique()->after('username');
            }
            if (! Schema::hasColumn('users', 'promoter_cash_balance')) {
                $table->decimal('promoter_cash_balance', 12, 2)->default(0)->after('reward_balance');
            }
            if (! Schema::hasColumn('users', 'promoter_pending_balance')) {
                $table->decimal('promoter_pending_balance', 12, 2)->default(0)->after('promoter_cash_balance');
            }
        });

        Schema::create('event_marketing_campaigns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->unique()->constrained('events')->cascadeOnDelete();
            $table->boolean('is_enabled')->default(true);
            $table->decimal('commission_percent', 5, 2)->default(5.00);
            $table->decimal('commission_fixed_ugx', 10, 2)->nullable();
            $table->unsignedInteger('token_bonus_per_sale')->default(250);
            $table->unsignedSmallInteger('milestone_sales_target')->nullable()->default(5);
            $table->string('milestone_reward_type', 32)->default('free_regular_ticket');
            $table->decimal('max_promoter_budget_ugx', 12, 2)->nullable();
            $table->decimal('total_commission_spent_ugx', 12, 2)->default(0);
            $table->string('clearing_policy', 20)->default('after_24h');
            $table->timestamps();
        });

        Schema::create('creator_attributions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignId('promoter_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('source_type', 32)->default('link');
            $table->unsignedBigInteger('source_id')->nullable();
            $table->foreignId('visitor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('referral_code', 32)->nullable()->index();
            $table->string('session_token', 64)->nullable()->index();
            $table->foreignId('converted_purchase_id')->nullable()->constrained('ticket_purchases')->nullOnDelete();
            $table->decimal('commission_amount', 12, 2)->default(0);
            $table->unsignedInteger('tokens_awarded')->default(0);
            $table->timestamp('converted_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['event_id', 'visitor_user_id']);
            $table->index(['event_id', 'promoter_user_id']);
        });

        Schema::table('ticket_purchases', function (Blueprint $table) {
            if (! Schema::hasColumn('ticket_purchases', 'referred_by_user_id')) {
                $table->foreignId('referred_by_user_id')->nullable()->after('wishlist_item_id')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('ticket_purchases', 'attribution_id')) {
                $table->unsignedBigInteger('attribution_id')->nullable()->after('referred_by_user_id');
            }
            if (! Schema::hasColumn('ticket_purchases', 'promoter_commission_amount')) {
                $table->decimal('promoter_commission_amount', 12, 2)->default(0)->after('attribution_id');
            }
            if (! Schema::hasColumn('ticket_purchases', 'commission_status')) {
                $table->string('commission_status', 20)->default('none')->after('promoter_commission_amount');
            }
            if (! Schema::hasColumn('ticket_purchases', 'commission_clears_at')) {
                $table->timestamp('commission_clears_at')->nullable()->after('commission_status');
            }
        });

        Schema::create('promoter_milestone_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('milestone_target');
            $table->unsignedInteger('sales_count_at_claim');
            $table->string('reward_type', 32)->default('free_regular_ticket');
            $table->foreignId('ticket_purchase_id')->nullable()->constrained('ticket_purchases')->nullOnDelete();
            $table->timestamp('claimed_at')->useCurrent();
            $table->timestamps();

            $table->unique(['event_id', 'user_id']);
        });

        Schema::create('promoter_wallet_ledger', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 32);
            $table->decimal('amount', 12, 2);
            $table->decimal('balance_after', 12, 2);
            $table->decimal('pending_after', 12, 2)->default(0);
            $table->string('source_type', 100)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('idempotency_key', 140)->nullable()->unique();
            $table->string('reason', 255);
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });

        Schema::create('promoter_payout_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('currency', 5)->default('UGX');
            $table->string('channel', 32);
            $table->string('phone', 30);
            $table->string('account_name', 120)->nullable();
            $table->string('status', 20)->default('pending');
            $table->string('provider_reference', 120)->nullable();
            $table->string('admin_note', 255)->nullable();
            $table->foreignId('processed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promoter_payout_requests');
        Schema::dropIfExists('promoter_wallet_ledger');
        Schema::dropIfExists('promoter_milestone_claims');

        Schema::table('ticket_purchases', function (Blueprint $table) {
            foreach (['commission_clears_at', 'commission_status', 'promoter_commission_amount', 'attribution_id'] as $col) {
                if (Schema::hasColumn('ticket_purchases', $col)) {
                    $table->dropColumn($col);
                }
            }
            if (Schema::hasColumn('ticket_purchases', 'referred_by_user_id')) {
                $table->dropConstrainedForeignId('referred_by_user_id');
            }
        });

        Schema::dropIfExists('creator_attributions');
        Schema::dropIfExists('event_marketing_campaigns');

        Schema::table('users', function (Blueprint $table) {
            foreach (['promoter_pending_balance', 'promoter_cash_balance', 'referral_code'] as $col) {
                if (Schema::hasColumn('users', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
