<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('classrooms', function (Blueprint $t) {
            $t->unsignedInteger('queue_version')->default(0);
            $t->unsignedInteger('queue_epoch')->default(0);
        });
        Schema::table('participants', function (Blueprint $t) {
            $t->unsignedInteger('queue_revision')->default(0);
            $t->string('queue_notice')->nullable();
        });
        Schema::create('queue_reasons', function (Blueprint $t) {
            $t->id();
            $t->foreignId('teacher_id')->constrained('users')->cascadeOnDelete();
            $t->string('label', 80);
            $t->unsignedInteger('revision')->default(0);
            $t->unique(['teacher_id', 'label']);
        });
        $seed = '';
        foreach (['Сдать лабораторную работу', 'Задать вопрос', 'Обсудить курсовую работу'] as $label) {
            DB::statement('INSERT INTO queue_reasons (teacher_id,label) SELECT id, ? FROM users', [$label]);
            $seed .= "INSERT INTO queue_reasons (teacher_id,label) VALUES (NEW.id,'$label');";
        }
        DB::unprepared("CREATE TRIGGER init_reasons AFTER INSERT ON users BEGIN $seed END");
        Schema::create('active_queue_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('classroom_id')->constrained()->cascadeOnDelete();
            $t->foreignId('participant_id')->constrained()->cascadeOnDelete();
            $t->string('reason_snapshot');
            $t->unsignedInteger('position');
            $t->enum('state', ['waiting', 'called'])->default('waiting');
            $t->unique(['classroom_id', 'participant_id']);
            $t->index(['classroom_id', 'state', 'position']);
        });
        DB::statement("CREATE UNIQUE INDEX one_called ON active_queue_entries(classroom_id) WHERE state='called'");
        DB::unprepared("CREATE TRIGGER clear_queue AFTER UPDATE OF status ON classrooms WHEN NEW.status='ended' BEGIN
            DELETE FROM active_queue_entries WHERE classroom_id=NEW.id;
            UPDATE participants SET queue_notice=NULL, queue_revision=0 WHERE classroom_id=NEW.id;
            UPDATE classrooms SET queue_open=0 WHERE id=NEW.id;
        END");
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER clear_queue');
        DB::statement('DROP TRIGGER init_reasons');
        Schema::dropIfExists('active_queue_entries');
        Schema::dropIfExists('queue_reasons');
        Schema::table('participants', fn (Blueprint $t) => $t->dropColumn(['queue_revision', 'queue_notice']));
        Schema::table('classrooms', fn (Blueprint $t) => $t->dropColumn(['queue_version', 'queue_epoch']));
    }
};
