<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plans need to hold a real invitation, not just a title.
 *
 *   daily_plans.description / .location — the spec's "title, description, date, location";
 *                                       subtitle stays as the one-line teaser it already is.
 *   daily_plan_invitations             — who was asked, by whom, and how they answered.
 *
 * Both plan columns are nullable and the table is new, so no existing plan row changes meaning.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_plans', function (Blueprint $table) {
            $table->text('description')->nullable()->after('subtitle');
            $table->string('location', 255)->nullable()->after('description');
        });

        Schema::create('daily_plan_invitations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('daily_plan_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('invited_by');
            $table->string('status', 16)->default('pending');
            $table->timestamps();

            $table->unique(['daily_plan_id', 'user_id']);
            $table->index(['user_id', 'status']);

            $table->foreign('daily_plan_id')->references('id')->on('daily_plans')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('invited_by')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_plan_invitations');

        Schema::table('daily_plans', function (Blueprint $table) {
            $table->dropColumn(['description', 'location']);
        });
    }
};
