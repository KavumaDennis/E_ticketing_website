<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_wishlist_items', function (Blueprint $table) {
            if (! Schema::hasColumn('event_wishlist_items', 'occasion_type')) {
                $table->string('occasion_type', 32)->nullable()->after('note');
            }
            if (! Schema::hasColumn('event_wishlist_items', 'celebration_date')) {
                $table->date('celebration_date')->nullable()->after('occasion_type');
            }
        });

        Schema::table('ticket_gift_orders', function (Blueprint $table) {
            if (! Schema::hasColumn('ticket_gift_orders', 'idempotency_key')) {
                $table->string('idempotency_key', 100)->nullable()->after('uuid');
                $table->index(['gifter_id', 'idempotency_key'], 'tgo_gifter_idemp_idx');
            }
            if (! Schema::hasColumn('ticket_gift_orders', 'reveal_at_checkin')) {
                $table->boolean('reveal_at_checkin')->default(false)->after('is_anonymous');
            }
            if (! Schema::hasColumn('ticket_gift_orders', 'revealed_at')) {
                $table->timestamp('revealed_at')->nullable()->after('reveal_at_checkin');
            }
            if (! Schema::hasColumn('ticket_gift_orders', 'thank_you_note')) {
                $table->string('thank_you_note', 280)->nullable()->after('revealed_at');
                $table->timestamp('thanked_at')->nullable()->after('thank_you_note');
            }
        });

        Schema::table('wishlist_gift_pools', function (Blueprint $table) {
            if (! Schema::hasColumn('wishlist_gift_pools', 'uuid')) {
                $table->uuid('uuid')->nullable()->unique()->after('id');
            }
            if (! Schema::hasColumn('wishlist_gift_pools', 'desired_quantity')) {
                $table->unsignedTinyInteger('desired_quantity')->default(1)->after('ticket_tier');
            }
            if (! Schema::hasColumn('wishlist_gift_pools', 'occasion_type')) {
                $table->string('occasion_type', 32)->nullable()->after('occasion_label');
            }
            if (! Schema::hasColumn('wishlist_gift_pools', 'celebration_date')) {
                $table->date('celebration_date')->nullable()->after('occasion_type');
            }
            if (! Schema::hasColumn('wishlist_gift_pools', 'expires_at')) {
                $table->timestamp('expires_at')->nullable()->after('funded_at');
            }
            if (! Schema::hasColumn('wishlist_gift_pools', 'fallback_credit_tokens')) {
                $table->unsignedInteger('fallback_credit_tokens')->default(0)->after('expires_at');
            }
        });

        // Backfill UUIDs for any existing pools
        $existingPools = DB::table('wishlist_gift_pools')->whereNull('uuid')->pluck('id');
        foreach ($existingPools as $poolId) {
            DB::table('wishlist_gift_pools')
                ->where('id', $poolId)
                ->update(['uuid' => (string) Str::uuid()]);
        }

        Schema::table('wishlist_pool_contributions', function (Blueprint $table) {
            $table->foreignId('contributor_user_id')->nullable()->change();
            if (! Schema::hasColumn('wishlist_pool_contributions', 'guest_name')) {
                $table->string('guest_name', 120)->nullable()->after('contributor_user_id');
                $table->string('guest_email', 180)->nullable()->after('guest_name');
            }
            if (! Schema::hasColumn('wishlist_pool_contributions', 'flw_ref')) {
                $table->string('flw_ref', 120)->nullable()->after('payment_reference');
            }
            if (! Schema::hasColumn('wishlist_pool_contributions', 'bonus_tokens_awarded')) {
                $table->unsignedInteger('bonus_tokens_awarded')->default(0)->after('tokens_used');
            }
            if (! Schema::hasColumn('wishlist_pool_contributions', 'paid_at')) {
                $table->timestamp('paid_at')->nullable()->after('status');
            }
        });
    }

    public function down(): void
    {
        Schema::table('wishlist_pool_contributions', function (Blueprint $table) {
            $cols = array_filter(
                ['guest_name', 'guest_email', 'flw_ref', 'bonus_tokens_awarded', 'paid_at'],
                fn (string $c) => Schema::hasColumn('wishlist_pool_contributions', $c)
            );
            if ($cols) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('wishlist_gift_pools', function (Blueprint $table) {
            $cols = array_filter(
                ['uuid', 'desired_quantity', 'occasion_type', 'celebration_date', 'expires_at', 'fallback_credit_tokens'],
                fn (string $c) => Schema::hasColumn('wishlist_gift_pools', $c)
            );
            if ($cols) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('ticket_gift_orders', function (Blueprint $table) {
            if (Schema::hasColumn('ticket_gift_orders', 'idempotency_key')) {
                $table->dropIndex('tgo_gifter_idemp_idx');
            }
            $cols = array_filter(
                ['idempotency_key', 'reveal_at_checkin', 'revealed_at', 'thank_you_note', 'thanked_at'],
                fn (string $c) => Schema::hasColumn('ticket_gift_orders', $c)
            );
            if ($cols) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('event_wishlist_items', function (Blueprint $table) {
            $cols = array_filter(
                ['occasion_type', 'celebration_date'],
                fn (string $c) => Schema::hasColumn('event_wishlist_items', $c)
            );
            if ($cols) {
                $table->dropColumn($cols);
            }
        });
    }
};
