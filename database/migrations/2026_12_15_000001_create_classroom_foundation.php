<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('class_groups', function (Blueprint $t) {
            $t->id();
            $t->foreignId('teacher_id')->constrained('users')->cascadeOnDelete();
            $t->string('name');
            $t->timestamps();
            $t->unique(['teacher_id', 'name']);
        });
        Schema::create('roster_students', function (Blueprint $t) {
            $t->id();
            $t->foreignId('class_group_id')->constrained()->cascadeOnDelete();
            $t->string('display_name');
            $t->string('normalized_name')->index();
            $t->string('external_label')->nullable();
            $t->timestamps();
        });
        Schema::create('classrooms', function (Blueprint $t) {
            $t->id();
            $t->foreignId('teacher_id')->constrained('users')->cascadeOnDelete();
            $t->string('public_code', 64)->unique();
            $t->string('title');
            $t->enum('status', ['active', 'ended'])->default('active');
            $t->enum('admission_mode', ['free', 'roster'])->default('free');
            $t->boolean('attendance_open')->default(false);
            $t->boolean('queue_open')->default(false);
            $t->unsignedInteger('version')->default(1);
            $t->timestamp('ended_at')->nullable();
            $t->timestamps();
        });
        Schema::create('classroom_groups', function (Blueprint $t) {
            $t->id();
            $t->foreignId('classroom_id')->constrained()->cascadeOnDelete();
            $t->foreignId('source_group_id')->nullable()->constrained('class_groups')->nullOnDelete();
            $t->string('group_name_snapshot');
            $t->unique(['classroom_id', 'source_group_id']);
        });
        Schema::create('classroom_roster', function (Blueprint $t) {
            $t->id();
            $t->foreignId('classroom_id')->constrained()->cascadeOnDelete();
            $t->foreignId('classroom_group_id')->constrained()->cascadeOnDelete();
            $t->foreignId('source_roster_id')->nullable()->constrained('roster_students')->nullOnDelete();
            $t->string('name_snapshot');
            $t->string('group_snapshot');
        });
        Schema::create('participants', function (Blueprint $t) {
            $t->id();
            $t->foreignId('classroom_id')->constrained()->cascadeOnDelete();
            $t->foreignId('classroom_roster_id')->nullable()->constrained('classroom_roster')->nullOnDelete();
            $t->string('name_snapshot');
            $t->string('group_snapshot');
            $t->boolean('added_manually')->default(false);
            $t->unsignedInteger('session_generation')->default(1);
            $t->timestamp('last_seen_at')->nullable();
            $t->timestamps();
            $t->unique(['classroom_id', 'classroom_roster_id']);
        });
        Schema::create('topics', function (Blueprint $t) {
            $t->id();
            $t->foreignId('teacher_id')->constrained('users')->cascadeOnDelete();
            $t->string('name');
            $t->timestamps();
        });
        Schema::create('questions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('teacher_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('topic_id')->constrained()->restrictOnDelete();
            $t->enum('type', ['single', 'multiple', 'boolean', 'text', 'numeric']);
            $t->text('text');
            $t->json('options_json')->nullable();
            $t->json('key_json')->nullable();
            $t->text('explanation')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('test_templates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('teacher_id')->constrained('users')->cascadeOnDelete();
            $t->string('title');
            $t->enum('composition', ['fixed', 'random'])->default('fixed');
            $t->enum('mode', ['self_paced', 'teacher_led'])->default('self_paced');
            $t->json('settings_json')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
    }

    public function down(): void
    {
        foreach (['test_templates', 'questions', 'topics', 'participants', 'classroom_roster', 'classroom_groups', 'classrooms', 'roster_students', 'class_groups'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
