<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Exam;
use App\Models\Lesson;
use App\Models\Section;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Str;
use Symfony\Component\Uid\UuidV7;

/**
 * A lesson may carry several attached exams, in a teacher-defined order. The
 * links live on the lesson_exams pivot and reuse the real exam engine. An exam
 * attached to a lesson is delivered inside the lesson, so a student never sees
 * it twice (also in the standalone course exam list).
 */
class LessonExamsTest extends TenantTestCase
{
    private function workspace(Tenant $tenant): array
    {
        $teacher = $this->makeUser();
        $this->attachToTenant($teacher, $tenant, 'teacher');

        $course = Course::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'teacher_id' => $teacher->id,
            'title' => 'Lesson exams course', 'slug' => 'le-'.Str::random(6), 'is_published' => true,
        ]);
        $section = Section::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'course_id' => $course->id,
            'title' => 'Unit 1', 'sort_order' => 0, 'is_published' => true,
        ]);

        return [$teacher, $course, $section];
    }

    private function exam(Tenant $tenant, Course $course, Section $section, string $title, bool $published = true): Exam
    {
        return Exam::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'course_id' => $course->id,
            'section_id' => $section->id, 'title' => $title, 'pass_mark_percent' => 60,
            'max_attempts' => 2, 'is_published' => $published, 'duration_minutes' => 15, 'metadata' => [],
        ]);
    }

    private function enroll(Tenant $tenant, Course $course, User $student): void
    {
        Enrollment::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'course_id' => $course->id,
            'user_id' => $student->id, 'status' => 'active', 'enrolled_at' => now(),
        ]);
    }

    /** @test */
    public function test_a_lesson_stores_multiple_exams_in_the_teacher_defined_order(): void
    {
        $tenant = $this->makeTenant();
        $this->attachSubscription($tenant);
        [$teacher, $course, $section] = $this->workspace($tenant);
        $first = $this->exam($tenant, $course, $section, 'First');
        $second = $this->exam($tenant, $course, $section, 'Second');

        $res = $this->postJson('/api/v1/lessons', [
            'section_id' => $section->id,
            'title' => 'Video lesson',
            'lesson_type' => 'video',
            'exercise_exams' => [
                ['exam_id' => $second->id, 'position' => 'after_video'],
                ['exam_id' => $first->id, 'position' => 'after_content'],
            ],
        ], $this->authHeaders($teacher, $tenant));

        $res->assertCreated();
        $lessonId = $res->json('lesson.id');

        $links = Lesson::withoutTenant()->findOrFail($lessonId)->exams()->get();
        $this->assertSame([$second->id, $first->id], $links->pluck('id')->all());
        $this->assertSame([0, 1], $links->pluck('pivot.sort_order')->map(fn ($v) => (int) $v)->all());
        $this->assertSame('after_content', $links->last()->pivot->position);

        $this->assertSame(
            [$second->id, $first->id],
            collect($res->json('lesson.exercises'))->pluck('exam_id')->all(),
        );
    }

    /** @test */
    public function test_a_teacher_can_reorder_and_remove_lesson_exams(): void
    {
        $tenant = $this->makeTenant();
        $this->attachSubscription($tenant);
        [$teacher, $course, $section] = $this->workspace($tenant);
        $a = $this->exam($tenant, $course, $section, 'A');
        $b = $this->exam($tenant, $course, $section, 'B');
        $c = $this->exam($tenant, $course, $section, 'C');

        $lessonId = $this->postJson('/api/v1/lessons', [
            'section_id' => $section->id, 'title' => 'Lesson', 'lesson_type' => 'video',
            'exercise_exams' => [
                ['exam_id' => $a->id], ['exam_id' => $b->id], ['exam_id' => $c->id],
            ],
        ], $this->authHeaders($teacher, $tenant))->json('lesson.id');

        $res = $this->putJson("/api/v1/lessons/{$lessonId}", [
            'exercise_exams' => [
                ['exam_id' => $c->id, 'position' => 'after_content'],
                ['exam_id' => $a->id, 'position' => 'after_video'],
            ],
        ], $this->authHeaders($teacher, $tenant));

        $res->assertOk();
        $this->assertSame(
            [$c->id, $a->id],
            collect($res->json('lesson.exercises'))->pluck('exam_id')->all(),
            'reorder shrinks to the sent set and keeps the new order',
        );

        // Sending an empty list clears every link.
        $this->putJson("/api/v1/lessons/{$lessonId}", ['exercise_exams' => []], $this->authHeaders($teacher, $tenant))
            ->assertOk();
        $this->assertSame(0, Lesson::withoutTenant()->findOrFail($lessonId)->exams()->count());
    }

    /** @test */
    public function test_the_public_lesson_payload_lists_attached_exams_in_order(): void
    {
        $tenant = $this->makeTenant();
        $this->attachSubscription($tenant);
        [$teacher, $course, $section] = $this->workspace($tenant);
        $first = $this->exam($tenant, $course, $section, 'First');
        $second = $this->exam($tenant, $course, $section, 'Second');

        $lesson = Lesson::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'section_id' => $section->id,
            'title' => 'Video lesson', 'lesson_type' => 'video', 'is_published' => true, 'sort_order' => 0,
        ]);
        $lesson->exams()->attach($second->id, ['position' => 'after_video', 'sort_order' => 0]);
        $lesson->exams()->attach($first->id, ['position' => 'after_video', 'sort_order' => 1]);

        $student = $this->makeUser();
        $this->attachToTenant($student, $tenant, 'student');
        $this->enroll($tenant, $course, $student);

        $res = $this->getJson(
            "/api/v1/public/courses/{$course->id}/lessons/{$lesson->id}",
            $this->authHeaders($student, $tenant),
        );

        $res->assertOk();
        $this->assertSame([$second->id, $first->id], collect($res->json('exercises'))->pluck('exam_id')->all());
        $this->assertSame($second->id, $res->json('exercise.exam_id'), 'the first exercise stays under the legacy key');
    }

    /** @test */
    public function test_a_linked_exam_is_hidden_from_the_student_course_exam_list(): void
    {
        $tenant = $this->makeTenant();
        $this->attachSubscription($tenant);
        [$teacher, $course, $section] = $this->workspace($tenant);
        $linked = $this->exam($tenant, $course, $section, 'Linked');
        $standalone = $this->exam($tenant, $course, $section, 'Standalone');

        $lesson = Lesson::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'section_id' => $section->id,
            'title' => 'Video lesson', 'lesson_type' => 'video', 'is_published' => true, 'sort_order' => 0,
        ]);
        $lesson->exams()->attach($linked->id, ['position' => 'after_video', 'sort_order' => 0]);

        $student = $this->makeUser();
        $this->attachToTenant($student, $tenant, 'student');
        $this->enroll($tenant, $course, $student);

        $res = $this->getJson("/api/v1/exams?course_id={$course->id}", $this->authHeaders($student, $tenant));
        $res->assertOk();
        $ids = collect($res->json('exams'))->pluck('id')->all();

        $this->assertNotContains($linked->id, $ids, 'a lesson-linked exam must not appear standalone');
        $this->assertContains($standalone->id, $ids);

        // Staff keep every exam so they can still manage them.
        $staff = $this->getJson("/api/v1/exams?course_id={$course->id}", $this->authHeaders($teacher, $tenant));
        $staff->assertOk();
        $this->assertContains($linked->id, collect($staff->json('exams'))->pluck('id')->all());
    }

    /** @test */
    public function test_a_foreign_tenant_exam_id_is_rejected_when_linking(): void
    {
        $tenant = $this->makeTenant();
        $this->attachSubscription($tenant);
        [$teacher, $course, $section] = $this->workspace($tenant);

        $foreign = $this->makeTenant();
        $foreignCourse = Course::create([
            'id' => UuidV7::generate(), 'tenant_id' => $foreign->id,
            'title' => 'Foreign', 'slug' => 'f-'.Str::random(6), 'is_published' => true,
        ]);
        $foreignSection = Section::create([
            'id' => UuidV7::generate(), 'tenant_id' => $foreign->id, 'course_id' => $foreignCourse->id,
            'title' => 'S', 'sort_order' => 0, 'is_published' => true,
        ]);
        $foreignExam = $this->exam($foreign, $foreignCourse, $foreignSection, 'Foreign exam');

        $this->postJson('/api/v1/lessons', [
            'section_id' => $section->id, 'title' => 'Lesson', 'lesson_type' => 'video',
            'exercise_exams' => [['exam_id' => $foreignExam->id]],
        ], $this->authHeaders($teacher, $tenant))->assertStatus(422);
    }

    /** @test */
    public function test_an_unpublished_linked_exam_is_hidden_from_students(): void
    {
        $tenant = $this->makeTenant();
        $this->attachSubscription($tenant);
        [$teacher, $course, $section] = $this->workspace($tenant);
        $draft = $this->exam($tenant, $course, $section, 'Draft', published: false);
        $live = $this->exam($tenant, $course, $section, 'Live');

        $lesson = Lesson::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'section_id' => $section->id,
            'title' => 'Video lesson', 'lesson_type' => 'video', 'is_published' => true, 'sort_order' => 0,
        ]);
        $lesson->exams()->attach($draft->id, ['position' => 'after_video', 'sort_order' => 0]);
        $lesson->exams()->attach($live->id, ['position' => 'after_video', 'sort_order' => 1]);

        $student = $this->makeUser();
        $this->attachToTenant($student, $tenant, 'student');
        $this->enroll($tenant, $course, $student);

        $res = $this->getJson(
            "/api/v1/public/courses/{$course->id}/lessons/{$lesson->id}",
            $this->authHeaders($student, $tenant),
        );
        $res->assertOk();
        $this->assertSame([$live->id], collect($res->json('exercises'))->pluck('exam_id')->all());

        // The author previewing still sees the draft so they can test it.
        $preview = $this->getJson(
            "/api/v1/public/courses/{$course->id}/lessons/{$lesson->id}",
            $this->authHeaders($teacher, $tenant),
        );
        $preview->assertOk();
        $this->assertContains($draft->id, collect($preview->json('exercises'))->pluck('exam_id')->all());
    }

    /** @test */
    public function test_a_legacy_metadata_exercise_pointer_still_renders(): void
    {
        $tenant = $this->makeTenant();
        $this->attachSubscription($tenant);
        [, $course, $section] = $this->workspace($tenant);
        $exam = $this->exam($tenant, $course, $section, 'Legacy');

        $lesson = Lesson::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'section_id' => $section->id,
            'title' => 'Legacy lesson', 'lesson_type' => 'video', 'is_published' => true, 'sort_order' => 0,
            'metadata' => ['exercise_exam_id' => $exam->id, 'exercise_position' => 'after_content'],
        ]);

        $student = $this->makeUser();
        $this->attachToTenant($student, $tenant, 'student');
        $this->enroll($tenant, $course, $student);

        $res = $this->getJson(
            "/api/v1/public/courses/{$course->id}/lessons/{$lesson->id}",
            $this->authHeaders($student, $tenant),
        );
        $res->assertOk();
        $this->assertSame($exam->id, $res->json('exercise.exam_id'));
        $this->assertSame('after_content', $res->json('exercise.position'));
    }

    /** @test */
    public function test_course_duplicate_remaps_linked_exams_to_the_cloned_exams(): void
    {
        $tenant = $this->makeTenant();
        $this->attachSubscription($tenant);
        $owner = $this->makeUser();
        $this->attachToTenant($owner, $tenant, 'owner');

        $course = Course::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id,
            'title' => 'Source', 'slug' => 'src-'.Str::random(6), 'is_published' => true,
        ]);
        $section = Section::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'course_id' => $course->id,
            'title' => 'Unit', 'sort_order' => 0, 'is_published' => true,
        ]);
        $lesson = Lesson::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'section_id' => $section->id,
            'title' => 'Video lesson', 'lesson_type' => 'video', 'is_published' => true, 'sort_order' => 0,
        ]);
        $examA = $this->exam($tenant, $course, $section, 'A');
        $examB = $this->exam($tenant, $course, $section, 'B');
        $lesson->exams()->attach($examA->id, ['position' => 'after_video', 'sort_order' => 0]);
        $lesson->exams()->attach($examB->id, ['position' => 'after_content', 'sort_order' => 1]);

        $response = $this->postJson("/api/v1/courses/{$course->id}/duplicate", [], $this->authHeaders($owner, $tenant));
        $response->assertCreated();

        $newCourseId = $response->json('course.id');
        $newLesson = Lesson::withoutTenant()
            ->whereIn('section_id', Section::withoutTenant()->where('course_id', $newCourseId)->pluck('id'))
            ->where('title', 'Video lesson')->firstOrFail();

        $cloned = $newLesson->exams()->get();
        $clonedExamIds = Exam::withoutTenant()->where('course_id', $newCourseId)->pluck('id')->all();

        $this->assertCount(2, $cloned);
        foreach ($cloned as $link) {
            $this->assertContains($link->id, $clonedExamIds, 'links point at the cloned exams, not the source');
        }
        $this->assertSame('after_content', $cloned->last()->pivot->position);
    }
}
