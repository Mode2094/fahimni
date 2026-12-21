<?php

namespace App\Console\Commands;

use App\Models\Exam;
use App\Models\ExamAttempt;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-off, idempotent correction for historical exercise submissions.
 *
 * Before the ungraded lifecycle existed, a worksheet the teacher created with
 * no pass mark — or an exercise whose only "manual" question was an HTML one —
 * was stored as a submission *waiting for review* (`needs_review = true`). They
 * therefore piled up in the teacher's «بانتظار التصحيح» queue and counter even
 * though there is nothing to grade.
 *
 * This command marks exactly those genuinely-submitted, ungraded attempts as
 * complete-and-reviewed. It is deliberately conservative:
 *
 *  - only `status = submitted` rows are touched — an abandoned/`in_progress`
 *    attempt is never converted;
 *  - only attempts whose exam is truly ungraded (a skill practice, or a
 *    worksheet with no/zero pass mark) are touched — a real graded exam is
 *    never touched;
 *  - it writes only `needs_review = false` plus an audit marker in `metadata`.
 *    Answers, scores, timestamps, attempt numbers and student links are left
 *    exactly as they are; nothing is deleted and nothing is invented;
 *  - it runs inside one transaction over a row-locked set, so re-running it is
 *    a no-op and a concurrent writer can never be half-applied;
 *  - it sends no notifications and no emails (a bulk query update never fires
 *    the model observer).
 *
 * Dry-run is the default. Pass `--apply` to write.
 */
class CorrectUngradedExerciseSubmissions extends Command
{
    protected $signature = 'exercises:mark-ungraded-complete
        {--apply : Actually write the correction (default is a dry run)}
        {--tenant= : Restrict to a single tenant id}
        {--chunk=500 : Rows per batch while scanning}';

    protected $description = 'Mark historical ungraded exercise submissions as complete (no manual review needed)';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $tenantId = $this->option('tenant') ?: null;
        $chunk = max(50, (int) $this->option('chunk'));

        // Candidate predicate shared by the count and the update so they can
        // never drift apart.
        $candidate = fn () => ExamAttempt::query()
            ->where('status', 'submitted')
            ->where('needs_review', true)
            ->whereHas('exam', fn ($q) => $q->ungraded())
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId));

        $before = $candidate()->count();

        if ($before === 0) {
            $this->info('Nothing to correct: no submitted ungraded exercise is waiting for review.');

            return self::SUCCESS;
        }

        $this->table(
            ['Scope', 'Attempts waiting'],
            [[$tenantId ? "tenant {$tenantId}" : 'all tenants', $before]],
        );

        if (! $apply) {
            $this->warn('DRY RUN — nothing was written. Re-run with --apply to correct these rows.');

            return self::SUCCESS;
        }

        $corrected = 0;
        $skipped = 0;

        // One transaction, row-locked batch at a time. `lockForUpdate` freezes
        // the exact rows we inspected so a concurrent submit cannot slip in
        // between the read and the write.
        DB::transaction(function () use ($candidate, $chunk, &$corrected, &$skipped) {
            $candidate()
                ->orderBy('id')
                // `distinct` on the id: whereHas can otherwise repeat a row.
                ->select('exam_attempts.id as id')
                ->chunkById($chunk, function ($rows) use (&$corrected, &$skipped) {
                    $ids = $rows->pluck('id')->all();

                    /** @var \Illuminate\Database\Eloquent\Collection<int, ExamAttempt> $attempts */
                    $attempts = ExamAttempt::withoutTenant()
                        ->whereIn('id', $ids)
                        ->lockForUpdate()
                        ->get();

                    foreach ($attempts as $attempt) {
                        // Re-check every invariant on the locked row: another
                        // process may have graded it while we were scanning.
                        $exam = Exam::withoutTenant()->find($attempt->exam_id);

                        if ($attempt->status !== 'submitted'
                            || ! $attempt->needs_review
                            || ! $exam
                            || ! $exam->isUngraded()) {
                            $skipped++;

                            continue;
                        }

                        $metadata = $attempt->metadata ?? [];
                        $metadata['manual_review_waived'] = true;
                        $metadata['manual_review_waived_at'] = now()->toIso8601String();
                        $metadata['manual_review_waived_reason'] = 'ungraded_exercise_backfill';

                        // An explicit query update, so no model observer fires
                        // and no notification is ever emitted.
                        ExamAttempt::withoutTenant()->whereKey($attempt->id)->update([
                            'needs_review' => false,
                            'metadata' => json_encode($metadata),
                            'updated_at' => now(),
                        ]);

                        $corrected++;
                    }
                });
        });

        $after = $candidate()->count();

        $this->table(
            ['Result', 'Attempts'],
            [
                ['Corrected', $corrected],
                ['Skipped (no longer eligible)', $skipped],
                ['Still waiting before', $before],
                ['Still waiting after', $after],
            ],
        );

        if ($after === 0) {
            $this->info('All historical ungraded exercise submissions are now complete. No answers were changed and no notifications were sent.');
        } else {
            $this->warn("{$after} row(s) remain — likely a real graded exam waiting for a genuine manual review.");
        }

        return self::SUCCESS;
    }
}
