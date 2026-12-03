<?php

namespace App\Services;

use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\LibraryFile;
use App\Models\User;
use App\Support\TokenSigner;
use Illuminate\Support\Facades\URL;

class FileProtectionService
{
    public const DEFAULT_TTL = 900; // 15 minutes

    /** Extensions the platform is willing to render inside the app. */
    public const PREVIEWABLE_EXTENSIONS = ['pdf', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'];

    /**
     * Whether a file may be shown inside the in-app viewer.
     * Deliberately narrow: only formats a browser can render natively.
     */
    public function isPreviewable(string $extension): bool
    {
        return in_array(strtolower($extension), self::PREVIEWABLE_EXTENSIONS, true);
    }

    /**
     * Short-lived, HMAC-signed file URL bound to a specific user + lesson.
     * Useless after expiry and cannot be replayed by another user.
     *
     * `$mode` is an explicit hint for the media endpoint: `inline` for the
     * in-app viewer, `attachment` for a real download. It is re-validated
     * server-side against the lesson's access rules and the teacher's policy,
     * so a hand-edited mode can never bypass either.
     */
    public function fileUrl(Lesson $lesson, User $user, int $ttl = self::DEFAULT_TTL, string $mode = 'inline'): string
    {
        return URL::to('/api/v1/lessons/'.$lesson->id.'/file?mode='.$mode.'&token='.$this->sign($lesson->id, $user->id, $ttl));
    }

    public function sign(string $lessonId, string $userId, int $ttl = self::DEFAULT_TTL): string
    {
        $payload = [
            'l' => $lessonId,
            'u' => $userId,
            'exp' => time() + $ttl,
            'n' => bin2hex(random_bytes(8)),
        ];

        $encoded = TokenSigner::base64UrlEncode(json_encode($payload));

        return $encoded.'.'.TokenSigner::sign($encoded);
    }

    /**
     * Verify a signed token and return the bound user, or null.
     */
    public function resolveUserFromToken(string $token, Lesson $lesson): ?User
    {
        $parts = explode('.', $token);

        if (count($parts) !== 2) {
            return null;
        }

        [$encoded, $signature] = $parts;

        if (! TokenSigner::matches($encoded, $signature)) {
            return null;
        }

        $decoded = json_decode(TokenSigner::base64UrlDecode($encoded), true);

        if (! is_array($decoded)) {
            return null;
        }

        if (($decoded['l'] ?? null) !== $lesson->id) {
            return null;
        }

        if (($decoded['exp'] ?? 0) < time()) {
            return null;
        }

        return User::find($decoded['u']);
    }

    /**
     * Access rule: super admin, tenant staff, enrolled student, or free-preview lesson.
     * Drip content uses the same unlock rules as every other content path.
     */
    public function canAccess(Lesson $lesson, ?User $user): bool
    {
        if (! $user) {
            return false;
        }

        if ($user->is_active === false) {
            return false;
        }

        if ($user->is_super_admin) {
            return true;
        }

        $isTenantStaff = $user->tenants()
            ->where('tenant_id', $lesson->tenant_id)
            ->wherePivotIn('role', ['teacher', 'owner', 'admin'])
            ->wherePivot('status', 'active')
            ->exists();

        if ($isTenantStaff) {
            return true;
        }

        $course = $lesson->section?->course;

        if (! $course) {
            return false;
        }

        // Course-group restriction: a lesson shared to specific groups is only
        // downloadable by members of one of those groups.
        if (! app(CourseAccessService::class)->lessonVisibleToUser($lesson, $user)) {
            return false;
        }

        $enrollment = Enrollment::where('course_id', $course->id)
            ->where('user_id', $user->id)
            ->effective()
            ->first();

        if (! $enrollment) {
            return false;
        }

        // Drip, prerequisites and expiry enforcement shared with videos,
        // text content and the progress controller.
        return app(CourseAccessService::class)->lessonUnlocked($enrollment, $lesson);
    }

    /**
     * Short-lived, HMAC-signed URL for a library file, bound to a user + file.
     * Same guarantees as lesson files: useless after expiry, not replayable by
     * another user. `$mode` is a hint re-validated by the serving endpoint.
     */
    public function libraryFileUrl(LibraryFile $file, User $user, int $ttl = self::DEFAULT_TTL, string $mode = 'inline'): string
    {
        return URL::to('/api/v1/library/files/'.$file->id.'/file?mode='.$mode.'&token='.$this->signLibrary($file->id, $user->id, $ttl));
    }

    public function signLibrary(string $fileId, string $userId, int $ttl = self::DEFAULT_TTL): string
    {
        $payload = [
            'f' => $fileId,
            'u' => $userId,
            'exp' => time() + $ttl,
            'n' => bin2hex(random_bytes(8)),
        ];

        $encoded = TokenSigner::base64UrlEncode(json_encode($payload));

        return $encoded.'.'.TokenSigner::sign($encoded);
    }

    /**
     * Verify a library token and return the bound user, or null.
     */
    public function resolveUserFromLibraryToken(string $token, LibraryFile $file): ?User
    {
        $parts = explode('.', $token);

        if (count($parts) !== 2) {
            return null;
        }

        [$encoded, $signature] = $parts;

        if (! TokenSigner::matches($encoded, $signature)) {
            return null;
        }

        $decoded = json_decode(TokenSigner::base64UrlDecode($encoded), true);

        if (! is_array($decoded)) {
            return null;
        }

        if (($decoded['f'] ?? null) !== $file->id) {
            return null;
        }

        if (($decoded['exp'] ?? 0) < time()) {
            return null;
        }

        return User::find($decoded['u']);
    }

    /**
     * Who may open a library file:
     *   - super admin / tenant staff → yes;
     *   - a student → only when the file is shared with a course they are
     *     actively enrolled in, or with a group they belong to (and are still
     *     enrolled in that group's course);
     *   - a student → also when the file has NO explicit share but is attached
     *     to a lesson they may open (same audience as the lesson's own files).
     *
     * Explicit shares stay authoritative: attaching a group-scoped document to
     * a lesson never widens it to the whole course. A file shared with nobody
     * and attached to no lesson is staff-only — never implicitly public.
     */
    public function canAccessLibraryFile(LibraryFile $file, ?User $user): bool
    {
        if (! $user || $user->is_active === false) {
            return false;
        }

        if ($user->is_super_admin) {
            return true;
        }

        $isTenantStaff = $user->tenants()
            ->where('tenant_id', $file->tenant_id)
            ->wherePivotIn('role', ['teacher', 'owner', 'admin'])
            ->wherePivot('status', 'active')
            ->exists();

        if ($isTenantStaff) {
            return true;
        }

        $courseIds = $file->courses()->pluck('courses.id');
        $groups = $file->groups()->get(['course_groups.id', 'course_groups.course_id']);

        // Explicit shares are authoritative: a file shared with particular
        // courses or groups is readable only through those grants.
        if ($courseIds->isNotEmpty() || $groups->isNotEmpty()) {
            if ($courseIds->isNotEmpty()) {
                $enrolled = Enrollment::whereIn('course_id', $courseIds)
                    ->where('user_id', $user->id)
                    ->effective()
                    ->exists();

                if ($enrolled) {
                    return true;
                }
            }

            // Shared with a group → a member of that group, still enrolled in its course.
            foreach ($groups as $group) {
                if (! $group->members()->where('users.id', $user->id)->exists()) {
                    continue;
                }

                $enrolled = Enrollment::where('course_id', $group->course_id)
                    ->where('user_id', $user->id)
                    ->effective()
                    ->exists();

                if ($enrolled) {
                    return true;
                }
            }

            // Shared → no lesson attachment can widen the audience.
            return false;
        }

        // Not shared explicitly but attached inside a lesson → readable by
        // whoever may open that lesson (its enrolled students, honouring the
        // lesson's own group restriction and drip rules), exactly like the
        // lesson's own files.
        foreach ($file->lessons()->get() as $lesson) {
            if ($this->canAccess($lesson, $user)) {
                return true;
            }
        }

        return false;
    }
}
