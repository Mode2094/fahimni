<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A lesson may carry several attached exams, in a teacher-defined order. The
 * old single pointer lived in lessons.metadata (exercise_exam_id); this pivot
 * is the new source of truth and is backfilled from that metadata so no
 * existing lesson loses its exercise.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lesson_exams', function (Blueprint $table) {
            $table->uuid('lesson_id');
            $table->uuid('exam_id');
            // after_video (right below the player) | after_content (after every
            // lesson content block).
            $table->string('position')->default('after_video');
            $table->integer('sort_order')->default(0);
            $table->timestampsTz();

            $table->primary(['lesson_id', 'exam_id']);
            $table->index('exam_id');
            $table->foreign('lesson_id')->references('id')->on('lessons')->cascadeOnDelete();
            $table->foreign('exam_id')->references('id')->on('exams')->cascadeOnDelete();
        });

        $this->backfillFromLessonMetadata();
    }

    private function backfillFromLessonMetadata(): void
    {
        $now = now();

        $rows = DB::table('lessons')
            ->select('id', 'metadata')
            ->whereNotNull('metadata')
            ->get();

        $insert = [];

        foreach ($rows as $row) {
            $metadata = $row->metadata;
            if (is_string($metadata)) {
                $metadata = json_decode($metadata, true) ?: [];
            }
            $metadata = (array) $metadata;

            $examId = $metadata['exercise_exam_id'] ?? null;
            if (! $examId) {
                continue;
            }

            $insert[] = [
                'lesson_id' => $row->id,
                'exam_id' => $examId,
                'position' => ($metadata['exercise_position'] ?? 'after_video') === 'after_content'
                    ? 'after_content'
                    : 'after_video',
                'sort_order' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($insert, 500) as $chunk) {
            DB::table('lesson_exams')->insertOrIgnore($chunk);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('lesson_exams');
    }
};
