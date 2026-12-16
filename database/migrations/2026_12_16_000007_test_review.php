<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('test_runs', function (Blueprint $t) {
            $t->string('mode')->default('self_paced');
            $t->unsignedInteger('step')->default(0);
            $t->boolean('accepting')->default(false);
            $t->unsignedInteger('review_version')->default(0);
            $t->bigInteger('published_at')->nullable();
        });
        Schema::table('attempt_questions', function (Blueprint $t) {
            $t->string('manual_score')->nullable();
            $t->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
        });
        Schema::table('attempts', fn (Blueprint $t) => $t->json('published_result')->nullable());
    }

    public function down(): void
    {
        Schema::table('attempts', fn (Blueprint $t) => $t->dropColumn('published_result'));
        Schema::table('attempt_questions', function (Blueprint $t) {
            $t->dropConstrainedForeignId('reviewer_id');
            $t->dropColumn('manual_score');
        });
        Schema::table('test_runs', fn (Blueprint $t) => $t->dropColumn(['mode', 'step', 'accepting', 'review_version', 'published_at']));
    }
};
