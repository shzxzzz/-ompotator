<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function optionalTemplate(bool $optional): void
    {
        Schema::table('test_run_snapshots', fn (Blueprint $table) => $table->unsignedBigInteger('template_id')->nullable($optional)->change());
        // SQLite rebuilds the table when changing nullability.
        DB::statement("CREATE TRIGGER IF NOT EXISTS immutable_run_snapshot BEFORE UPDATE ON test_run_snapshots BEGIN SELECT RAISE(ABORT,'Immutable test snapshot'); END");
    }

    public function up(): void
    {
        $this->optionalTemplate(true);
        DB::statement("CREATE UNIQUE INDEX one_open_test ON test_runs(classroom_id) WHERE state='open' AND mode!='quick'");
        DB::statement("CREATE UNIQUE INDEX one_open_quick ON test_runs(classroom_id) WHERE state='open' AND mode='quick'");
        DB::statement('DROP INDEX one_open_run');
    }

    public function down(): void
    {
        if (DB::table('test_run_snapshots')->whereNull('template_id')->exists()) {
            throw new RuntimeException('Cannot roll back while quick questions exist.');
        }
        $this->optionalTemplate(false);
        DB::statement("CREATE UNIQUE INDEX one_open_run ON test_runs(classroom_id) WHERE state='open'");
        DB::statement('DROP INDEX one_open_quick');
        DB::statement('DROP INDEX one_open_test');
    }
};
