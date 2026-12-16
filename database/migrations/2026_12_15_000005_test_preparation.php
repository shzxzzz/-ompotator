<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('topics', fn (Blueprint $t) => $t->softDeletes());
        Schema::create('template_items', function (Blueprint $t) {
            $t->foreignId('template_id')->constrained('test_templates')->cascadeOnDelete();
            $t->foreignId('question_id')->constrained()->restrictOnDelete();
            $t->unsignedInteger('position');
            $t->unique(['template_id', 'question_id']);
            $t->unique(['template_id', 'position']);
        });
        Schema::create('template_quotas', function (Blueprint $t) {
            $t->foreignId('template_id')->constrained('test_templates')->cascadeOnDelete();
            $t->foreignId('topic_id')->nullable()->constrained()->restrictOnDelete();
            $t->unsignedInteger('question_count');
            $t->unique(['template_id', 'topic_id']);
        });
        Schema::create('test_run_snapshots', function (Blueprint $t) {
            $t->id();
            $t->foreignId('classroom_id')->constrained()->cascadeOnDelete();
            $t->foreignId('template_id')->constrained('test_templates')->restrictOnDelete();
            $t->json('payload');
            $t->timestamp('created_at');
        });
        DB::unprepared("CREATE TRIGGER immutable_run_snapshot BEFORE UPDATE ON test_run_snapshots BEGIN SELECT RAISE(ABORT,'Immutable test snapshot'); END");
    }

    public function down(): void
    {
        Schema::dropIfExists('test_run_snapshots');
        Schema::dropIfExists('template_quotas');
        Schema::dropIfExists('template_items');
        Schema::table('topics', fn (Blueprint $t) => $t->dropSoftDeletes());
    }
};
