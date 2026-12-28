<?php

namespace App\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Exam extends Model
{
    use BelongsToTenant, HasFactory, HasUuid, SoftDeletes;

    /** Formal graded examination (default). */
    public const MODE_GRADED = 'graded';

    /** Ungraded interactive skill practice. */
    public const MODE_PRACTICE = 'practice';

    /**
     * Anti-cheat threshold for a formal graded exam: reaching this many
     * server-recorded violations auto-submits the attempt. Single source of
     * truth — the client is told this number and never invents its own.
     */
    public const ANTI_CHEAT_VIOLATION_LIMIT = 3;

    public function isPractice(): bool
    {
        return $this->assessment_mode === self::MODE_PRACTICE;
    }

    /**
     * A real passing threshold exists. A formal graded exam always needs one;
     * a worksheet/exercise the teacher created with a 0% mark has none.
     */
    public function hasPassMark(): bool
    {
        return $this->pass_mark_percent !== null && (float) $this->pass_mark_percent > 0;
    }

    /**
     * An exam that carries no grade at all: an interactive practice, or a
     * worksheet/exercise created without a pass mark. Every student-facing
     * surface must hide its percentage and pass/fail for it, and acknowledge a
     * submission as such — never as a 0% failure.
     */
    public function isUngraded(): bool
    {
        return $this->isPractice() || ! $this->hasPassMark();
    }

    /**
     * Is proctoring actually armed for this exam?
     *
     * A skill practice is never proctored: it has no timer or score, so an
     * auto-submit would be meaningless. A worksheet/exam (graded or not)
     * follows the teacher's explicit choice in `anti_cheat_enabled`, or the
     * automatic default when they never chose: ON for a formal graded exam, OFF
     * for an ungraded worksheet (no pass mark) — so a tab switch on an ungraded
     * worksheet can never fire a violation or auto-submit.
     */
    public function effectiveAntiCheat(): bool
    {
        if ($this->isPractice()) {
            return false;
        }

        return $this->anti_cheat_enabled ?? ! $this->isUngraded();
    }

    /**
     * A graded assessment that genuinely needs a teacher's manual review: a
     * real pass mark exists and it is not a skill practice. The negation of
     * {@see isUngraded()}, expressed in SQL for queue/counter queries.
     */
    public function scopeGraded($query)
    {
        return $query->where('assessment_mode', '!=', self::MODE_PRACTICE)
            ->whereNotNull('pass_mark_percent')
            ->where('pass_mark_percent', '>', 0);
    }

    /** Only exercises that carry no grade at all (practice or no pass mark). */
    public function scopeUngraded($query)
    {
        return $query->where(function ($q) {
            $q->where('assessment_mode', self::MODE_PRACTICE)
                ->orWhereNull('pass_mark_percent')
                ->orWhere('pass_mark_percent', '<=', 0);
        });
    }

    protected $fillable = [
        'tenant_id', 'course_id', 'section_id', 'title', 'description',
        'duration_minutes', 'pass_mark_percent', 'max_attempts',
        'random_questions_count', 'anti_cheat_enabled', 'assessment_mode',
        'shuffle_questions', 'shuffle_options',
        'show_result_immediately', 'show_correct_answers',
        'is_published', 'starts_at', 'ends_at', 'sort_order', 'metadata',
    ];

    protected $casts = [
        'duration_minutes' => 'integer',
        'pass_mark_percent' => 'decimal:2',
        'max_attempts' => 'integer',
        'random_questions_count' => 'integer',
        'anti_cheat_enabled' => 'boolean',
        'shuffle_questions' => 'boolean',
        'shuffle_options' => 'boolean',
        'show_result_immediately' => 'boolean',
        'show_correct_answers' => 'boolean',
        'is_published' => 'boolean',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'metadata' => 'array',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    public function sections(): HasMany
    {
        return $this->hasMany(ExamSection::class)->orderBy('sort_order');
    }

    public function questions()
    {
        return $this->belongsToMany(Question::class, 'exam_questions')
            ->withPivot('sort_order', 'points_override')
            // The teacher-defined order lives on the pivot; keep it stable both
            // for the builder and for a student's attempt payload.
            ->orderBy('exam_questions.sort_order');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(ExamAttempt::class);
    }

    /**
     * Lessons this exam is attached to. An exam attached to a lesson is
     * delivered inside that lesson, so a student never sees it twice (once in
     * the lesson and once in the course exam list).
     */
    public function lessons(): BelongsToMany
    {
        return $this->belongsToMany(Lesson::class, 'lesson_exams', 'exam_id', 'lesson_id')
            ->withTimestamps();
    }

    /**
     * Groups this exam is restricted to. Empty = visible to everyone enrolled
     * in the course.
     */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(CourseGroup::class, 'course_group_exam', 'exam_id', 'course_group_id')
            ->withTimestamps();
    }

    /**
     * Visible to a student: either unrestricted (no group rows) or the student
     * is a member of at least one of the restricting groups.
     */
    public function scopeVisibleToStudent($query, string $userId)
    {
        return $query->where(function ($q) use ($userId) {
            $q->whereDoesntHave('groups')
                ->orWhereHas('groups.members', fn ($m) => $m->where('users.id', $userId));
        });
    }
}
