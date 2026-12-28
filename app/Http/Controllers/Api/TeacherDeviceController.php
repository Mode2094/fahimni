<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Enrollment;
use App\Models\ExamAttempt;
use App\Models\Lesson;
use App\Models\LessonProgress;
use App\Models\StudentAchievement;
use App\Models\StudentDeviceLimit;
use App\Models\StudentPoint;
use App\Models\TenantSetting;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\StudentGamificationService;
use App\Services\StudentSeatService;
use App\Support\ArabicSearch;
use App\Support\AuditLogger;
use App\Support\DevicePolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\UuidV7;

class TeacherDeviceController extends Controller
{
    private function tenantId(Request $request): string
    {
        return $request->current_tenant->id;
    }

    private function ensureTeacher(Request $request): void
    {
        $pivot = $request->user()->tenantPivots()
            ->where('tenant_id', $this->tenantId($request))
            ->first();

        abort_if(! $pivot || ! in_array($pivot->role, ['teacher', 'owner', 'admin'], true), 403, 'Teacher access required.');
    }

    public function policy(Request $request): JsonResponse
    {
        $this->ensureTeacher($request);

        $setting = TenantSetting::firstOrCreate(
            ['tenant_id' => $this->tenantId($request)],
            ['id' => UuidV7::generate(), 'tenant_id' => $this->tenantId($request)]
        );
        $metadata = $setting->metadata ?? [];

        return response()->json([
            'policy' => [
                'enabled' => (bool) ($metadata['device_policy_enabled'] ?? true),
                'max_devices' => max(1, (int) ($metadata['device_policy_max_devices'] ?? 1)),
            ],
        ]);
    }

    public function updatePolicy(Request $request): JsonResponse
    {
        $this->ensureTeacher($request);

        $validated = $request->validate([
            'enabled' => 'required|boolean',
            'max_devices' => 'required|integer|min:1|max:20',
        ]);

        $setting = TenantSetting::firstOrCreate(
            ['tenant_id' => $this->tenantId($request)],
            ['id' => UuidV7::generate(), 'tenant_id' => $this->tenantId($request)]
        );

        $metadata = $setting->metadata ?? [];
        $metadata['device_policy_enabled'] = $validated['enabled'];
        $metadata['device_policy_max_devices'] = $validated['max_devices'];

        $setting->update(['metadata' => $metadata]);

        return response()->json([
            'message' => 'Device policy updated.',
            'policy' => ['enabled' => $validated['enabled'], 'max_devices' => $validated['max_devices']],
        ]);
    }

    public function students(Request $request): JsonResponse
    {
        $this->ensureTeacher($request);

        $tenantId = $this->tenantId($request);

        $validated = $request->validate([
            'q' => 'nullable|string|max:120',
            'course_id' => 'nullable|uuid',
            'per_page' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1',
        ]);

        // The full tenant roster is the base; search and course filters are
        // applied in SQL so they keep working however large the roster grows.
        $base = User::whereIn('id', Enrollment::where('tenant_id', $tenantId)->pluck('user_id'));

        if (filled($validated['q'] ?? null)) {
            ArabicSearch::applyTo($base, 'name', $validated['q']);
        }

        if (filled($validated['course_id'] ?? null)) {
            $base->whereIn('id', Enrollment::where('tenant_id', $tenantId)
                ->where('course_id', $validated['course_id'])
                ->pluck('user_id'));
        }

        $students = (clone $base)
            ->orderBy('name')
            ->paginate(min(max((int) ($validated['per_page'] ?? 25), 1), 100));

        $userIds = collect($students->items())->pluck('id')->values();

        $limits = StudentDeviceLimit::where('tenant_id', $tenantId)->whereIn('student_id', $userIds)->get()->keyBy('student_id');
        $deviceCounts = UserDevice::where('tenant_id', $tenantId)
            ->whereIn('user_id', $userIds)
            ->selectRaw('user_id, count(*) as total')
            ->groupBy('user_id')
            ->pluck('total', 'user_id');

        $enrollmentCounts = Enrollment::where('tenant_id', $tenantId)
            ->whereIn('user_id', $userIds)
            ->selectRaw('user_id, count(*) as total')
            ->groupBy('user_id')
            ->pluck('total', 'user_id');

        // The courses each student is enrolled in, so the teacher list can be
        // filtered by course without opening every profile.
        $enrollmentsByUser = Enrollment::with('course:id,title')
            ->where('tenant_id', $tenantId)
            ->whereIn('user_id', $userIds)
            ->get()
            ->groupBy('user_id');

        // Ungraded exercises carry no grade at all, so they must never distort
        // a student's average or pass count — only real graded attempts count.
        $attemptStats = ExamAttempt::where('tenant_id', $tenantId)
            ->whereIn('user_id', $userIds)
            ->whereHas('exam', fn ($q) => $q->graded())
            ->selectRaw('user_id, count(*) as attempts, avg(percentage) as avg_percentage, sum(case when passed then 1 else 0 end) as passed')
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        $defaultMax = DevicePolicy::maxDevices($tenantId);

        $points = StudentPoint::where('tenant_id', $tenantId)
            ->whereIn('user_id', $userIds)
            ->selectRaw('user_id, SUM(points) as total')
            ->groupBy('user_id')
            ->pluck('total', 'user_id');

        $achievementCounts = StudentAchievement::where('tenant_id', $tenantId)
            ->whereIn('user_id', $userIds)
            ->selectRaw('user_id, count(*) as total')
            ->groupBy('user_id')
            ->pluck('total', 'user_id');

        // Tenant-wide totals for the header cards — the whole roster, so a
        // search or a page change never distorts them. Only real graded
        // attempts count towards «اختبارات ناجحة»; ungraded exercises never do.
        $stats = [
            'students' => Enrollment::where('tenant_id', $tenantId)->distinct()->count('user_id'),
            'points' => (int) StudentPoint::where('tenant_id', $tenantId)->sum('points'),
            'achievements' => StudentAchievement::where('tenant_id', $tenantId)->count(),
            'exams_passed' => (int) ExamAttempt::where('tenant_id', $tenantId)
                ->whereHas('exam', fn ($q) => $q->graded())
                ->where('passed', true)
                ->count(),
        ];

        return response()->json([
            'stats' => $stats,
            'students' => collect($students->items())->map(fn (User $s) => [
                'id' => $s->id,
                'name' => $s->name,
                'email' => $s->email,
                'avatar_url' => $s->avatar_url,
                'joined_at' => $s->created_at?->toIso8601String(),
                'last_login_at' => $s->last_login_at?->toIso8601String(),
                'courses_count' => (int) ($enrollmentCounts[$s->id] ?? 0),
                'courses' => ($enrollmentsByUser[$s->id] ?? collect())
                    ->map(fn (Enrollment $e) => ['id' => $e->course_id, 'title' => $e->course?->title])
                    ->filter(fn ($c) => (bool) $c['title'])
                    ->unique('id')
                    ->values(),
                'attempts_count' => (int) ($attemptStats[$s->id]->attempts ?? 0),
                'avg_percentage' => round((float) ($attemptStats[$s->id]->avg_percentage ?? 0), 1),
                'passed_count' => (int) ($attemptStats[$s->id]->passed ?? 0),
                'points' => (int) ($points[$s->id] ?? 0),
                'achievements_count' => (int) ($achievementCounts[$s->id] ?? 0),
                'devices_count' => (int) ($deviceCounts[$s->id] ?? 0),
                'max_devices' => $limits->has($s->id) ? $limits[$s->id]->max_devices : $defaultMax,
                'override' => $limits->has($s->id),
            ]),
            'pagination' => [
                'current_page' => $students->currentPage(),
                'last_page' => $students->lastPage(),
                'per_page' => $students->perPage(),
                'total' => $students->total(),
            ],
        ]);
    }

    public function showStudent(Request $request, string $studentId): JsonResponse
    {
        $this->ensureTeacher($request);

        $tenantId = $this->tenantId($request);
        $student = User::whereIn('id', Enrollment::where('tenant_id', $tenantId)->pluck('user_id'))
            ->findOrFail($studentId);

        $enrollments = Enrollment::with(['course'])
            ->where('tenant_id', $tenantId)
            ->where('user_id', $student->id)
            ->get();

        $attempts = ExamAttempt::with(['exam'])
            ->where('tenant_id', $tenantId)
            ->where('user_id', $student->id)
            ->orderByDesc('submitted_at')
            ->get();

        $limit = StudentDeviceLimit::where('tenant_id', $tenantId)->where('student_id', $student->id)->first();
        $devices = UserDevice::where('tenant_id', $tenantId)
            ->where('user_id', $student->id)
            ->orderByDesc('last_seen_at')
            ->get();

        $gamification = app(StudentGamificationService::class);
        $achievements = $gamification->achievementsList($student, $tenantId);

        return response()->json([
            'student' => [
                'id' => $student->id,
                'name' => $student->name,
                'email' => $student->email,
                'avatar_url' => $student->avatar_url,
                'joined_at' => $student->created_at?->toIso8601String(),
                'last_login_at' => $student->last_login_at?->toIso8601String(),
                'stats' => [
                    'points' => $gamification->totalPoints($student, $tenantId),
                    'rank' => $gamification->rankOf($student, $tenantId),
                    'achievements' => $achievements,
                    'unlocked_count' => collect($achievements)->where('unlocked', true)->count(),
                ],
                'points_history' => $gamification->pointsHistory($student, $tenantId, 20),
                'activity' => $gamification->activityFeed($student, $tenantId, 20),
                'enrollments' => $enrollments->map(fn ($e) => [
                    'id' => $e->id,
                    'course_id' => $e->course_id,
                    'course_title' => $e->course?->title,
                    'status' => $e->status,
                    'progress_percent' => (float) $e->progress_percent,
                    'enrolled_at' => $e->enrolled_at?->toIso8601String(),
                    'completed_at' => $e->completed_at?->toIso8601String(),
                    'source' => $e->source,
                ]),
                'attempts' => $attempts->map(fn ($a) => [
                    'id' => $a->id,
                    'exam_title' => $a->exam?->title,
                    'score' => (float) $a->score,
                    'total_points' => (float) $a->total_points,
                    'percentage' => (float) $a->percentage,
                    'passed' => (bool) $a->passed,
                    'submitted_at' => $a->submitted_at?->toIso8601String(),
                ]),
                'devices' => $devices->map(fn ($d) => [
                    'id' => $d->id,
                    'device_id' => $d->device_id,
                    'device_name' => $d->device_name,
                    // IP addresses of students are sensitive: mask the last
                    // octet so staff see origin ranges, not exact addresses.
                    'ip_address' => $this->maskIp($d->ip_address),
                    'last_seen_at' => $d->last_seen_at?->toIso8601String(),
                ]),
                'max_devices' => $limit?->max_devices ?? DevicePolicy::maxDevices($tenantId),
                'override' => (bool) $limit,
            ],
        ]);
    }

    public function setStudentLimit(Request $request, string $studentId): JsonResponse
    {
        $this->ensureTeacher($request);

        $tenantId = $this->tenantId($request);
        $student = User::whereIn('id', Enrollment::where('tenant_id', $tenantId)->pluck('user_id'))
            ->findOrFail($studentId);

        $validated = $request->validate([
            'max_devices' => 'required|integer|min:1|max:20',
            'notes' => 'nullable|string|max:500',
        ]);

        StudentDeviceLimit::updateOrCreate(
            ['tenant_id' => $tenantId, 'student_id' => $student->id],
            ['max_devices' => $validated['max_devices'], 'notes' => $validated['notes'] ?? null]
        );

        return response()->json(['message' => 'Student device limit updated.']);
    }

    public function removeStudentLimit(Request $request, string $studentId): JsonResponse
    {
        $this->ensureTeacher($request);

        $tenantId = $this->tenantId($request);

        StudentDeviceLimit::where('tenant_id', $tenantId)
            ->where('student_id', $studentId)
            ->delete();

        return response()->json(['message' => 'Student limit removed — using platform default.']);
    }

    /**
     * حذف حساب طالب من هذه المنصة (حذف ناعم قابل للاستعادة).
     *
     * A teacher who sees a duplicated or stray student account (a student who
     * re-registered with a new code) can remove it here. The account is
     * soft-deleted — rows, results and history are preserved for audit — and
     * its enrollments in THIS workspace are archived so the plan seat is
     * released. It never touches an account that also belongs to another
     * workspace, and never a staff or super-admin account.
     */
    public function destroyStudent(Request $request, string $studentId): JsonResponse
    {
        $this->ensureTeacher($request);

        $tenantId = $this->tenantId($request);

        $student = User::whereHas('tenantPivots', fn ($q) => $q
                ->withoutGlobalScope('tenant')
                ->where('tenant_id', $tenantId)
                ->where('role', 'student'))
            ->findOrFail($studentId);

        if ((string) $request->user()->id === (string) $student->id || $student->is_super_admin) {
            return response()->json(['message' => 'You cannot delete this account.'], 422);
        }

        // An account shared with another workspace is not ours to delete:
        // removing it here would lock the student out elsewhere.
        $otherMemberships = TenantUser::withoutGlobalScope('tenant')
            ->where('user_id', $student->id)
            ->where('tenant_id', '!=', $tenantId)
            ->where('status', 'active')
            ->count();

        if ($otherMemberships > 0) {
            return response()->json([
                'message' => 'This account also belongs to another workspace and cannot be deleted from here.',
            ], 422);
        }

        // Release the seat this account held here. Enrollments are archived
        // (never hard-deleted), so progress and results stay for audit.
        Enrollment::where('tenant_id', $tenantId)
            ->where('user_id', $student->id)
            ->whereIn('status', Enrollment::EFFECTIVE_STATUSES)
            ->update(['status' => 'archived', 'archived_at' => now()]);

        StudentDeviceLimit::where('tenant_id', $tenantId)->where('student_id', $student->id)->delete();
        UserDevice::where('tenant_id', $tenantId)->where('user_id', $student->id)->delete();

        $student->increment('auth_version');
        $student->tokens()->delete();
        $student->delete(); // soft delete — the row is kept for audits

        app(StudentSeatService::class)->flushUsageCache($tenantId);

        AuditLogger::log($request, 'teacher.student_deleted', 'user', $student->id, [
            'email' => $student->email,
            'tenant_id' => $tenantId,
        ]);

        return response()->json(['message' => 'Student deleted.']);
    }

    public function resetDevices(Request $request, string $studentId): JsonResponse
    {
        $this->ensureTeacher($request);

        $tenantId = $this->tenantId($request);
        $student = User::whereIn('id', Enrollment::where('tenant_id', $tenantId)->pluck('user_id'))
            ->findOrFail($studentId);

        $removedIds = UserDevice::where('tenant_id', $tenantId)
            ->where('user_id', $student->id)
            ->pluck('device_id')
            ->all();

        $deleted = UserDevice::where('tenant_id', $tenantId)
            ->where('user_id', $student->id)
            ->delete();

        // A reset is only real if the removed devices cannot silently take the
        // slot back. Any still-open session on a removed device (a stale tab, a
        // video request) would otherwise re-register it on its very next call
        // and re-consume the released slot — the exact "reset did not work"
        // loop teachers hit. Revoking the sessions forces a fresh sign-in, so
        // the released slot stays released and the student can log in from the
        // device they actually want to use.
        $this->revokeSessions($student, $removedIds);

        AuditLogger::log($request, 'teacher.devices_reset', 'user', $student->id, [
            'tenant_id' => $tenantId,
            'deleted' => $deleted,
        ]);

        return response()->json([
            'message' => "Devices reset for {$student->name}. They can now log in from a new device.",
            'deleted' => $deleted,
        ]);
    }

    /**
     * إزالة جهاز واحد مُحدَّد بمعرّفه.
     *
     * Removing one registered device (a lost phone, a shared/unauthorized
     * browser) frees its slot and revokes the session bound to it. Web sessions
     * cannot be targeted one-by-one, so the student is asked to sign in again
     * everywhere — which also guarantees the removed device cannot re-register
     * silently and take the slot back.
     */
    public function removeDevice(Request $request, string $studentId, string $deviceId): JsonResponse
    {
        $this->ensureTeacher($request);

        $tenantId = $this->tenantId($request);
        $student = User::whereIn('id', Enrollment::where('tenant_id', $tenantId)->pluck('user_id'))
            ->findOrFail($studentId);

        $device = UserDevice::where('tenant_id', $tenantId)
            ->where('user_id', $student->id)
            ->where('id', $deviceId)
            ->first();

        if (! $device) {
            return response()->json(['message' => 'Device not found.'], 404);
        }

        $removedDeviceId = $device->device_id;
        $device->delete();

        $this->revokeSessions($student, [$removedDeviceId]);

        AuditLogger::log($request, 'teacher.device_removed', 'user', $student->id, [
            'tenant_id' => $tenantId,
            'device_id' => $removedDeviceId,
        ]);

        return response()->json([
            'message' => 'Device removed. The student must sign in again from that device.',
            'deleted' => 1,
        ]);
    }

    /**
     * End the sessions that could still occupy the slots we just released.
     *
     * Bumping `auth_version` invalidates every first-party web (cookie) session
     * on the next request (see EnsureAccountActive); deleting the student's
     * Sanctum tokens invalidates every mobile/token session. Both are needed so
     * a removed device cannot re-register itself through a protected endpoint
     * (e.g. video playback) without an explicit re-login.
     *
     * @param  array<int, string>  $removedDeviceIds
     */
    private function revokeSessions(User $student, array $removedDeviceIds = []): void
    {
        $student->increment('auth_version');

        $tokens = $student->tokens();
        if ($removedDeviceIds !== []) {
            // Prefer precision: only the tokens bound to the devices we removed.
            // (Web sessions are still covered by the auth_version bump above.)
            $tokens->whereIn('device_id', $removedDeviceIds);
        }
        $tokens->delete();
    }

    /**
     * إعادة تعيين أجهزة كل طلاب المنصة دفعة واحدة.
     *
     * A term change or a device audit often needs everyone re-approved at once.
     * One query removes every registered device of this tenant's students,
     * scoped strictly to this tenant. Separate from any limit change and from
     * per-student overrides. It also revokes the affected students' sessions so
     * a still-open tab cannot silently re-register a removed device and take the
     * slot back.
     */
    public function resetAllDevices(Request $request): JsonResponse
    {
        $this->ensureTeacher($request);

        $tenantId = $this->tenantId($request);

        $studentIds = Enrollment::where('tenant_id', $tenantId)
            ->pluck('user_id')
            ->unique()
            ->values();

        $deleted = UserDevice::where('tenant_id', $tenantId)
            ->whereIn('user_id', $studentIds)
            ->delete();

        // Release the slots for real: end the sessions of every affected
        // student so none of them can re-register a removed device without a
        // fresh sign-in. One bulk bump + one bulk token delete (no per-student
        // round trips).
        if ($studentIds->isNotEmpty()) {
            User::whereIn('id', $studentIds)->increment('auth_version');

            DB::table('personal_access_tokens')
                ->where('tokenable_type', (new User)->getMorphClass())
                ->whereIn('tokenable_id', $studentIds)
                ->delete();
        }

        AuditLogger::log($request, 'teacher.devices_reset_all', null, null, [
            'tenant_id' => $tenantId,
            'deleted' => $deleted,
            'students' => $studentIds->count(),
        ]);

        return response()->json([
            'message' => 'Devices reset for all students. They can now log in from a new device.',
            'deleted' => $deleted,
            'students' => $studentIds->count(),
        ]);
    }

    /**
     * إعادة تعيين تجاوزات الأجهزة الفردية لكل الطلاب دفعة واحدة.
     *
     * Clears every per-student device *override*, so every student falls back to
     * the tenant default limit. This is a policy reset only: it never unbinds a
     * device and never forces a sign-out — keep it distinct from the device
     * reset above and from the default-limit control.
     */
    public function resetAllLimits(Request $request): JsonResponse
    {
        $this->ensureTeacher($request);

        $tenantId = $this->tenantId($request);

        $removed = StudentDeviceLimit::where('tenant_id', $tenantId)->delete();

        return response()->json([
            'message' => "All individual device grants were removed — every student now uses the default ($removed removed).",
            'removed' => $removed,
            'default_max_devices' => DevicePolicy::maxDevices($tenantId),
        ]);
    }

    public function studentActivity(Request $request, string $studentId): JsonResponse
    {
        $this->ensureTeacher($request);

        $tenantId = $this->tenantId($request);
        $student = User::whereIn('id', Enrollment::where('tenant_id', $tenantId)->pluck('user_id'))
            ->findOrFail($studentId);

        return response()->json([
            'activity' => app(StudentGamificationService::class)->activityFeed($student, $tenantId, 100),
        ]);
    }

    /**
     * تقرير مشاهدة الفيديو لكل طالب: كل درس فيديو منشور في كورساته مع ما شاهده
     * فعلاً — يفسّر للطالب المعلم سبب بقاء التقدّم عند صفر ومتى يلزم تدخّل.
     *
     * Per-video watch report for one student: every published video lesson in the
     * courses they are enrolled in, its duration, how much they genuinely
     * watched, completion state and coverage. Read-only; scoped to this tenant's
     * own students.
     */
    public function videoProgress(Request $request, string $studentId): JsonResponse
    {
        $this->ensureTeacher($request);

        $tenantId = $this->tenantId($request);
        $student = User::whereIn('id', Enrollment::where('tenant_id', $tenantId)->pluck('user_id'))
            ->findOrFail($studentId);

        $enrollments = Enrollment::with('course:id,title')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $student->id)
            ->get();

        $courseIds = $enrollments->pluck('course_id')->all();

        $videoLessons = Lesson::withoutTenant()
            ->where('lesson_type', 'video')
            ->where('is_published', true)
            ->whereHas('section', fn ($q) => $q->whereIn('course_id', $courseIds))
            ->with('section:id,course_id')
            ->orderBy('sort_order')
            ->get();

        $progress = LessonProgress::withoutTenant()
            ->whereIn('enrollment_id', $enrollments->pluck('id')->all())
            ->whereIn('lesson_id', $videoLessons->pluck('id')->all())
            ->get()
            ->keyBy('lesson_id');

        $totalWatch = 0;
        $completedCount = 0;

        $courses = $enrollments->map(function (Enrollment $enrollment) use ($videoLessons, $progress, &$totalWatch, &$completedCount) {
            $lessons = $videoLessons
                ->filter(fn (Lesson $l) => $l->section?->course_id === $enrollment->course_id)
                ->map(function (Lesson $lesson) use ($progress, &$totalWatch, &$completedCount) {
                    $row = $progress->get($lesson->id);
                    $watch = (int) ($row->watch_time_seconds ?? 0);
                    $durationSeconds = (int) $lesson->duration_minutes * 60;

                    $totalWatch += $watch;
                    if ($row?->status === 'completed') {
                        $completedCount++;
                    }

                    return [
                        'lesson_id' => $lesson->id,
                        'lesson_title' => $lesson->title,
                        'duration_minutes' => (int) $lesson->duration_minutes,
                        'watch_time_seconds' => $watch,
                        'coverage_percent' => $durationSeconds > 0
                            ? min(100, (int) round($watch / $durationSeconds * 100))
                            : ($row?->status === 'completed' ? 100 : 0),
                        'status' => $row?->status ?? 'not_started',
                        'completed_at' => $row?->completed_at?->toIso8601String(),
                    ];
                })
                ->values();

            return [
                'enrollment_id' => $enrollment->id,
                'course_id' => $enrollment->course_id,
                'course_title' => $enrollment->course?->title,
                'progress_percent' => (float) $enrollment->progress_percent,
                'lessons' => $lessons,
            ];
        })->values();

        return response()->json([
            'student' => ['id' => $student->id, 'name' => $student->name],
            'summary' => [
                'videos_total' => $videoLessons->count(),
                'videos_completed' => $completedCount,
                'watch_seconds_total' => $totalWatch,
            ],
            'courses' => $courses,
        ]);
    }

    private function maskIp(?string $ip): ?string
    {
        if (! $ip) {
            return null;
        }

        if (str_contains($ip, ':')) {
            // IPv6: keep the first 4 hextets.
            $parts = explode(':', $ip);

            return implode(':', array_slice($parts, 0, 4)).'::/64';
        }

        $parts = explode('.', $ip);

        if (count($parts) !== 4) {
            return 'x.x.x.x';
        }

        $parts[3] = 'x';

        return implode('.', $parts);
    }
}
