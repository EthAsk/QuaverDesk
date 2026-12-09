<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Do not disturb for the person, not one device: none of their phones ring.
        Schema::table('users', fn (Blueprint $table) => $table->boolean('do_not_disturb')->default(false));
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('do_not_disturb'));
    }
};
