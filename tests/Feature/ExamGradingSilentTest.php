<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Exam;
use App\Models\ExamAnswer;
use App\Models\ExamAttempt;
use App\Models\ExamQuestion;
use App\Models\Question;
use App\Models\Section;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\UuidV7;

/**
 * تصحيح المعلم صامت.
 *
 * Opening or grading a submission must never notify the student — the only
 * student-facing exam notification is the one sent at submit time (see
 * ExamAttemptObserver). Grading must still clear the pending-review counter
 * (`needs_review = false`) so the teacher's list stays correct.
 */
class ExamGradingSilentTest extends TenantTestCase
{
    public function test_grading_a_submission_does_not_notify_the_student(): void
    {
        $tenant = $this->makeTenant();
        $this->attachSubscription($tenant);

        $teacher = $this->makeUser();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $student = $this->makeUser();
        $this->attachToTenant($student, $tenant, 'student');

        $course = Course::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id,
            'title' => 'Physics 101', 'slug' => 'physics-'.UuidV7::generate(), 'is_published' => true,
        ]);
        $section = Section::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id,
            'course_id' => $course->id, 'title' => 'Unit 1', 'sort_order' => 0,
        ]);
        $exam = Exam::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id,
            'course_id' => $course->id, 'section_id' => $section->id,
            'title' => 'Quiz 1', 'pass_mark_percent' => 50, 'max_attempts' => 3,
            'is_published' => true, 'duration_minutes' => 30, 'metadata' => [],
        ]);
        $question = Question::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id,
            'question_type' => 'multiple_choice', 'question_text' => 'Q',
            'points' => 10, 'is_active' => true, 'metadata' => [],
        ]);
        $examQuestion = ExamQuestion::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id,
            'exam_id' => $exam->id, 'question_id' => $question->id,
            'sort_order' => 0, 'points_override' => null,
        ]);

        // A submission left for manual review (the state the teacher grades).
        $attempt = ExamAttempt::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id,
            'exam_id' => $exam->id, 'user_id' => $student->id,
            'attempt_number' => 1, 'status' => 'submitted',
            'score' => 0, 'total_points' => 10, 'percentage' => 0,
            'passed' => false, 'needs_review' => true,
            'started_at' => now()->subMinutes(10), 'submitted_at' => now(),
        ]);
        $answer = ExamAnswer::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id,
            'exam_attempt_id' => $attempt->id,
            'exam_question_id' => $examQuestion->id, 'question_id' => $question->id,
            'given_answer' => ['answer' => 'A'], 'is_correct' => null,
            'points_earned' => 0, 'points_max' => 10,
        ]);

        // Start from a clean slate: creating rows above must not have notified.
        DB::table('notifications')->delete();

        $res = $this->withHeaders($this->authHeaders($teacher, $tenant))
            ->postJson("/api/v1/exams/{$exam->id}/attempts/{$attempt->id}/grade", [
                'answers' => [['exam_answer_id' => $answer->id, 'points_earned' => 10]],
            ]);

        $res->assertOk();

        // The counter clears even though the student is not told.
        $this->assertFalse((bool) $attempt->fresh()->needs_review, 'grading must clear needs_review');

        // No student notification of any kind was produced by the grading call.
        $this->assertSame(0, (int) DB::table('notifications')
            ->where('notifiable_id', $student->id)
            ->where('notifiable_type', \App\Models\User::class)
            ->count(), 'grading a submission must not notify the student');
    }
}
