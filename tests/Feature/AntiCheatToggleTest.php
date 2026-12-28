<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamQuestion;
use App\Models\Question;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Uid\UuidV7;

/**
 * مفتاح «تفعيل نظام مراقبة الاختبار» — مستقل لكل ورقة عمل/اختبار.
 *
 * A worksheet or exam carries its own anti-cheat choice. It is tri-state:
 * NULL = automatic (a formal graded exam is protected, an ungraded worksheet
 * with no pass mark is not), true/false = the teacher's explicit choice. A
 * skill practice is never proctored at all. These tests lock the default down
 * so an ungraded worksheet can never auto-submit a student on a tab switch.
 */
class AntiCheatToggleTest extends TenantTestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $student;

    private User $teacher;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->makeTenant();
        $this->attachSubscription($this->tenant);

        $this->teacher = $this->makeUser();
        $this->attachToTenant($this->teacher, $this->tenant, 'teacher');

        $this->student = $this->makeUser();
        $this->attachToTenant($this->student, $this->tenant, 'student');

        $this->course = Course::create([
            'id' => UuidV7::generate(), 'tenant_id' => $this->tenant->id,
            'title' => 'Physics', 'slug' => 'physics-'.UuidV7::generate(), 'is_published' => true,
        ]);
        Enrollment::create([
            'id' => UuidV7::generate(), 'tenant_id' => $this->tenant->id,
            'course_id' => $this->course->id, 'user_id' => $this->student->id,
            'status' => 'active', 'progress_percent' => 0,
            'enrolled_at' => now(), 'source' => 'manual', 'metadata' => [],
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function makeExam(array $overrides = []): Exam
    {
        $exam = Exam::create(array_merge([
            'id' => UuidV7::generate(), 'tenant_id' => $this->tenant->id,
            'course_id' => $this->course->id, 'title' => 'Worksheet',
            'pass_mark_percent' => 0, 'max_attempts' => 3, 'is_published' => true,
            'duration_minutes' => 30, 'anti_cheat_enabled' => null,
            'assessment_mode' => Exam::MODE_GRADED, 'metadata' => [],
        ], $overrides));

        $q = Question::create([
            'id' => UuidV7::generate(), 'tenant_id' => $this->tenant->id,
            'question_type' => 'multiple_choice', 'question_text' => 'Q1',
            'points' => 5, 'is_active' => true, 'metadata' => [],
        ]);
        ExamQuestion::create([
            'id' => UuidV7::generate(), 'tenant_id' => $this->tenant->id,
            'exam_id' => $exam->id, 'question_id' => $q->id,
            'sort_order' => 0, 'points_override' => null,
        ]);

        return $exam;
    }

    private function start(Exam $exam): TestResponse
    {
        return $this->withHeaders($this->authHeaders($this->student, $this->tenant))
            ->postJson("/api/v1/exams/{$exam->id}/attempt");
    }

    private function violation(Exam $exam, string $attemptId): TestResponse
    {
        return $this->withHeaders($this->authHeaders($this->student, $this->tenant))
            ->postJson("/api/v1/exams/{$exam->id}/attempts/{$attemptId}/violation");
    }

    public function test_an_ungraded_worksheet_is_not_proctored_by_default(): void
    {
        $exam = $this->makeExam(); // no pass mark, no explicit choice

        $this->assertFalse($exam->effectiveAntiCheat());

        $attemptId = $this->start($exam)
            ->assertOk()
            ->assertJsonPath('exam.anti_cheat_enabled', false)
            ->assertJsonPath('exam.anti_cheat_violation_limit', 0)
            ->json('attempt.id');

        // Leaving the page on an ungraded worksheet never counts and never
        // auto-submits.
        $this->violation($exam, $attemptId)
            ->assertOk()
            ->assertJsonPath('violations', 0)
            ->assertJsonPath('limit', 0)
            ->assertJsonPath('should_submit', false);
    }

    public function test_a_graded_exam_is_proctored_by_default(): void
    {
        $exam = $this->makeExam(['pass_mark_percent' => 50]);

        $this->assertTrue($exam->effectiveAntiCheat());

        $this->start($exam)
            ->assertOk()
            ->assertJsonPath('exam.anti_cheat_enabled', true)
            ->assertJsonPath('exam.anti_cheat_violation_limit', Exam::ANTI_CHEAT_VIOLATION_LIMIT);
    }

    public function test_a_teacher_can_arm_an_ungraded_worksheet_explicitly(): void
    {
        $exam = $this->makeExam(['anti_cheat_enabled' => true]);

        $this->assertTrue($exam->effectiveAntiCheat());

        $attemptId = $this->start($exam)->assertOk()->json('attempt.id');

        $this->violation($exam, $attemptId)
            ->assertOk()
            ->assertJsonPath('violations', 1)
            ->assertJsonPath('should_submit', false);
    }

    public function test_a_teacher_can_disable_a_graded_exam(): void
    {
        $exam = $this->makeExam(['pass_mark_percent' => 50, 'anti_cheat_enabled' => false]);

        $this->assertFalse($exam->effectiveAntiCheat());

        $attemptId = $this->start($exam)
            ->assertOk()
            ->assertJsonPath('exam.anti_cheat_enabled', false)
            ->json('attempt.id');

        $this->violation($exam, $attemptId)
            ->assertOk()
            ->assertJsonPath('should_submit', false);
    }

    public function test_practice_is_never_proctored_even_when_flagged(): void
    {
        $exam = $this->makeExam([
            'assessment_mode' => Exam::MODE_PRACTICE,
            'anti_cheat_enabled' => true,
        ]);

        $this->assertFalse($exam->effectiveAntiCheat());
    }

    public function test_the_editor_switch_persists_the_explicit_choice_and_auto_when_cleared(): void
    {
        $exam = $this->makeExam();

        // The teacher arms it: the setting persists as an explicit true.
        $this->withHeaders($this->authHeaders($this->teacher, $this->tenant))
            ->putJson("/api/v1/exams/{$exam->id}", ['anti_cheat_enabled' => true])
            ->assertOk()
            ->assertJsonPath('exam.anti_cheat_enabled', true)
            ->assertJsonPath('exam.anti_cheat_explicit', true);

        $this->assertTrue($exam->fresh()->effectiveAntiCheat());

        // Cleared back to automatic (null) — an ungraded worksheet returns to
        // OFF, so the resource resolves it to false again.
        $this->withHeaders($this->authHeaders($this->teacher, $this->tenant))
            ->putJson("/api/v1/exams/{$exam->id}", ['anti_cheat_enabled' => null])
            ->assertOk()
            ->assertJsonPath('exam.anti_cheat_enabled', false)
            ->assertJsonPath('exam.anti_cheat_explicit', null);
    }
}
