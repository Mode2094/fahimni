<?php

namespace App\Services;

use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The single authority on which exercises a student can actually see and
 * whether they delivered them.
 *
 * The rules mirror every other student surface (the exam hall, the lesson
 * player): an exercise counts only when it is published, its course is
 * published, its section (when it has one) is published, its availability
 * window is open, and the student is an effective member of the course and of
 * any restricting group. An unpublished or otherwise inaccessible exercise is
 * never listed as «لم يسلّم» — that would be a false accusation.
 *
 * Used by the student profile («سلّم» / «لم يسلّم») and by the teacher's
 * «متابعة التسليمات» report, so the two can never disagree.
 */
class ExerciseDeliveryService
{
    /** Attempt states that mean the student actually handed the work in. */
    private const DELIVERED_STATES = ['submitted', 'completed'];

    /**
     * Every exercise the student can currently see, split into delivered and
     * not delivered. Each entry carries the course/section and, for a
     * delivered one, the real submission moment and the attempt to open.
     *
     * @return array{delivered: list<array<string, mixed>>, not_delivered: list<array<string, mixed>>}
     */
    public function forStudent(User $user, string $tenantId): array
    {
        $exams = $this->accessibleExamsQuery($user->id, $tenantId)
            ->with(['course:id,title', 'section:id,title'])
            ->orderBy('course_id')
            ->orderBy('sort_order')
            ->orderBy('created_at')
            ->get();

        if ($exams->isEmpty()) {
            return ['delivered' => [], 'not_delivered' => []];
        }

        // Newest real submission per exercise decides the timestamp and the
        // attempt the student can open to re-read their answers.
        $attempts = ExamAttempt::withoutTenant()
            ->where('tenant_id', $tenantId)
            ->where('user_id', $user->id)
            ->whereIn('exam_id', $exams->pluck('id'))
            ->whereIn('status', self::DELIVERED_STATES)
            ->orderByDesc('submitted_at')
            ->get()
            ->groupBy('exam_id');

        $delivered = [];
        $notDelivered = [];

        foreach ($exams as $exam) {
            $isUngraded = $exam->isUngraded();
            $base = [
                'exam_id' => $exam->id,
                'title' => $exam->title,
                'course_id' => $exam->course_id,
                'course_title' => $exam->course?->title,
                'section_id' => $exam->section_id,
                'section_title' => $exam->section?->title,
                'is_ungraded' => $isUngraded,
                'available_until' => $exam->ends_at?->toIso8601String(),
            ];

            $attempt = $attempts->get($exam->id)?->first();

            if ($attempt) {
                $delivered[] = $base + [
                    // The neutral confirmation every ungraded surface shows.
                    'status' => 'delivered',
                    'submitted_at' => $attempt->submitted_at?->toIso8601String(),
                    'attempt_id' => $attempt->id,
                ];

                continue;
            }

            $notDelivered[] = $base + [
                'status' => 'not_delivered',
                'due_at' => $exam->ends_at?->toIso8601String(),
            ];
        }

        // Newest delivery first; the missing list keeps a stable course order.
        usort($delivered, fn ($a, $b) => strcmp((string) $b['submitted_at'], (string) $a['submitted_at']));

        return ['delivered' => $delivered, 'not_delivered' => $notDelivered];
    }

    /**
     * Eligible students + their real submission state for one exercise.
     *
     * @return array{rows: list<array<string,mixed>>, totals: array<string,int|float>, eligible: Collection<int,string>}
     */
    public function reportForExam(Exam $exam, ?string $groupId = null): array
    {
        // One row per eligible student: enrolments are de-duplicated so a
        // student with two enrolment records is still counted once.
        $eligible = $this->eligibleStudentIds($exam, $groupId);

        $attempts = $eligible->isEmpty()
            ? collect()
            : ExamAttempt::withoutTenant()
                ->where('tenant_id', $exam->tenant_id)
                ->where('exam_id', $exam->id)
                ->whereIn('user_id', $eligible->all())
                ->whereIn('status', self::DELIVERED_STATES)
                ->orderByDesc('submitted_at')
                ->get()
                ->groupBy('user_id')
                ->map(fn (Collection $rows) => $rows->first());

        $students = User::query()
            ->whereIn('id', $eligible->all())
            ->get(['id', 'name'])
            ->keyBy('id');

        $rows = [];
        foreach ($eligible as $studentId) {
            $student = $students->get($studentId);
            $attempt = $attempts->get($studentId);

            $rows[] = [
                'student_id' => $studentId,
                'student_name' => $student?->name,
                'submitted' => $attempt !== null,
                'submitted_at' => $attempt?->submitted_at?->toIso8601String(),
                'attempt_id' => $attempt?->id,
            ];
        }

        // Newest submission first, then the students who still owe the work.
        usort($rows, function ($a, $b) {
            if ($a['submitted'] !== $b['submitted']) {
                return $a['submitted'] ? -1 : 1;
            }

            return strcasecmp((string) $a['student_name'], (string) $b['student_name']);
        });

        $submitted = count(array_filter($rows, fn ($r) => $r['submitted']));
        $total = count($rows);

        return [
            'rows' => $rows,
            'eligible' => $eligible,
            'totals' => [
                'eligible' => $total,
                'submitted' => $submitted,
                'not_submitted' => $total - $submitted,
                'completion_percent' => $total > 0 ? round(($submitted / $total) * 100, 1) : 0.0,
            ],
        ];
    }

    /** Student ids genuinely entitled to attempt this exercise. */
    public function eligibleStudentIds(Exam $exam, ?string $groupId = null): Collection
    {
        $enrolled = Enrollment::withoutTenant()
            ->where('tenant_id', $exam->tenant_id)
            ->where('course_id', $exam->course_id)
            // The same single predicate every seat count uses.
            ->effective()
            ->pluck('user_id')
            ->unique()
            ->values();

        // An exercise shared to specific groups is only owed by members of
        // those groups — everyone else was never eligible in the first place.
        $restrictingGroups = DB::table('course_group_exam')
            ->where('exam_id', $exam->id)
            ->pluck('course_group_id');

        if ($restrictingGroups->isNotEmpty()) {
            $members = DB::table('course_group_members')
                ->whereIn('course_group_id', $restrictingGroups->all())
                ->pluck('user_id')
                ->unique();

            $enrolled = $enrolled->intersect($members)->values();
        }

        if ($groupId !== null) {
            $groupMembers = DB::table('course_group_members')
                ->where('course_group_id', $groupId)
                ->pluck('user_id')
                ->unique();

            $enrolled = $enrolled->intersect($groupMembers)->values();
        }

        return $enrolled;
    }

    /** The shared accessibility query for a student's visible exercises. */
    private function accessibleExamsQuery(string $userId, string $tenantId)
    {
        return Exam::byTenant($tenantId)
            ->where('is_published', true)
            ->visibleToStudent($userId)
            ->whereHas('course', function ($q) use ($userId) {
                $q->where('is_published', true)
                    ->whereHas('enrollments', fn ($e) => $e
                        ->where('user_id', $userId)
                        ->effective()
                        ->where(fn ($x) => $x->whereNull('expires_at')->orWhere('expires_at', '>', now())));
            })
            // A lesson-delivered exercise must live in a published lesson; a
            // standalone one only needs its section to be published.
            ->where(function ($q) {
                $q->where(fn ($x) => $x->whereNull('section_id')
                    ->orWhereHas('section', fn ($s) => $s->where('is_published', true)));
            })
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }
}
