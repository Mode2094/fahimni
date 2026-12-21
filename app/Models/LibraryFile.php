<?php

namespace App\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A reusable document in the independent library («المكتبة»).
 *
 * One row = one stored object. Sharing it to courses / groups / lessons is done
 * through pivots, so the same PDF is never duplicated on disk and its bytes are
 * counted once toward storage.
 */
class LibraryFile extends Model
{
    use BelongsToTenant, HasFactory, HasUuid, SoftDeletes;

    protected $fillable = [
        'tenant_id', 'uploaded_by', 'title', 'category', 'original_name',
        'storage_path', 'mime_type', 'size_bytes', 'extension',
        'is_downloadable', 'metadata',
    ];

    protected $casts = [
        'size_bytes' => 'integer',
        'is_downloadable' => 'boolean',
        'metadata' => 'array',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /** Courses the file is shared with (visible to every enrolled student). */
    public function courses(): BelongsToMany
    {
        return $this->belongsToMany(Course::class, 'library_file_course', 'library_file_id', 'course_id')
            ->withTimestamps();
    }

    /** Student groups the file is shared with (members only). */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(CourseGroup::class, 'library_file_group', 'library_file_id', 'course_group_id')
            ->withTimestamps();
    }

    /** Lessons the file is attached inside. */
    public function lessons(): BelongsToMany
    {
        return $this->belongsToMany(Lesson::class, 'library_file_lesson', 'library_file_id', 'lesson_id')
            ->withPivot('sort_order')
            ->withTimestamps();
    }

    public function isPdf(): bool
    {
        return strtolower((string) $this->extension) === 'pdf';
    }

    /**
     * Files a student may see: shared with a course they are enrolled in, or
     * with a group they belong to; or attached to a lesson they may open when
     * the file carries no explicit share. Explicit shares stay authoritative,
     * so a group-scoped document is never widened by a lesson attachment.
     * Enrollment validity is re-checked when the file is actually served
     * (FileProtectionService::canAccessLibraryFile).
     */
    public function scopeVisibleToStudent(Builder $query, string $userId): void
    {
        $query->where(function (Builder $q) use ($userId) {
            $q->where(function (Builder $shared) use ($userId) {
                $shared->whereHas('courses', function (Builder $c) use ($userId) {
                    $c->whereHas('enrollments', function (Builder $e) use ($userId) {
                        $e->where('user_id', $userId)->effective();
                    });
                })->orWhereHas('groups.members', fn (Builder $m) => $m->where('users.id', $userId));
            })->orWhere(function (Builder $attached) use ($userId) {
                $attached->whereDoesntHave('courses')
                    ->whereDoesntHave('groups')
                    ->whereHas('lessons', function (Builder $l) use ($userId) {
                        $l->visibleToStudent($userId)
                            ->whereHas('section.course.enrollments', function (Builder $e) use ($userId) {
                                $e->where('user_id', $userId)->effective();
                            });
                    });
            });
        });
    }
}
