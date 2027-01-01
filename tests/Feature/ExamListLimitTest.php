<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Exam;
use Symfony\Component\Uid\UuidV7;

/**
 * The exam list is a working set, not a feed: the course editor and the student
 * exam hall must see every exam of a course, not a silent first page of 20.
 * Passing per_page/page opts into server-side pagination (the question-bank
 * contract). This locks the behaviour that made a teacher's 21st exercise look
 * like it was never added.
 */
class ExamListLimitTest extends TenantTestCase
{
    /** @test */
    public function test_the_exam_list_returns_every_exam_of_a_course_without_per_page(): void
    {
        $tenant = $this->makeTenant();
        $this->attachSubscription($tenant);
        $teacher = $this->makeUser();
        $this->attachToTenant($teacher, $tenant, 'teacher');

        $course = Course::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'teacher_id' => $teacher->id,
            'title' => 'Calculus', 'slug' => 'calculus-'.UuidV7::generate(), 'is_published' => true,
        ]);

        for ($i = 1; $i <= 25; $i++) {
            Exam::create([
                'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'course_id' => $course->id,
                'title' => "تمرين صفحة {$i}", 'pass_mark_percent' => 0, 'max_attempts' => 3,
                'is_published' => true, 'duration_minutes' => 10,
                'assessment_mode' => Exam::MODE_GRADED, 'sort_order' => $i, 'metadata' => [],
            ]);
        }

        $headers = $this->authHeaders($teacher, $tenant);

        // No per_page → the full set (this is what the editor/student list uses).
        $all = $this->withHeaders($headers)
            ->getJson("/api/v1/exams?course_id={$course->id}")
            ->assertOk()
            ->json('exams');
        $this->assertCount(25, $all);

        // Explicit pagination still works and reports the true total.
        $this->withHeaders($headers)
            ->getJson("/api/v1/exams?course_id={$course->id}&per_page=10")
            ->assertOk()
            ->assertJsonCount(10, 'exams')
            ->assertJsonPath('pagination.total', 25)
            ->assertJsonPath('pagination.per_page', 10);
    }
}
