<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamAnswer;
use App\Models\ExamAttempt;
use App\Models\ExamQuestion;
use App\Models\Question;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Uid\UuidV7;

/**
 * Autosave is a best-effort, repeating write: the client debounces keystrokes,
 * retries after a dropped connection, and may fire once more while the final
 * submit is already in flight. A plain delete-then-insert answered that with a
 * duplicate-key error or a deadlock on the (exam_attempt_id, exam_question_id)
 * unique index — the 2027-01-01 incident where a student finished a worksheet
 * and then could not submit it.
 *
 * These tests pin the replacement contract: writing the same answer set any
 * number of times converges to exactly one row per question, a dropped answer
 * is removed, a timed-out autosave never deletes what was already saved, and a
 * submitted attempt's graded answers can never be overwritten by a late save.
 */
class ExamAutosaveIdempotencyTest extends TenantTestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $student;

    private Exam $exam;

    private ExamQuestion $first;

    private ExamQuestion $second;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->makeTenant();
        $this->attachSubscription($this->tenant);

        $this->student = $this->makeUser();
        $this->attachToTenant($this->student, $this->tenant, 'student');

        $course = Course::create([
            'id' => UuidV7::generate(), 'tenant_id' => $this->tenant->id,
            'title' => 'Calculus', 'slug' => 'calculus-'.UuidV7::generate(), 'is_published' => true,
        ]);
        Enrollment::create([
            'id' => UuidV7::generate(), 'tenant_id' => $this->tenant->id,
            'course_id' => $course->id, 'user_id' => $this->student->id,
            'status' => 'active', 'progress_percent' => 0,
            'enrolled_at' => now(), 'source' => 'manual', 'metadata' => [],
        ]);

        $this->exam = Exam::create([
            'id' => UuidV7::generate(), 'tenant_id' => $this->tenant->id,
            'course_id' => $course->id, 'title' => 'Worksheet',
            'pass_mark_percent' => 50, 'max_attempts' => 3,
            'is_published' => true, 'duration_minutes' => 60, 'metadata' => [],
        ]);

        $this->first = $this->makeQuestion('Q1');
        $this->second = $this->makeQuestion('Q2');
    }

    private function makeQuestion(string $text): ExamQuestion
    {
        $question = Question::create([
            'id' => UuidV7::generate(), 'tenant_id' => $this->tenant->id,
            'question_type' => 'multiple_choice', 'question_text' => $text,
            'points' => 5, 'is_active' => true, 'metadata' => [],
        ]);

        return ExamQuestion::create([
            'id' => UuidV7::generate(), 'tenant_id' => $this->tenant->id,
            'exam_id' => $this->exam->id, 'question_id' => $question->id,
            'sort_order' => 0, 'points_override' => null,
        ]);
    }

    private function startAttempt(): string
    {
        return $this->withHeaders($this->authHeaders($this->student, $this->tenant))
            ->postJson("/api/v1/exams/{$this->exam->id}/attempt")
            ->assertOk()
            ->json('attempt.id');
    }

    /** @param array<int, array<string, mixed>> $answers */
    private function autosave(string $attemptId, array $answers): TestResponse
    {
        return $this->withHeaders($this->authHeaders($this->student, $this->tenant))
            ->postJson("/api/v1/exams/{$this->exam->id}/attempts/{$attemptId}/autosave", [
                'answers' => $answers,
            ]);
    }

    /** @param array<int, array<string, mixed>> $answers */
    private function submit(string $attemptId, array $answers): TestResponse
    {
        return $this->withHeaders($this->authHeaders($this->student, $this->tenant))
            ->postJson("/api/v1/exams/{$this->exam->id}/attempts/{$attemptId}/submit", [
                'answers' => $answers,
            ]);
    }

    private function answer(ExamQuestion $question, mixed $given): array
    {
        return ['exam_question_id' => $question->id, 'given_answer' => $given];
    }

    private function gradedAnswer(ExamQuestion $question, mixed $given): array
    {
        return array_merge($this->answer($question, $given), [
            'question_id' => $question->question_id,
            'time_spent_seconds' => 5,
        ]);
    }

    /** The raw JSON exactly as stored, bypassing the model's array cast. */
    private function rawAnswer(string $attemptId, string $examQuestionId): ?string
    {
        return DB::table('exam_answers')
            ->where('exam_attempt_id', $attemptId)
            ->where('exam_question_id', $examQuestionId)
            ->value('given_answer');
    }

    public function test_repeated_autosave_writes_one_row_per_question(): void
    {
        $attemptId = $this->startAttempt();

        $payload = [
            $this->answer($this->first, ['opt-a']),
            $this->answer($this->second, ['opt-b']),
        ];

        // Simulate a debounced burst plus a retry after a dropped connection.
        for ($i = 0; $i < 5; $i++) {
            $this->autosave($attemptId, $payload)->assertOk()->assertJson(['saved' => true, 'count' => 2]);
        }

        $this->assertSame(2, ExamAnswer::where('exam_attempt_id', $attemptId)->count());
        $this->assertSame(1, ExamAnswer::where('exam_attempt_id', $attemptId)
            ->where('exam_question_id', $this->first->id)->count());
    }

    public function test_autosave_drops_only_answers_removed_from_the_payload(): void
    {
        $attemptId = $this->startAttempt();

        $this->autosave($attemptId, [
            $this->answer($this->first, ['opt-a']),
            $this->answer($this->second, ['opt-b']),
        ])->assertOk();

        // The student clears the second answer: only that row must go.
        $this->autosave($attemptId, [
            $this->answer($this->first, ['opt-a']),
        ])->assertOk()->assertJson(['count' => 1]);

        $this->assertSame(1, ExamAnswer::where('exam_attempt_id', $attemptId)->count());
        $this->assertDatabaseHas('exam_answers', [
            'exam_attempt_id' => $attemptId,
            'exam_question_id' => $this->first->id,
        ]);
    }

    public function test_an_empty_autosave_clears_the_draft(): void
    {
        $attemptId = $this->startAttempt();

        $this->autosave($attemptId, [$this->answer($this->first, ['opt-a'])])->assertOk();
        $this->autosave($attemptId, [])->assertOk()->assertJson(['count' => 0]);

        $this->assertSame(0, ExamAnswer::where('exam_attempt_id', $attemptId)->count());
    }

    public function test_submit_after_autosave_produces_the_graded_set_without_duplicates(): void
    {
        $attemptId = $this->startAttempt();

        $this->autosave($attemptId, [
            $this->answer($this->first, ['opt-a']),
            $this->answer($this->second, ['opt-b']),
        ])->assertOk();

        $this->submit($attemptId, [
            $this->gradedAnswer($this->first, ['opt-a']),
            $this->gradedAnswer($this->second, ['opt-b']),
        ])->assertOk();

        $rows = ExamAnswer::where('exam_attempt_id', $attemptId)->get();
        $this->assertSame(2, $rows->count());
        // Every row is the final, graded one — no leftover autosave drafts.
        $this->assertTrue($rows->every(fn (ExamAnswer $a) => $a->is_correct !== null));
        $this->assertSame('submitted', ExamAttempt::whereKey($attemptId)->value('status'));
    }

    public function test_autosave_is_rejected_once_the_attempt_is_submitted_and_grading_is_untouched(): void
    {
        $attemptId = $this->startAttempt();

        $this->submit($attemptId, [
            $this->gradedAnswer($this->first, ['opt-a']),
        ])->assertOk();

        // A late/duplicate autosave (retry, stale tab) must not touch the
        // graded answers: the attempt is no longer in progress.
        $this->autosave($attemptId, [
            $this->answer($this->first, ['opt-b']),
            $this->answer($this->second, ['opt-b']),
        ])->assertNotFound();

        $this->assertSame(1, ExamAnswer::where('exam_attempt_id', $attemptId)->count());
        $this->assertSame('["opt-a"]', $this->rawAnswer($attemptId, $this->first->id));
    }

    public function test_a_timed_out_autosave_keeps_what_was_already_saved(): void
    {
        $attemptId = $this->startAttempt();

        $this->autosave($attemptId, [
            $this->answer($this->first, ['opt-a']),
        ])->assertOk();

        ExamAttempt::whereKey($attemptId)->update(['started_at' => now()->subMinutes(90)]);

        $this->autosave($attemptId, [
            $this->answer($this->first, ['opt-b']),
        ])->assertStatus(409)->assertJson(['expired' => true]);

        // The refused write must not have wiped the saved answer.
        $this->assertSame(1, ExamAnswer::where('exam_attempt_id', $attemptId)->count());
        $this->assertSame('["opt-a"]', $this->rawAnswer($attemptId, $this->first->id));
    }

    public function test_a_replayed_submit_returns_the_stored_result(): void
    {
        $attemptId = $this->startAttempt();

        $payload = [$this->gradedAnswer($this->first, ['opt-a'])];

        $first = $this->submit($attemptId, $payload);
        $first->assertOk()->assertJsonPath('already_submitted', false);
        $score = $first->json('result.score');
        $submittedAt = (string) ExamAttempt::whereKey($attemptId)->value('submitted_at');

        // The student's connection dropped after the server committed and the
        // client re-sent the submit (or they hit submit again on a reload). The
        // retry must return the same result — never a 404 that reads as failure,
        // never a second grading pass, never a lost answer.
        $retry = $this->submit($attemptId, $payload);
        $retry->assertOk()->assertJsonPath('already_submitted', true);

        $this->assertSame($score, $retry->json('result.score'));
        $this->assertSame($submittedAt, (string) ExamAttempt::whereKey($attemptId)->value('submitted_at'));
        $this->assertSame(1, ExamAttempt::where('exam_id', $this->exam->id)->count());
        $this->assertSame(1, ExamAnswer::where('exam_attempt_id', $attemptId)->count());
    }

    public function test_autosaved_answer_round_trips_on_resume(): void
    {
        $attemptId = $this->startAttempt();

        // A sandboxed interactive worksheet stores a JSON payload, exactly like
        // the incident's `custom_html` worksheet.
        $interactive = '{"done":true,"name":"student","attempt":1,"skills":{"chain":"g"}}';

        $this->autosave($attemptId, [
            $this->answer($this->first, $interactive),
        ])->assertOk();

        $resumed = $this->withHeaders($this->authHeaders($this->student, $this->tenant))
            ->postJson("/api/v1/exams/{$this->exam->id}/attempt");

        $resumed->assertOk();
        $this->assertTrue($resumed->json('resumed'));
        // The stored answer comes back decoded (the frontend expects the object,
        // not a JSON string) so a reconnected student continues where they left.
        $this->assertEquals(
            ['done' => true, 'name' => 'student', 'attempt' => 1, 'skills' => ['chain' => 'g']],
            $resumed->json("saved_answers.{$this->first->id}"),
        );
    }
}
