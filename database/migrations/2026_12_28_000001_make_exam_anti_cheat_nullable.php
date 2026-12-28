<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Anti-cheat becomes an explicit, per-worksheet/exam choice.
 *
 * The column turns tri-state:
 *  - NULL  → automatic. A formal graded exam is protected; an ungraded
 *            worksheet (no pass mark) or a skill practice never is.
 *  - true  → the teacher armed proctoring on purpose.
 *  - false → the teacher turned it off on purpose.
 *
 * Every existing row becomes NULL. Graded exams keep exactly the proctoring
 * they had (auto = on); ungraded worksheets/practice finally stop firing
 * violations and auto-submitting on a tab switch. No attempt, answer, grade or
 * notification is touched — only the exam's own setting.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exams', function (Blueprint $table) {
            $table->boolean('anti_cheat_enabled')->nullable()->default(null)->change();
        });

        DB::table('exams')->update(['anti_cheat_enabled' => null]);
    }

    public function down(): void
    {
        DB::table('exams')->whereNull('anti_cheat_enabled')->update(['anti_cheat_enabled' => true]);

        Schema::table('exams', function (Blueprint $table) {
            $table->boolean('anti_cheat_enabled')->nullable(false)->default(true)->change();
        });
    }
};
