<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseGroup;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\ExamQuestion;
use App\Models\Lesson;
use App\Models\Question;
use App\Models\Section;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\UuidV7;

/**
 * 2026-12 teacher-requirements release.
 *
 * Covers the exercise submission lifecycle (an ungraded exercise is complete
 * the moment it is handed in), the historical correction command, the Arabic
 * name search, the student profile «سلّم» / «لم يسلّم» areas and the teacher
 * «متابعة التسليمات» report.
 */
class TeacherRequirements2026_12Test extends TenantTestCase
{
    /** @return array{0: Tenant, 1: User, 2: Course, 3: Section} */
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
            'title' => 'Unit 1', 'sort_order' => 0, 'is_published' => true,
        ]);

        return [$tenant, $teacher, $course, $section];
    }

    private function enroll(Tenant $tenant, Course $course, User $student): Enrollment
    {
        return Enrollment::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'course_id' => $course->id,
            'user_id' => $student->id, 'status' => 'active', 'enrolled_at' => now(),
        ]);
    }

    /** A worksheet the teacher created with no pass mark (an ungraded exercise). */
    private function ungradedExam(Tenant $tenant, Course $course, Section $section, array $overrides = []): Exam
    {
        return Exam::create(array_merge([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'course_id' => $course->id,
            'section_id' => $section->id, 'title' => 'Worksheet', 'pass_mark_percent' => 0,
            'max_attempts' => 3, 'is_published' => true, 'duration_minutes' => 10,
            'assessment_mode' => Exam::MODE_GRADED, 'metadata' => [],
        ], $overrides));
    }

    private function manualHtmlQuestion(Tenant $tenant): Question
    {
        return Question::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id,
            'question_type' => Question::TYPE_INTERACTIVE_HTML, 'question_text' => 'Build the page',
            'points' => 10, 'is_active' => true,
            'metadata' => [
                'interactive' => ['html' => '<div></div>', 'css' => '', 'js' => '', 'height' => 300, 'auto_capture' => true],
                'grading' => ['mode' => 'manual'],
            ],
        ]);
    }

    private function attachQuestion(Tenant $tenant, Exam $exam, Question $question, int $order = 0): ExamQuestion
    {
        return ExamQuestion::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'exam_id' => $exam->id,
            'question_id' => $question->id, 'sort_order' => $order, 'points_override' => 10,
        ]);
    }

    private function submit(User $student, Tenant $tenant, Exam $exam, string $answer = 'x'): string
    {
        $headers = $this->authHeaders($student, $tenant);
        $attemptId = $this->withHeaders($headers)
            ->postJson("/api/v1/exams/{$exam->id}/attempt")->json('attempt.id');
        $eq = ExamQuestion::where('exam_id', $exam->id)->firstOrFail();

        $this->withHeaders($headers)
            ->postJson("/api/v1/exams/{$exam->id}/attempts/{$attemptId}/submit", [
                'answers' => [[
                    'exam_question_id' => $eq->id, 'question_id' => $eq->question_id,
                    'given_answer' => $answer,
                ]],
            ])->assertOk();

        return $attemptId;
    }

    // ─── 1. An ungraded exercise is complete the moment it is submitted ──

    /** @test */
    public function test_an_ungraded_worksheet_with_a_manual_question_is_never_queued_for_review(): void
    {
        [$tenant, , $course, $section] = $this->workspace();
        $student = $this->makeUser();
        $this->attachToTenant($student, $tenant, 'student');
        $this->enroll($tenant, $course, $student);

        $exam = $this->ungradedExam($tenant, $course, $section);
        $this->attachQuestion($tenant, $exam, $this->manualHtmlQuestion($tenant));

        $attemptId = $this->submit($student, $tenant, $exam, '<html>done</html>');

        $attempt = ExamAttempt::findOrFail($attemptId);
        $this->assertSame('submitted', $attempt->status);
        $this->assertFalse((bool) $attempt->needs_review, 'an ungraded exercise never waits for manual review');

        // And the teacher's dashboard counter does not see it either.
        $teacher = $this->makeUser();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $this->withHeaders($this->authHeaders($teacher, $tenant))
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('pending_exam_reviews', 0);
    }

    /** @test */
    public function test_a_real_graded_exam_with_a_manual_question_keeps_waiting_for_review(): void
    {
        [$tenant, $teacher, $course, $section] = $this->workspace();
        $student = $this->makeUser();
        $this->attachToTenant($student, $tenant, 'student');
        $this->enroll($tenant, $course, $student);

        $exam = $this->ungradedExam($tenant, $course, $section, ['pass_mark_percent' => 50]);
        $this->attachQuestion($tenant, $exam, $this->manualHtmlQuestion($tenant));

        $attemptId = $this->submit($student, $tenant, $exam, '<html>done</html>');

        $this->assertTrue((bool) ExamAttempt::findOrFail($attemptId)->needs_review);

        $this->withHeaders($this->authHeaders($teacher, $tenant))
            ->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('pending_exam_reviews', 1);
    }

    /** @test */
    public function test_the_teacher_attempt_list_hides_the_grade_of_an_ungraded_exercise(): void
    {
        [$tenant, $teacher, $course, $section] = $this->workspace();
        $student = $this->makeUser();
        $this->attachToTenant($student, $tenant, 'student');
        $this->enroll($tenant, $course, $student);
        $exam = $this->ungradedExam($tenant, $course, $section);
        $this->attachQuestion($tenant, $exam, $this->manualHtmlQuestion($tenant));
        $this->submit($student, $tenant, $exam);

        $this->withHeaders($this->authHeaders($teacher, $tenant))
            ->getJson("/api/v1/exams/{$exam->id}/attempts")
            ->assertOk()
            ->assertJsonPath('attempts.0.is_ungraded', true)
            ->assertJsonPath('attempts.0.needs_review', false)
            ->assertJsonPath('attempts.0.percentage', null)
            ->assertJsonPath('attempts.0.passed', null);
    }

    // ─── 2. Arabic, server-side name search ─────────────────────────────

    /** @test */
    public function test_the_teacher_student_list_searches_arabic_names_with_normalisation(): void
    {
        [$tenant, $teacher] = $this->workspace();

        $layla = $this->makeUser(['name' => 'ليْلى عبد الله']);
        $other = $this->makeUser(['name' => 'سعيد الحربي']);
        Course::where('tenant_id', $tenant->id)->first();

        foreach ([$layla, $other] as $s) {
            $this->attachToTenant($s, $tenant, 'student');
            $courseId = Course::where('tenant_id', $tenant->id)->value('id');
            Enrollment::create([
                'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'course_id' => $courseId,
                'user_id' => $s->id, 'status' => 'active', 'enrolled_at' => now(),
            ]);
        }

        // «ليلى» must find «ليْلى» (diacritics + alef maqsura both folded).
        $res = $this->withHeaders($this->authHeaders($teacher, $tenant))
            ->getJson('/api/v1/teacher/students?q='.urlencode('ليلى'))
            ->assertOk();

        $names = collect($res->json('students'))->pluck('name');
        $this->assertTrue($names->contains('ليْلى عبد الله'));
        $this->assertFalse($names->contains('سعيد الحربي'));

        // A partial fragment of the second name still finds the right row.
        $res = $this->withHeaders($this->authHeaders($teacher, $tenant))
            ->getJson('/api/v1/teacher/students?q='.urlencode('الحربي'))
            ->assertOk();
        $this->assertSame(['سعيد الحربي'], collect($res->json('students'))->pluck('name')->all());
    }

    /** @test */
    public function test_the_student_list_is_paginated_server_side(): void
    {
        [$tenant, $teacher, $course] = $this->workspace();

        for ($i = 0; $i < 7; $i++) {
            $student = $this->makeUser(['name' => 'طالب '.$i]);
            $this->attachToTenant($student, $tenant, 'student');
            $this->enroll($tenant, $course, $student);
        }

        $res = $this->withHeaders($this->authHeaders($teacher, $tenant))
            ->getJson('/api/v1/teacher/students?per_page=3&page=1')
            ->assertOk();

        $this->assertCount(3, $res->json('students'));
        $this->assertSame(7, $res->json('pagination.total'));
        $this->assertSame(3, $res->json('pagination.last_page'));
    }

    // ─── 3. Student profile: «سلّم» / «لم يسلّم» ───────────────────────

    /** @test */
    public function test_the_student_profile_separates_delivered_from_missing_exercises(): void
    {
        [$tenant, , $course, $section] = $this->workspace();
        $student = $this->makeUser();
        $this->attachToTenant($student, $tenant, 'student');
        $this->enroll($tenant, $course, $student);

        $done = $this->ungradedExam($tenant, $course, $section, ['title' => 'سلّمتُه']);
        $this->attachQuestion($tenant, $done, $this->manualHtmlQuestion($tenant));
        $missing = $this->ungradedExam($tenant, $course, $section, ['title' => 'لم أسلّمه']);

        $this->submit($student, $tenant, $done);

        $res = $this->withHeaders($this->authHeaders($student, $tenant))
            ->getJson('/api/v1/student/exercises')
            ->assertOk();

        $delivered = collect($res->json('delivered'));
        $notDelivered = collect($res->json('not_delivered'));

        $this->assertSame(['سلّمتُه'], $delivered->pluck('title')->all());
        $this->assertNotNull($delivered->first()['submitted_at']);
        $this->assertSame('delivered', $delivered->first()['status']);
        $this->assertSame(['لم أسلّمه'], $notDelivered->pluck('title')->all());
        $this->assertSame('not_delivered', $notDelivered->first()['status']);
    }

    /** @test */
    public function test_unpublished_or_group_restricted_exercises_are_never_listed_as_missing(): void
    {
        [$tenant, , $course, $section] = $this->workspace();
        $student = $this->makeUser();
        $this->attachToTenant($student, $tenant, 'student');
        $this->enroll($tenant, $course, $student);

        // Visible and owed.
        $this->ungradedExam($tenant, $course, $section, ['title' => 'متاح']);

        // Unpublished → invisible, never "missing".
        $this->ungradedExam($tenant, $course, $section, ['title' => 'مسودة', 'is_published' => false]);

        // Restricted to a group the student is not in → invisible.
        $restricted = $this->ungradedExam($tenant, $course, $section, ['title' => 'لمجموعة أخرى']);
        $group = CourseGroup::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'course_id' => $course->id,
            'name' => 'A', 'sort_order' => 0, 'is_active' => true,
        ]);
        DB::table('course_group_exam')->insert([
            'course_group_id' => $group->id, 'exam_id' => $restricted->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Availability window in the future → not yet owed.
        $this->ungradedExam($tenant, $course, $section, ['title' => 'لاحقاً', 'starts_at' => now()->addDay()]);

        $res = $this->withHeaders($this->authHeaders($student, $tenant))
            ->getJson('/api/v1/student/exercises')
            ->assertOk();

        $this->assertSame([], $res->json('delivered'));
        $this->assertSame(['متاح'], collect($res->json('not_delivered'))->pluck('title')->all());
    }

    // ─── 4. Teacher «متابعة التسليمات» report ─────────────────────────

    /** @test */
    public function test_the_submissions_report_counts_each_student_once_with_totals(): void
    {
        [$tenant, $teacher, $course, $section] = $this->workspace();

        $a = $this->makeUser(['name' => 'أحمد']);
        $b = $this->makeUser(['name' => 'بسام']);
        $c = $this->makeUser(['name' => 'جميل']);
        foreach ([$a, $b, $c] as $s) {
            $this->attachToTenant($s, $tenant, 'student');
            $this->enroll($tenant, $course, $s);
        }

        $exam = $this->ungradedExam($tenant, $course, $section);
        $this->attachQuestion($tenant, $exam, $this->manualHtmlQuestion($tenant));

        $this->submit($a, $tenant, $exam);
        // b submits twice (a retake) — still counted once.
        $this->submit($b, $tenant, $exam);
        $this->submit($b, $tenant, $exam);

        $res = $this->withHeaders($this->authHeaders($teacher, $tenant))
            ->getJson('/api/v1/teacher/submissions-report?exam_id='.$exam->id)
            ->assertOk();

        $this->assertSame(3, $res->json('summary.eligible'));
        $this->assertSame(2, $res->json('summary.submitted'));
        $this->assertSame(1, $res->json('summary.not_submitted'));
        $this->assertSame(66.7, (float) $res->json('summary.completion_percent'));

        $rows = collect($res->json('students'));
        $this->assertCount(3, $rows);
        $this->assertSame(1, $rows->where('student_name', 'بسام')->count());
        $this->assertFalse($rows->firstWhere('student_name', 'جميل')['submitted']);

        // Name search narrows only the visible rows, not the totals.
        $filtered = $this->withHeaders($this->authHeaders($teacher, $tenant))
            ->getJson('/api/v1/teacher/submissions-report?exam_id='.$exam->id.'&q='.urlencode('جميل'))
            ->assertOk();
        $this->assertSame(1, $filtered->json('pagination.total'));
        $this->assertSame(3, $filtered->json('summary.eligible'));

        // Not-submitted filter.
        $onlyMissing = $this->withHeaders($this->authHeaders($teacher, $tenant))
            ->getJson('/api/v1/teacher/submissions-report?exam_id='.$exam->id.'&status=not_submitted')
            ->assertOk();
        $this->assertSame(['جميل'], collect($onlyMissing->json('students'))->pluck('student_name')->all());
    }

    /** @test */
    public function test_the_submissions_report_is_tenant_isolated(): void
    {
        [$tenant, $teacher] = $this->workspace();
        [$otherTenant, , $otherCourse, $otherSection] = $this->workspace();
        $foreign = $this->ungradedExam($otherTenant, $otherCourse, $otherSection);

        $this->withHeaders($this->authHeaders($teacher, $tenant))
            ->getJson('/api/v1/teacher/submissions-report?exam_id='.$foreign->id)
            ->assertNotFound();
    }

    // ─── 5. Historical correction command ─────────────────────────────

    /** @test */
    public function test_the_correction_command_is_safe_idempotent_and_never_touches_graded_work(): void
    {
        [$tenant, $teacher, $course, $section] = $this->workspace();
        $student = $this->makeUser();
        $this->attachToTenant($student, $tenant, 'student');
        $this->enroll($tenant, $course, $student);

        // A historical pending submission: needs_review=true on an ungraded exam.
        $ungraded = $this->ungradedExam($tenant, $course, $section);
        $historical = ExamAttempt::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'exam_id' => $ungraded->id,
            'user_id' => $student->id, 'attempt_number' => 1, 'status' => 'submitted',
            'needs_review' => true, 'score' => 4, 'total_points' => 10, 'percentage' => 40,
            'passed' => false, 'started_at' => now()->subHour(), 'submitted_at' => now()->subMinutes(30),
        ]);

        // A real graded exam genuinely waiting for review — must be untouched.
        $graded = $this->ungradedExam($tenant, $course, $section, ['pass_mark_percent' => 50]);
        $realReview = ExamAttempt::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'exam_id' => $graded->id,
            'user_id' => $student->id, 'attempt_number' => 1, 'status' => 'submitted',
            'needs_review' => true, 'started_at' => now()->subHour(), 'submitted_at' => now()->subMinutes(20),
        ]);

        // An abandoned attempt — never converted.
        $abandoned = ExamAttempt::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'exam_id' => $ungraded->id,
            'user_id' => $student->id, 'attempt_number' => 2, 'status' => 'in_progress',
            'needs_review' => true, 'started_at' => now()->subMinutes(5),
        ]);

        // Dry run writes nothing.
        $this->artisan('exercises:mark-ungraded-complete')->assertExitCode(0);
        $this->assertTrue((bool) $historical->fresh()->needs_review);

        // Apply.
        $this->artisan('exercises:mark-ungraded-complete', ['--apply' => true])->assertExitCode(0);

        $this->assertFalse((bool) $historical->fresh()->needs_review);
        // Answers/score/timestamps are preserved, nothing is fabricated.
        $this->assertSame('4.00', (string) $historical->fresh()->score);
        $this->assertNotNull($historical->fresh()->submitted_at);
        // The correction never notifies anyone: no exam notification exists
        // beyond the unrelated enrolment notice from setting the test up.
        $examNotifications = DB::table('notifications')
            ->where('tenant_id', $tenant->id)
            ->whereIn('type', ['exam.submitted', 'exam.graded', 'exam.review_required'])
            ->count();
        $this->assertSame(0, $examNotifications);

        // The real graded review and the abandoned attempt are untouched.
        $this->assertTrue((bool) $realReview->fresh()->needs_review);
        $this->assertTrue((bool) $abandoned->fresh()->needs_review);
        $this->assertSame('in_progress', $abandoned->fresh()->status);

        // Idempotent: a second run changes nothing.
        $this->artisan('exercises:mark-ungraded-complete', ['--apply' => true])->assertExitCode(0);
        $this->assertFalse((bool) $historical->fresh()->needs_review);
    }

    // ─── 6. Attempt lifecycle: opening without submitting is free ───────

    /** @test */
    public function test_opening_a_graded_attempt_without_submitting_does_not_consume_a_slot(): void
    {
        [$tenant, , $course, $section] = $this->workspace();
        $student = $this->makeUser();
        $this->attachToTenant($student, $tenant, 'student');
        $this->enroll($tenant, $course, $student);

        $exam = $this->ungradedExam($tenant, $course, $section, ['pass_mark_percent' => 50, 'max_attempts' => 1]);
        $this->attachQuestion($tenant, $exam, $this->manualHtmlQuestion($tenant));

        $headers = $this->authHeaders($student, $tenant);

        // Open twice (a reload / reconnect) — the same live attempt resumes.
        $first = $this->withHeaders($headers)->postJson("/api/v1/exams/{$exam->id}/attempt")->assertOk();
        $second = $this->withHeaders($headers)->postJson("/api/v1/exams/{$exam->id}/attempt")->assertOk();

        $this->assertSame($first->json('attempt.id'), $second->json('attempt.id'));
        $this->assertTrue($second->json('resumed'));
        $this->assertSame(1, ExamAttempt::where('exam_id', $exam->id)->count(), 'opening must not create a second attempt');
        $this->assertSame(1, $second->json('attempts_left'), 'an unsubmitted attempt consumes nothing');

        // A duplicate submit is idempotent: it returns the stored result
        // instead of a 404 and never double-records the attempt.
        $attemptId = $first->json('attempt.id');
        $eq = ExamQuestion::where('exam_id', $exam->id)->firstOrFail();
        $payload = ['answers' => [[
            'exam_question_id' => $eq->id, 'question_id' => $eq->question_id, 'given_answer' => 'x',
        ]]];
        $this->withHeaders($headers)->postJson("/api/v1/exams/{$exam->id}/attempts/{$attemptId}/submit", $payload)->assertOk();
        $this->withHeaders($headers)->postJson("/api/v1/exams/{$exam->id}/attempts/{$attemptId}/submit", $payload)
            ->assertOk()
            ->assertJsonPath('already_submitted', true);

        $this->assertSame(1, ExamAttempt::where('exam_id', $exam->id)->count());
    }

    /** @test */
    public function test_the_teacher_attempt_list_route_is_reachable_for_staff_and_closed_to_students(): void
    {
        [$tenant, $teacher, $course, $section] = $this->workspace();
        $student = $this->makeUser();
        $this->attachToTenant($student, $tenant, 'student');
        $this->enroll($tenant, $course, $student);
        $exam = $this->ungradedExam($tenant, $course, $section);
        $this->attachQuestion($tenant, $exam, $this->manualHtmlQuestion($tenant));
        $this->submit($student, $tenant, $exam);

        // The exact URL the teacher grading page calls must exist for staff.
        $this->withHeaders($this->authHeaders($teacher, $tenant))
            ->getJson('/api/v1/exam-attempts')
            ->assertOk()
            ->assertJsonPath('summary.total', 1);

        // A student may never list the tenant's attempts through it.
        $this->withHeaders($this->authHeaders($student, $tenant))
            ->getJson('/api/v1/exam-attempts')
            ->assertForbidden();
    }
}
