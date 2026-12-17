<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contact discovery needs a phone a user owns and a value that can be matched
 * without ever shipping an address book to the server, so the lookup happens on
 * a hash both sides can compute (see User::normalisePhone()).
 *
 * Both columns are nullable: existing accounts keep working until the owner adds
 * a number, and removing a number simply sets them back to null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone', 20)->nullable()->after('email');
            $table->string('phone_hash', 64)->nullable()->after('phone');
            $table->index('phone_hash');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['phone_hash']);
            $table->dropColumn(['phone', 'phone_hash']);
        });
    }
};
