<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Exam;
use App\Services\ExerciseDeliveryService;
use App\Support\ArabicSearch;
use App\Traits\AuthorizesTenantAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * «متابعة التسليمات» — who has delivered an exercise and who has not.
 *
 * Every number is read straight from the database (effective enrolments and
 * real submitted attempts); nothing is inferred or estimated. An eligible
 * student is counted exactly once per exercise even if they hold several
 * enrolment records or re-attempt several times.
 */
class TeacherSubmissionsReportController extends Controller
{
    use AuthorizesTenantAccess;

    public function __construct(private readonly ExerciseDeliveryService $delivery) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'course_id' => 'nullable|uuid',
            'exam_id' => 'nullable|uuid',
            'group_id' => 'nullable|uuid',
            'q' => 'nullable|string|max:120',
            'status' => 'nullable|in:all,submitted,not_submitted',
            'per_page' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1',
        ]);

        $tenantId = $request->current_tenant->id;

        if (empty($validated['exam_id'])) {
            return response()->json([
                'students' => [],
                'summary' => ['eligible' => 0, 'submitted' => 0, 'not_submitted' => 0, 'completion_percent' => 0],
                'exercise' => null,
                'pagination' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 20, 'total' => 0],
            ]);
        }

        $exam = Exam::with(['course:id,title', 'section:id,title'])
            ->where('id', $validated['exam_id'])
            ->where('tenant_id', $tenantId) // tenant isolation
            ->firstOrFail();

        if (! empty($validated['course_id']) && (string) $exam->course_id !== (string) $validated['course_id']) {
            return response()->json(['message' => 'The exercise does not belong to this course.'], 422);
        }

        $groupFilter = $validated['group_id'] ?? null;
        if ($groupFilter !== null && (string) $exam->course_id !== '') {
            // A group filter only ever narrows to a real group of THIS course.
            $belongs = \App\Models\CourseGroup::where('id', $groupFilter)
                ->where('tenant_id', $tenantId)
                ->where('course_id', $exam->course_id)
                ->exists();

            if (! $belongs) {
                return response()->json(['message' => 'The group does not belong to this course.'], 422);
            }
        }

        $report = $this->delivery->reportForExam($exam, $groupFilter);

        $rows = collect($report['rows']);

        // The summary always describes the whole eligible cohort, so a search
        // never hides the real completion rate. Only the visible rows narrow.
        $rows = match ($validated['status'] ?? 'all') {
            'submitted' => $rows->where('submitted', true),
            'not_submitted' => $rows->where('submitted', false),
            default => $rows,
        };

        if (filled($validated['q'] ?? null)) {
            $needle = ArabicSearch::normalize($validated['q']);
            $rows = $rows->filter(
                fn (array $row) => $needle !== '' && str_contains(ArabicSearch::normalize((string) $row['student_name']), $needle)
            );
        }

        $rows = $rows->values();

        $perPage = min(max((int) ($validated['per_page'] ?? 20), 1), 100);
        $lastPage = max(1, (int) ceil($rows->count() / $perPage));
        $page = min(max((int) ($validated['page'] ?? 1), 1), $lastPage);

        return response()->json([
            'exercise' => [
                'id' => $exam->id,
                'title' => $exam->title,
                'is_ungraded' => $exam->isUngraded(),
                'course_id' => $exam->course_id,
                'course_title' => $exam->course?->title,
                'section_id' => $exam->section_id,
                'section_title' => $exam->section?->title,
                'due_at' => $exam->ends_at?->toIso8601String(),
            ],
            'summary' => $report['totals'],
            'students' => $rows->slice(($page - 1) * $perPage, $perPage)->values(),
            'pagination' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $rows->count(),
            ],
        ]);
    }
}
