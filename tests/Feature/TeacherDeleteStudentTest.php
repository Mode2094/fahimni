<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\StudentSeatService;
use Symfony\Component\Uid\UuidV7;

/**
 * حذف حساب الطالب من شاشة «الطلاب».
 *
 * A teacher who finds a duplicated/stray student account can delete it from
 * their own workspace. The delete is a soft delete (rows preserved for audit),
 * archives the enrollments so the plan seat is released, and is strictly scoped
 * to the teacher's tenant: never a student of another workspace, never a staff
 * account, never one the student could trigger.
 */
class TeacherDeleteStudentTest extends TenantTestCase
{
    private function enroll(User $student, string $tenantId, string $status = 'active'): void
    {
        $course = Course::factory()->create(['tenant_id' => $tenantId]);
        Enrollment::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenantId,
            'course_id' => $course->id, 'user_id' => $student->id,
            'status' => $status, 'enrolled_at' => now(), 'metadata' => [],
        ]);
    }

    public function test_a_teacher_can_delete_a_student_in_their_tenant(): void
    {
        $tenant = $this->makeTenant();
        $this->attachSubscription($tenant);
        $teacher = $this->makeUser();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $student = $this->makeUser();
        $this->attachToTenant($student, $tenant, 'student');
        $this->enroll($student, $tenant->id);

        $seats = app(StudentSeatService::class);
        $this->assertSame(1, $seats->count($tenant->id), 'the student holds a seat before deletion');

        $res = $this->withHeaders($this->authHeaders($teacher, $tenant))
            ->deleteJson("/api/v1/teacher/students/{$student->id}");

        $res->assertOk();

        // Soft delete: hidden from normal queries, still present for audits.
        $this->assertNull(User::find($student->id));
        $this->assertNotNull(User::withTrashed()->find($student->id));
        $this->assertTrue(User::withTrashed()->find($student->id)->trashed());

        // Enrollments are archived (not hard-deleted) so the seat is released.
        $this->assertSame(0, (int) Enrollment::withoutTenant()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $student->id)
            ->where('status', 'active')
            ->count());
        $this->assertSame(0, $seats->count($tenant->id), 'deleting frees the plan seat');
    }

    public function test_the_student_disappears_from_the_teacher_list(): void
    {
        $tenant = $this->makeTenant();
        $this->attachSubscription($tenant);
        $teacher = $this->makeUser();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $student = $this->makeUser();
        $this->attachToTenant($student, $tenant, 'student');
        $this->enroll($student, $tenant->id);

        $before = $this->withHeaders($this->authHeaders($teacher, $tenant))
            ->getJson('/api/v1/teacher/students');
        $before->assertOk();
        $this->assertNotNull(collect($before->json('students'))->firstWhere('id', $student->id));

        $this->withHeaders($this->authHeaders($teacher, $tenant))
            ->deleteJson("/api/v1/teacher/students/{$student->id}")
            ->assertOk();

        $after = $this->withHeaders($this->authHeaders($teacher, $tenant))
            ->getJson('/api/v1/teacher/students');
        $after->assertOk();
        $this->assertNull(collect($after->json('students'))->firstWhere('id', $student->id));
    }

    public function test_a_student_cannot_delete_an_account(): void
    {
        $tenant = $this->makeTenant();
        $this->attachSubscription($tenant);
        $student = $this->makeUser();
        $this->attachToTenant($student, $tenant, 'student');
        $other = $this->makeUser();
        $this->attachToTenant($other, $tenant, 'student');

        $this->withHeaders($this->authHeaders($student, $tenant))
            ->deleteJson("/api/v1/teacher/students/{$other->id}")
            ->assertStatus(403);

        $this->assertNotNull(User::find($other->id));
    }

    public function test_a_teacher_cannot_delete_a_student_from_another_tenant(): void
    {
        $tenant = $this->makeTenant();
        $this->attachSubscription($tenant);
        $teacher = $this->makeUser();
        $this->attachToTenant($teacher, $tenant, 'teacher');

        $otherTenant = $this->makeTenant();
        $this->attachSubscription($otherTenant);
        $foreignStudent = $this->makeUser();
        $this->attachToTenant($foreignStudent, $otherTenant, 'student');
        $this->enroll($foreignStudent, $otherTenant->id);

        $res = $this->withHeaders($this->authHeaders($teacher, $tenant))
            ->deleteJson("/api/v1/teacher/students/{$foreignStudent->id}");

        $this->assertContains($res->status(), [403, 404]);
        $this->assertNotNull(User::find($foreignStudent->id));
    }

    public function test_a_teacher_cannot_delete_a_staff_account(): void
    {
        $tenant = $this->makeTenant();
        $this->attachSubscription($tenant);
        $teacher = $this->makeUser();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $otherTeacher = $this->makeUser();
        $this->attachToTenant($otherTeacher, $tenant, 'teacher');

        $this->withHeaders($this->authHeaders($teacher, $tenant))
            ->deleteJson("/api/v1/teacher/students/{$otherTeacher->id}")
            ->assertStatus(404);

        $this->assertNotNull(User::find($otherTeacher->id));
    }
}
