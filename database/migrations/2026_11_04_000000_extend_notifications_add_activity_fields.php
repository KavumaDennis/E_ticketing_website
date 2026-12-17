<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Notifications need to say *who* did *what* so the app can render an activity row and
 * open the right screen. The old rows only carried a severity (info/success/warning) and a
 * nullable polymorphic pointer, which is why every notification looked the same and went
 * nowhere.
 *
 *   notifications.actor_id — the user whose action this was (liker, commenter, follower, inviter).
 *   notifications.kind     — the semantic activity type the client deep-links on.
 *   notifications.data     — small render payload (titles, dates, image) so the row can show a
 *                            preview without a second round-trip.
 *
 * All three are nullable, so rows written by the web dashboard and the ticket observers keep
 * working untouched; existing rows are backfilled from their own titles where the meaning is
 * unambiguous.
 */
return new class extends Migration
{
    /** Legacy titles whose activity type is not open to interpretation. */
    private const KIND_BY_TITLE = [
        'New Like!' => 'event_like',
        'New like' => 'postcard_like',
        'New comment' => 'postcard_comment',
        'New Follower!' => 'follow',
        'New match request' => 'match_request',
        'Match accepted' => 'match_decision',
        'Match declined' => 'match_decision',
        'Ticket Transfer' => 'ticket_transfer',
        'Transfer Accepted!' => 'ticket_transfer',
        'Transfer Declined' => 'ticket_transfer',
    ];

    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->unsignedBigInteger('actor_id')->nullable()->after('user_id');
            $table->string('kind', 48)->nullable()->after('type');
            $table->json('data')->nullable()->after('kind');

            $table->index(['user_id', 'read_at']);
            $table->foreign('actor_id')->references('id')->on('users')->cascadeOnDelete();
        });

        foreach (self::KIND_BY_TITLE as $title => $kind) {
            DB::table('notifications')
                ->whereNull('kind')
                ->where('title', $title)
                ->update(['kind' => $kind]);
        }
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropForeign(['actor_id']);
            $table->dropIndex(['user_id', 'read_at']);
            $table->dropColumn(['actor_id', 'kind', 'data']);
        });
    }
};
