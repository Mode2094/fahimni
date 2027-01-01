<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Enrollment;
use Symfony\Component\Uid\UuidV7;

/**
 * شاشة «الطلاب» عند المعلم.
 *
 * Students from every course land in one list; each row now carries the courses
 * the student is enrolled in so the teacher can filter the list by course.
 */
class TeacherStudentsListTest extends TenantTestCase
{
    public function test_the_student_list_exposes_courses_for_filtering(): void
    {
        $tenant = $this->makeTenant();
        $this->attachSubscription($tenant);
        $teacher = $this->makeUser();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $student = $this->makeUser();
        $this->attachToTenant($student, $tenant, 'student');

        $course = Course::factory()->create(['tenant_id' => $tenant->id, 'title' => 'الرياضيات']);
        Enrollment::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id,
            'course_id' => $course->id, 'user_id' => $student->id,
            'status' => 'active', 'enrolled_at' => now(), 'metadata' => [],
        ]);

        $res = $this->getJson('/api/v1/teacher/students', $this->authHeaders($teacher, $tenant));
        $res->assertOk();

        $row = collect($res->json('students'))->firstWhere('id', $student->id);
        $this->assertNotNull($row);
        $this->assertSame(1, $row['courses_count']);
        $this->assertSame('الرياضيات', $row['courses'][0]['title']);
    }

    public function test_a_student_cannot_list_the_teacher_students(): void
    {
        $tenant = $this->makeTenant();
        $this->attachSubscription($tenant);
        $student = $this->makeUser();
        $this->attachToTenant($student, $tenant, 'student');

        $this->getJson('/api/v1/teacher/students', $this->authHeaders($student, $tenant))
            ->assertStatus(403);
    }
}
