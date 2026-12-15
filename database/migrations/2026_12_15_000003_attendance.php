<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('classrooms', function (Blueprint $t) {
            $t->unsignedInteger('attendance_epoch')->default(0);
        });
        Schema::create('attendance_marks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('classroom_id')->constrained()->cascadeOnDelete();
            $t->foreignId('classroom_roster_id')->nullable()->constrained('classroom_roster')->cascadeOnDelete();
            $t->foreignId('participant_id')->nullable()->constrained()->cascadeOnDelete();
            $t->boolean('present');
            $t->timestamp('marked_at')->nullable();
            $t->enum('source', ['student', 'teacher']);
            $t->foreignId('changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->unsignedInteger('revision');
            $t->unique(['classroom_id', 'classroom_roster_id']);
            $t->unique(['classroom_id', 'participant_id']);
        });
        Schema::create('room_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('classroom_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('room_version');
            $t->timestamp('delivered_at')->nullable()->index();
            $t->unique(['classroom_id', 'room_version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('room_events');
        Schema::dropIfExists('attendance_marks');
        Schema::table('classrooms', fn (Blueprint $t) => $t->dropColumn('attendance_epoch'));
    }
};
