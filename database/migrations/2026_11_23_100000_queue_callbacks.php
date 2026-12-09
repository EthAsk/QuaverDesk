<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('call_queues', function (Blueprint $table) {
            $table->boolean('callback_enabled')->default(false);              // offer waiting callers a call back
            $table->unsignedSmallInteger('callback_after_seconds')->default(60); // once they have waited this long
        });
        Schema::table('queue_callers', function (Blueprint $table) {
            $table->timestamp('callback_offered_at')->nullable();   // when they last heard the offer
            $table->timestamp('callback_requested_at')->nullable(); // they pressed 1: they keep their place, off the line
            $table->string('callback_number', 20)->nullable();      // the number they called from, in E.164
            $table->unsignedTinyInteger('callback_tries')->default(0); // times their number has been dialled
            $table->unsignedTinyInteger('callback_rings')->default(0); // times an agent has been rung for it
            $table->timestamp('callback_next_at')->nullable();      // not before this (between tries)
            $table->string('callback_call_id', 36)->nullable()->index(); // the call back in progress
            $table->unsignedBigInteger('callback_agent_id')->nullable(); // who is making it
        });
    }

    public function down(): void
    {
        Schema::table('queue_callers', function (Blueprint $table) {
            $table->dropIndex(['callback_call_id']);
            $table->dropColumn(['callback_offered_at', 'callback_requested_at', 'callback_number', 'callback_tries', 'callback_rings',
                'callback_next_at', 'callback_call_id', 'callback_agent_id']);
        });
        Schema::table('call_queues', fn (Blueprint $t) => $t->dropColumn(['callback_enabled', 'callback_after_seconds']));
    }
};
