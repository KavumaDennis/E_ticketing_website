<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_squad_drops', function (Blueprint $table) {
            if (! Schema::hasColumn('event_squad_drops', 'visibility')) {
                $table->string('visibility', 20)->default('open_crew')->after('name');
            }
            if (! Schema::hasColumn('event_squad_drops', 'organizer_perk_label')) {
                $table->string('organizer_perk_label', 160)->nullable()->after('perk_tokens_per_member');
            }
            if (! Schema::hasColumn('event_squad_drops', 'conversation_id')) {
                $table->foreignId('conversation_id')->nullable()->after('organizer_perk_label')->constrained('conversations')->nullOnDelete();
            }
            if (! Schema::hasColumn('event_squad_drops', 'full_checkin_bonus_awarded_at')) {
                $table->timestamp('full_checkin_bonus_awarded_at')->nullable()->after('unlocked_at');
            }
        });

        Schema::table('event_squad_members', function (Blueprint $table) {
            if (! Schema::hasColumn('event_squad_members', 'checked_in_at')) {
                $table->timestamp('checked_in_at')->nullable()->after('perk_awarded_at');
            }
            if (! Schema::hasColumn('event_squad_members', 'nudged_at')) {
                $table->timestamp('nudged_at')->nullable()->after('checked_in_at');
            }
        });

        if (Schema::hasTable('event_marketing_campaigns')) {
            Schema::table('event_marketing_campaigns', function (Blueprint $table) {
                if (! Schema::hasColumn('event_marketing_campaigns', 'squads_enabled')) {
                    $table->boolean('squads_enabled')->default(true)->after('is_enabled');
                }
                if (! Schema::hasColumn('event_marketing_campaigns', 'squad_perk_tokens')) {
                    $table->unsignedInteger('squad_perk_tokens')->default(1500)->after('clearing_policy');
                }
                if (! Schema::hasColumn('event_marketing_campaigns', 'squad_min_size')) {
                    $table->unsignedTinyInteger('squad_min_size')->default(3)->after('squad_perk_tokens');
                }
                if (! Schema::hasColumn('event_marketing_campaigns', 'squad_organizer_perk_label')) {
                    $table->string('squad_organizer_perk_label', 160)->nullable()->after('squad_min_size');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('event_marketing_campaigns')) {
            Schema::table('event_marketing_campaigns', function (Blueprint $table) {
                foreach (['squad_organizer_perk_label', 'squad_min_size', 'squad_perk_tokens', 'squads_enabled'] as $col) {
                    if (Schema::hasColumn('event_marketing_campaigns', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        Schema::table('event_squad_members', function (Blueprint $table) {
            foreach (['nudged_at', 'checked_in_at'] as $col) {
                if (Schema::hasColumn('event_squad_members', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::table('event_squad_drops', function (Blueprint $table) {
            if (Schema::hasColumn('event_squad_drops', 'conversation_id')) {
                $table->dropConstrainedForeignId('conversation_id');
            }
            foreach (['full_checkin_bonus_awarded_at', 'organizer_perk_label', 'visibility'] as $col) {
                if (Schema::hasColumn('event_squad_drops', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
