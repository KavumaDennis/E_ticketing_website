<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('chat_calls')) {
            Schema::create('chat_calls', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('conversation_id')->constrained('conversations')->cascadeOnDelete();
                $table->foreignId('caller_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('callee_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('call_type', 16)->default('voice'); // voice | video
                $table->string('status', 20)->default('ringing'); // ringing | active | ended | declined | missed | cancelled
                $table->string('room_name', 160)->unique();
                $table->timestamp('started_at')->useCurrent();
                $table->timestamp('answered_at')->nullable();
                $table->timestamp('ended_at')->nullable();
                $table->unsignedInteger('duration_seconds')->default(0);
                $table->foreignId('ended_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['conversation_id', 'status']);
                $table->index(['callee_id', 'status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_calls');
    }
};
