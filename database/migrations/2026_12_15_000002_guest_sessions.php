<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guest_sessions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('participant_id')->constrained()->cascadeOnDelete();
            $t->string('token_hash', 64)->unique();
            $t->unsignedInteger('generation');
            $t->enum('state', ['active', 'pending', 'rejected', 'revoked']);
            $t->timestamp('expires_at');
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
            $t->index(['participant_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guest_sessions');
    }
};
