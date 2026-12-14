<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamQuestion;
use App\Models\Lesson;
use App\Models\Question;
use App\Models\Section;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\UuidV7;

/**
 * Regression coverage for the 2026-11 follow-up: the teacher's exercises are
 * created as mode "graded" but with a 0% pass mark (no pass mark at all). They
 * must behave like ungraded exercises on every student surface — no 0.00% and
 * no «لم تنجح» — while a real graded exam keeps its percentage and pass/fail.
 */
class UngradedExerciseSurfaces2026_11Test extends TenantTestCase
{
    /**
     * @return array{0: \App\Models\Tenant, 1: \App\Models\User, 2: Course, 3: Section}
     */
    private function workspace(): array
    {
        $tenant = $this->makeTenant();
        $this->attachSubscription($tenant);
        $teacher = $this->makeUser();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $course = Course::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'teacher_id' => $teacher->id,
            'title' => 'Calculus', 'slug' => 'calculus-'.UuidV7::generate(), 'is_published' => true,
        ]);
        $section = Section::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'course_id' => $course->id,
            'title' => 'S', 'sort_order' => 0, 'is_published' => true,
        ]);

        return [$tenant, $teacher, $course, $section];
    }

    private function enroll($tenant, Course $course, $student): Enrollment
    {
        return Enrollment::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'course_id' => $course->id,
            'user_id' => $student->id, 'status' => 'active', 'enrolled_at' => now(),
        ]);
    }

    /**
     * A worksheet as the teacher actually created it: mode "graded" but with a
     * 0% pass mark, and one multiple-choice question that auto-grades (so a
     * submit does not need manual review).
     */
    private function worksheet($tenant, Course $course, Section $section, float $passMark = 0): Exam
    {
        $exam = Exam::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'course_id' => $course->id,
            'section_id' => $section->id, 'title' => 'ورقة عمل الاشتقاق', 'pass_mark_percent' => $passMark,
            'max_attempts' => 3, 'is_published' => true, 'duration_minutes' => 10,
            'assessment_mode' => Exam::MODE_GRADED, 'metadata' => [],
        ]);

        $question = Question::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id,
            'question_type' => 'multiple_choice', 'question_text' => 'Q1',
            'points' => 5, 'is_active' => true, 'metadata' => [],
        ]);
        ExamQuestion::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'exam_id' => $exam->id,
            'question_id' => $question->id, 'sort_order' => 0, 'points_override' => null,
        ]);

        return $exam;
    }

    /** A graded exam with a manual-review (interactive HTML) question. */
    private function reviewExam($tenant, Course $course, Section $section): Exam
    {
        $exam = Exam::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'course_id' => $course->id,
            'section_id' => $section->id, 'title' => 'HTML exercise', 'pass_mark_percent' => 50,
            'max_attempts' => 3, 'is_published' => true, 'duration_minutes' => 30,
            'assessment_mode' => Exam::MODE_GRADED, 'metadata' => [],
        ]);
        $question = Question::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id,
            'question_type' => Question::TYPE_INTERACTIVE_HTML, 'question_text' => 'Build the page',
            'points' => 10, 'is_active' => true,
            'metadata' => [
                'interactive' => ['html' => '<div></div>', 'css' => '', 'js' => '', 'height' => 300, 'auto_capture' => true],
                'grading' => ['mode' => 'manual'],
            ],
        ]);
        ExamQuestion::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'exam_id' => $exam->id,
            'question_id' => $question->id, 'sort_order' => 0, 'points_override' => null,
        ]);

        return $exam;
    }

    private function submit($student, $tenant, Exam $exam, string $answer): array
    {
        $headers = $this->authHeaders($student, $tenant);
        $attemptId = $this->withHeaders($headers)
            ->postJson("/api/v1/exams/{$exam->id}/attempt")->json('attempt.id');
        $eq = ExamQuestion::where('exam_id', $exam->id)->firstOrFail();

        $result = $this->withHeaders($headers)
            ->postJson("/api/v1/exams/{$exam->id}/attempts/{$attemptId}/submit", [
                'answers' => [[
                    'exam_question_id' => $eq->id, 'question_id' => $eq->question_id,
                    'given_answer' => $answer,
                ]],
            ])
            ->assertOk();

        return [$attemptId, $result];
    }

    // ─── The notification must say "submitted", never a 0% or "failed" ──

    /** @test */
    public function test_an_ungraded_worksheet_submission_notifies_submitted_not_failed(): void
    {
        [$tenant, , $course, $section] = $this->workspace();
        $student = $this->makeUser();
        $this->attachToTenant($student, $tenant, 'student');
        $this->enroll($tenant, $course, $student);
        $exam = $this->worksheet($tenant, $course, $section);

        [$attemptId] = $this->submit($student, $tenant, $exam, 'wrong');

        $attempt = ExamAttempt::findOrFail($attemptId);
        $this->assertFalse((bool) $attempt->needs_review);

        $row = DB::table('notifications')
            ->where('notifiable_id', $student->id)
            ->whereIn('type', ['exam.submitted', 'exam.graded'])
            ->orderByDesc('created_at')
            ->first();

        $this->assertNotNull($row, 'the student must receive a submission notification');
        $this->assertSame('exam.submitted', $row->type);
        $this->assertStringContainsString('تم تسليم التمرين', (string) $row->title);
        $this->assertStringNotContainsString('%', (string) $row->body);
        $this->assertStringNotContainsString('لم تنجح', (string) $row->title);
        $this->assertStringNotContainsString('لم تنجح', (string) $row->body);

        // And no graded notification was emitted alongside it.
        $this->assertSame(0, DB::table('notifications')
            ->where('notifiable_id', $student->id)
            ->where('type', 'exam.graded')
            ->count());
    }

    /** @test */
    public function test_a_real_graded_exam_still_reports_its_percentage_and_failure(): void
    {
        [$tenant, , $course, $section] = $this->workspace();
        $student = $this->makeUser();
        $this->attachToTenant($student, $tenant, 'student');
        $this->enroll($tenant, $course, $student);
        $exam = $this->worksheet($tenant, $course, $section, passMark: 50);

        $this->submit($student, $tenant, $exam, 'wrong');

        $row = DB::table('notifications')
            ->where('notifiable_id', $student->id)
            ->whereIn('type', ['exam.submitted', 'exam.graded'])
            ->orderByDesc('created_at')
            ->first();

        $this->assertNotNull($row);
        $this->assertSame('exam.graded', $row->type);
        $this->assertStringContainsString('لم تنجح', (string) $row->title);
        $this->assertStringContainsString('نتيجتك', (string) $row->body);
    }

    /** @test */
    public function test_a_manual_review_submission_is_notified_as_submitted_not_failed(): void
    {
        [$tenant, , $course, $section] = $this->workspace();
        $student = $this->makeUser();
        $this->attachToTenant($student, $tenant, 'student');
        $this->enroll($tenant, $course, $student);
        $exam = $this->reviewExam($tenant, $course, $section);

        $this->submit($student, $tenant, $exam, '<html>answer</html>');

        $row = DB::table('notifications')
            ->where('notifiable_id', $student->id)
            ->whereIn('type', ['exam.submitted', 'exam.graded'])
            ->orderByDesc('created_at')
            ->first();

        $this->assertNotNull($row);
        $this->assertSame('exam.submitted', $row->type);
        $this->assertStringContainsString('تم تسليم التمرين', (string) $row->title);
        $this->assertStringNotContainsString('%', (string) $row->body);
        $this->assertStringNotContainsString('لم تنجح', (string) $row->title);
    }

    // ─── The student-facing payloads carry the ungraded flag ───────────

    /** @test */
    public function test_the_results_feed_hides_the_grade_of_an_ungraded_worksheet(): void
    {
        [$tenant, , $course, $section] = $this->workspace();
        $student = $this->makeUser();
        $this->attachToTenant($student, $tenant, 'student');
        $this->enroll($tenant, $course, $student);
        $exam = $this->worksheet($tenant, $course, $section);

        $this->submit($student, $tenant, $exam, 'wrong');

        $res = $this->withHeaders($this->authHeaders($student, $tenant))
            ->getJson('/api/v1/student/exam-attempts')
            ->assertOk();

        $row = collect($res->json('attempts'))->firstWhere('exam_id', $exam->id);
        $this->assertNotNull($row);
        $this->assertTrue($row['is_ungraded']);
        $this->assertNull($row['percentage']);
        $this->assertNull($row['passed']);
        $this->assertNull($row['score']);
    }

    /** @test */
    public function test_the_exam_resource_exposes_the_ungraded_flag(): void
    {
        [$tenant, , $course, $section] = $this->workspace();
        $student = $this->makeUser();
        $this->attachToTenant($student, $tenant, 'student');
        $this->enroll($tenant, $course, $student);

        $worksheet = $this->worksheet($tenant, $course, $section);
        $graded = $this->worksheet($tenant, $course, $section, passMark: 50);

        $headers = $this->authHeaders($student, $tenant);

        $this->withHeaders($headers)->getJson("/api/v1/exams/{$worksheet->id}")
            ->assertOk()
            ->assertJsonPath('exam.is_ungraded', true)
            ->assertJsonPath('exam.has_pass_mark', false);

        $this->withHeaders($headers)->getJson("/api/v1/exams/{$graded->id}")
            ->assertOk()
            ->assertJsonPath('exam.is_ungraded', false)
            ->assertJsonPath('exam.has_pass_mark', true);
    }

    /** @test */
    public function test_the_lesson_exercise_payload_flags_a_no_pass_mark_worksheet(): void
    {
        [$tenant, , $course, $section] = $this->workspace();
        $student = $this->makeUser();
        $this->attachToTenant($student, $tenant, 'student');
        $this->enroll($tenant, $course, $student);

        $worksheet = $this->worksheet($tenant, $course, $section);
        $lesson = Lesson::create([
            'id' => UuidV7::generate(), 'section_id' => $section->id, 'tenant_id' => $tenant->id,
            'title' => 'Lesson', 'lesson_type' => 'text', 'is_published' => true,
            'sort_order' => 0, 'is_free_preview' => false,
            'metadata' => ['exercise_exam_id' => $worksheet->id],
        ]);

        $this->withHeaders($this->authHeaders($student, $tenant))
            ->getJson("/api/v1/public/courses/{$course->id}/lessons/{$lesson->id}")
            ->assertOk()
            ->assertJsonPath('exercise.is_ungraded', true)
            ->assertJsonPath('exercise.has_pass_mark', false)
            ->assertJsonPath('exercise.assessment_mode', 'graded');
    }

    // ─── Notifications already stored before the fix must not leak ──────

    /**
     * The teacher's student already has old "exam.graded" rows reading
     * «لم تنجح … نتيجتك: 0.00%». Those rows must read as a submission on the
     * notifications page, without mutating the stored payload.
     */
    private function legacyGradedNotification($tenant, $student, Exam $exam, string $percentage = '0.00'): string
    {
        $id = UuidV7::generate();
        DB::table('notifications')->insert([
            'id' => $id, 'tenant_id' => $tenant->id, 'type' => 'exam.graded',
            'notifiable_type' => \App\Models\User::class, 'notifiable_id' => $student->id,
            'title' => "لم تنجح في الاختبار: {$exam->title}",
            'body' => "تم تصحيح اختبارك '{$exam->title}'. نتيجتك: {$percentage}%",
            'data' => json_encode(['exam_id' => $exam->id, 'exam_title' => $exam->title, 'percentage' => $percentage, 'passed' => false]),
            'read_at' => null, 'read_in_app' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** @test */
    public function test_a_legacy_graded_notification_for_an_ungraded_exam_reads_as_submitted(): void
    {
        [$tenant, , $course, $section] = $this->workspace();
        $student = $this->makeUser();
        $this->attachToTenant($student, $tenant, 'student');
        $exam = $this->worksheet($tenant, $course, $section);
        $id = $this->legacyGradedNotification($tenant, $student, $exam);

        $res = $this->withHeaders($this->authHeaders($student, $tenant))
            ->getJson('/api/v1/notifications')
            ->assertOk();

        $row = collect($res->json('notifications'))->firstWhere('id', $id);
        $this->assertNotNull($row);
        $this->assertSame(0, preg_match('/لم تنجح|0\.00%|نتيجتك/u', $row['title'].' '.$row['body']));
        $this->assertStringContainsString('تم تسليم التمرين', $row['title']);
    }

    /** @test */
    public function test_a_legacy_graded_notification_for_a_real_graded_exam_is_untouched(): void
    {
        [$tenant, , $course, $section] = $this->workspace();
        $student = $this->makeUser();
        $this->attachToTenant($student, $tenant, 'student');
        $exam = $this->worksheet($tenant, $course, $section, passMark: 50);
        $id = $this->legacyGradedNotification($tenant, $student, $exam);

        $res = $this->withHeaders($this->authHeaders($student, $tenant))
            ->getJson('/api/v1/notifications')
            ->assertOk();

        $row = collect($res->json('notifications'))->firstWhere('id', $id);
        $this->assertNotNull($row);
        $this->assertStringContainsString('لم تنجح', $row['title']);
        $this->assertStringContainsString('نتيجتك', $row['body']);

        // The stored payload is never mutated by the read-time rewrite.
        $stored = DB::table('notifications')->where('id', $id)->first();
        $this->assertStringContainsString('0.00', (string) $stored->body);
    }
}
