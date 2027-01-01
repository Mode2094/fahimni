<?php

namespace App\Observers;

use App\Models\ExamAttempt;
use App\Services\NotificationService;

class ExamAttemptObserver
{
    public function __construct(
        private readonly NotificationService $notifier,
    ) {}

    public function updated(ExamAttempt $attempt): void
    {
        if ($attempt->wasChanged('status') && $attempt->status === 'submitted') {
            $student = $attempt->student;
            $exam = $attempt->exam;

            if (! $student || ! $exam) {
                return;
            }

            $locale = $student->locale ?? 'ar';
            $isAr = $locale === 'ar';

            // An ungraded exercise (a practice, or a worksheet created without
            // a pass mark) and a submission left for manual review are never a
            // pass or a failure. The student is only told the work was received
            // — never a 0% or «لم تنجح».
            $submissionOnly = $exam->isUngraded() || (bool) $attempt->needs_review;

            if ($submissionOnly) {
                $this->notifier->notify(
                    notifiable: $student,
                    type: 'exam.submitted',
                    title: $isAr
                        ? "تم تسليم التمرين: {$exam->title}"
                        : "Exercise submitted: {$exam->title}",
                    body: $isAr
                        ? 'تم استلام تسليمك وسيطّلع عليه معلمك.'
                        : 'Your submission was received and your teacher will review it.',
                    tenantId: $attempt->tenant_id,
                    data: [
                        'attempt_id' => $attempt->id,
                        'exam_id' => $exam->id,
                        'exam_title' => $exam->title,
                        'needs_review' => (bool) $attempt->needs_review,
                        'ungraded' => $exam->isUngraded(),
                    ],
                );

                return;
            }

            $status = $attempt->passed ? 'passed' : 'failed';

            $this->notifier->notify(
                notifiable: $student,
                type: 'exam.graded',
                title: $isAr
                    ? ($attempt->passed ? "نجحت في الاختبار: {$exam->title}" : "لم تنجح في الاختبار: {$exam->title}")
                    : "Exam {$status}: {$exam->title}",
                body: $isAr
                    ? "تم تصحيح اختبارك '{$exam->title}'. نتيجتك: {$attempt->percentage}%"
                    : "Your exam '{$exam->title}' has been graded. Score: {$attempt->percentage}%",
                tenantId: $attempt->tenant_id,
                data: [
                    'attempt_id' => $attempt->id,
                    'exam_id' => $exam->id,
                    'exam_title' => $exam->title,
                    'score' => $attempt->score,
                    'percentage' => $attempt->percentage,
                    'passed' => $attempt->passed,
                ],
            );
        }
    }
}
