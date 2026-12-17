<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Messaging metadata the mobile client needs and the schema did not carry:
 *   messages.deleted_at          — "delete for me / for everyone" keeps history without destroying rows.
 *   message_attachments.name     — store() hashes the filename away, so document bubbles had no label.
 *   message_attachments.duration_seconds — a voice note must show its length before it is played;
 *                                          the player cannot read a duration from a streaming URL.
 * All three are nullable, so existing rows stay valid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->timestamp('deleted_at')->nullable()->after('reply_to_id');
        });

        Schema::table('message_attachments', function (Blueprint $table) {
            $table->string('name', 255)->nullable()->after('path');
            $table->unsignedInteger('duration_seconds')->nullable()->after('size');
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('deleted_at');
        });

        Schema::table('message_attachments', function (Blueprint $table) {
            $table->dropColumn(['name', 'duration_seconds']);
        });
    }
};
