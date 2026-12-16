<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('test_runs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('classroom_id')->constrained()->cascadeOnDelete();
            $t->foreignId('snapshot_id')->unique()->constrained('test_run_snapshots')->cascadeOnDelete();
            $t->string('title');
            $t->enum('state', ['open', 'closed', 'published'])->default('open');
            $t->unsignedInteger('total');
            $t->unsignedInteger('minutes')->nullable();
            $t->boolean('no_return');
            $t->bigInteger('opened_at');
            $t->bigInteger('closed_at')->nullable();
        });
        DB::statement("CREATE UNIQUE INDEX one_open_run ON test_runs(classroom_id) WHERE state='open'");
        Schema::create('attempts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('test_run_id')->constrained()->cascadeOnDelete();
            $t->foreignId('participant_id')->constrained()->cascadeOnDelete();
            $t->unique(['test_run_id', 'participant_id']);
            $t->unsignedInteger('current_position')->default(1);
            $t->unsignedInteger('version')->default(0);
            $t->bigInteger('started_at');
            $t->bigInteger('deadline_at')->nullable();
            $t->bigInteger('finalized_at')->nullable();
            $t->enum('final_reason', ['submitted', 'timeout', 'closed'])->nullable();
            $t->index(['finalized_at', 'deadline_at']);
        });
        Schema::create('attempt_questions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('attempt_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('question_key');
            $t->unsignedInteger('position');
            $t->unique(['attempt_id', 'question_key']);
            $t->unique(['attempt_id', 'position']);
            $t->bigInteger('locked_at')->nullable();
            $t->json('value_json')->nullable();
            $t->unsignedInteger('revision')->default(0);
            $t->uuid('mutation_id')->nullable();
            $t->bigInteger('saved_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attempt_questions');
        Schema::dropIfExists('attempts');
        Schema::dropIfExists('test_runs');
    }
};
