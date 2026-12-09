<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The address book. No user_id: the company's list, for everyone. With one: that person's own.
        // Cascade, never null: removing someone must not turn their private contacts into company ones.
        Schema::create('contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('company', 100)->nullable();
            $table->string('email', 190)->nullable();
            $table->string('phone', 20)->nullable();
            $table->string('mobile', 20)->nullable();
            $table->string('other_phone', 20)->nullable();
            $table->string('notes', 1000)->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'user_id', 'name']);
            $table->index(['tenant_id', 'phone']);
            $table->index(['tenant_id', 'mobile']);
            $table->index(['tenant_id', 'other_phone']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contacts');
    }
};
