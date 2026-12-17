<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Group matching. Membership carries its own consent timestamp because a group is
 * only discoverable when every member has independently verified attendance,
 * opted in, captured event media and agreed to be in the group.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('matching_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('note', 280)->nullable();
            $table->unsignedTinyInteger('max_members')->default(6);
            $table->string('status', 20)->default('open');
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['event_id', 'status']);
        });

        Schema::create('matching_group_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('matching_group_id')->constrained('matching_groups')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('role', 20)->default('member');
            $table->string('status', 20)->default('invited');
            $table->timestamp('consented_at')->nullable();
            $table->timestamp('joined_at')->nullable();
            $table->timestamps();

            $table->unique(['matching_group_id', 'user_id']);
            $table->index(['user_id', 'status']);
        });

        Schema::create('matching_group_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('matching_group_id')->constrained('matching_groups')->cascadeOnDelete();
            $table->foreignId('invited_by')->constrained('users')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 20)->default('pending');
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->unique(['matching_group_id', 'user_id']);
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('matching_group_invitations');
        Schema::dropIfExists('matching_group_members');
        Schema::dropIfExists('matching_groups');
    }
};