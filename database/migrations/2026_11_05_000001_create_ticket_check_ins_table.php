<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Attendance is the gate for Event Matching. Buying a ticket is not attending it,
 * so the scan by event staff is recorded as its own row: who was scanned, which
 * ticket, which staff member, and when. The unique ticket_id is what makes a
 * duplicate check-in impossible even under two concurrent scans.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_check_ins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('tickets')->cascadeOnDelete();
            $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('scanned_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('scanned_by_role', 30);
            $table->string('ticket_code', 32);
            $table->string('note', 280)->nullable();
            $table->timestamp('checked_in_at')->useCurrent();
            $table->timestamps();

            $table->unique('ticket_id');
            $table->index(['event_id', 'checked_in_at']);
            $table->index(['user_id', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_check_ins');
    }
};