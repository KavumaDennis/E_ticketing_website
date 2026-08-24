<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversation_participants', function (Blueprint $table) {
            if (! Schema::hasColumn('conversation_participants', 'muted_until')) {
                $table->timestamp('muted_until')->nullable()->after('deleted_at');
            }
            if (! Schema::hasColumn('conversation_participants', 'archived_at')) {
                $table->timestamp('archived_at')->nullable()->after('muted_until');
            }
            if (! Schema::hasColumn('conversation_participants', 'pinned_at')) {
                $table->timestamp('pinned_at')->nullable()->after('archived_at');
            }
            if (! Schema::hasColumn('conversation_participants', 'last_delivered_at')) {
                $table->timestamp('last_delivered_at')->nullable()->after('pinned_at');
            }
        });

        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'dm_privacy_mode')) {
                $table->boolean('dm_privacy_mode')->default(true)->after('avatar');
            }
            if (! Schema::hasColumn('users', 'status')) {
                $table->string('status')->default('offline')->after('dm_privacy_mode');
            }
            if (! Schema::hasColumn('users', 'last_seen_at')) {
                $table->timestamp('last_seen_at')->nullable()->after('status');
            }
        });

        Schema::create('user_blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('blocker_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('blocked_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['blocker_id', 'blocked_id']);
        });

        Schema::create('user_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reporter_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('reported_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('message_id')->nullable()->constrained('messages')->nullOnDelete();
            $table->string('reason')->nullable();
            $table->text('details')->nullable();
            $table->string('status')->default('open');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_reports');
        Schema::dropIfExists('user_blocks');

        Schema::table('users', function (Blueprint $table) {
            $columns = array_filter(['dm_privacy_mode', 'status', 'last_seen_at'], fn ($column) => Schema::hasColumn('users', $column));
            if ($columns) {
                $table->dropColumn($columns);
            }
        });

        Schema::table('conversation_participants', function (Blueprint $table) {
            $columns = array_filter(['muted_until', 'archived_at', 'pinned_at', 'last_delivered_at'], fn ($column) => Schema::hasColumn('conversation_participants', $column));
            if ($columns) {
                $table->dropColumn($columns);
            }
        });
    }
};
