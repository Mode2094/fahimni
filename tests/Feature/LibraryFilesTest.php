<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\CourseGroup;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\LibraryFile;
use App\Models\Section;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use App\Plans\UsageService;
use App\Services\FileProtectionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Uid\UuidV7;

/**
 * Independent document library («المكتبة»).
 *
 * Contract: one stored object per document, shared to courses/groups/lessons
 * through pivots (never duplicated on disk); students only ever see documents
 * shared with a course they are enrolled in or a group they belong to; the raw
 * storage path never leaves the server.
 */
class LibraryFilesTest extends TenantTestCase
{
    private function pdfContent(): string
    {
        return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF";
    }

    private function uploadPdf(User $teacher, Tenant $tenant, string $name = 'notes.pdf', array $extra = [])
    {
        return $this->post(
            '/api/v1/library/files',
            array_merge([
                'file' => UploadedFile::fake()->createWithContent($name, $this->pdfContent()),
                'title' => 'ملاحظات الفصل',
                'category' => 'دوسيات',
            ], $extra),
            $this->authHeaders($teacher, $tenant)
        );
    }

    private function makeCourse(Tenant $tenant, string $title = 'Course'): Course
    {
        return Course::create([
            'id' => UuidV7::generate(),
            'tenant_id' => $tenant->id,
            'title' => $title,
            'slug' => 'c-'.Str::random(6),
            'is_published' => true,
            'sort_order' => 0,
        ]);
    }

    private function makeLesson(Tenant $tenant, Course $course): Lesson
    {
        $section = Section::create([
            'id' => UuidV7::generate(),
            'tenant_id' => $tenant->id,
            'course_id' => $course->id,
            'title' => 'S1',
            'sort_order' => 0,
        ]);

        return Lesson::create([
            'id' => UuidV7::generate(),
            'tenant_id' => $tenant->id,
            'section_id' => $section->id,
            'title' => 'L1',
            'sort_order' => 0,
        ]);
    }

    private function enroll(Tenant $tenant, User $student, Course $course): void
    {
        Enrollment::create([
            'id' => UuidV7::generate(),
            'tenant_id' => $tenant->id,
            'course_id' => $course->id,
            'user_id' => $student->id,
            'status' => 'active',
            'enrolled_at' => now(),
            'source' => 'manual',
        ]);
    }

    // ─── Management ─────────────────────────────────────────────────

    public function test_a_teacher_can_upload_a_pdf_into_the_library(): void
    {
        Storage::fake('local');

        $teacher = $this->makeUser();
        $tenant = $this->makeTenant();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $this->attachSubscription($tenant);

        $res = $this->uploadPdf($teacher, $tenant);

        $res->assertStatus(201)
            ->assertJsonPath('file.title', 'ملاحظات الفصل')
            ->assertJsonPath('file.category', 'دوسيات')
            ->assertJsonPath('file.previewable', true);

        $this->assertDatabaseCount('library_files', 1);
        Storage::disk('local')->assertExists(
            LibraryFile::first()->storage_path
        );
    }

    public function test_a_student_cannot_upload_to_the_library(): void
    {
        Storage::fake('local');

        $student = $this->makeUser();
        $tenant = $this->makeTenant();
        $this->attachToTenant($student, $tenant, 'student');
        $this->attachSubscription($tenant);

        $this->uploadPdf($student, $tenant)->assertStatus(403);
    }

    public function test_library_files_can_be_searched_and_sorted(): void
    {
        Storage::fake('local');

        $teacher = $this->makeUser();
        $tenant = $this->makeTenant();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $this->attachSubscription($tenant);

        $this->uploadPdf($teacher, $tenant, 'alpha.pdf', ['title' => 'أوراق العمل', 'category' => 'أوراق عمل']);
        $this->uploadPdf($teacher, $tenant, 'beta.pdf', ['title' => 'الامتحان التدريبي', 'category' => 'امتحانات تدريبية']);

        $search = $this->getJson('/api/v1/library/files?q='.urlencode('أوراق'), $this->authHeaders($teacher, $tenant));
        $search->assertOk();
        $this->assertCount(1, $search->json('files'));

        $cats = $this->getJson('/api/v1/library/categories', $this->authHeaders($teacher, $tenant));
        $cats->assertOk();
        $this->assertContains('أوراق عمل', $cats->json('categories'));
        $this->assertContains('امتحانات تدريبية', $cats->json('categories'));
    }

    public function test_a_file_can_be_renamed_and_moved_to_another_category(): void
    {
        Storage::fake('local');

        $teacher = $this->makeUser();
        $tenant = $this->makeTenant();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $this->attachSubscription($tenant);

        $id = $this->uploadPdf($teacher, $tenant)->json('file.id');

        $this->putJson('/api/v1/library/files/'.$id, [
            'title' => 'اسم جديد',
            'category' => 'إجابات نموذجية',
        ], $this->authHeaders($teacher, $tenant))
            ->assertOk()
            ->assertJsonPath('file.title', 'اسم جديد')
            ->assertJsonPath('file.category', 'إجابات نموذجية');
    }

    public function test_deleting_a_file_detaches_it_from_lessons(): void
    {
        Storage::fake('local');

        $teacher = $this->makeUser();
        $tenant = $this->makeTenant();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $this->attachSubscription($tenant);

        $course = $this->makeCourse($tenant);
        $lesson = $this->makeLesson($tenant, $course);
        $id = $this->uploadPdf($teacher, $tenant)->json('file.id');

        $this->postJson('/api/v1/lessons/'.$lesson->id.'/library-files', ['file_ids' => [$id]], $this->authHeaders($teacher, $tenant))
            ->assertOk();
        $this->assertDatabaseCount('library_file_lesson', 1);

        $this->deleteJson('/api/v1/library/files/'.$id, [], $this->authHeaders($teacher, $tenant))->assertOk();

        $this->assertDatabaseCount('library_file_lesson', 0);
        $this->assertSoftDeleted('library_files', ['id' => $id]);
    }

    // ─── Lesson attachments (many per lesson, never replaced) ────────

    public function test_a_lesson_accumulates_multiple_files_without_replacing(): void
    {
        Storage::fake('local');

        $teacher = $this->makeUser();
        $tenant = $this->makeTenant();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $this->attachSubscription($tenant);

        $course = $this->makeCourse($tenant);
        $lesson = $this->makeLesson($tenant, $course);

        $a = $this->uploadPdf($teacher, $tenant, 'a.pdf')->json('file.id');
        $b = $this->uploadPdf($teacher, $tenant, 'b.pdf')->json('file.id');

        $this->postJson('/api/v1/lessons/'.$lesson->id.'/library-files', ['file_ids' => [$a]], $this->authHeaders($teacher, $tenant))
            ->assertOk()
            ->assertJsonCount(1, 'files');

        $res = $this->postJson('/api/v1/lessons/'.$lesson->id.'/library-files', ['file_ids' => [$b]], $this->authHeaders($teacher, $tenant));
        $res->assertOk()->assertJsonCount(2, 'files');
    }

    public function test_a_file_attached_to_a_lesson_is_readable_by_that_lessons_students(): void
    {
        Storage::fake('local');

        $teacher = $this->makeUser();
        $student = $this->makeUser();
        $stranger = $this->makeUser();
        $tenant = $this->makeTenant();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $this->attachToTenant($student, $tenant, 'student');
        $this->attachToTenant($stranger, $tenant, 'student');
        $this->attachSubscription($tenant);

        $course = $this->makeCourse($tenant);
        $lesson = $this->makeLesson($tenant, $course);
        $this->enroll($tenant, $student, $course);

        $id = $this->uploadPdf($teacher, $tenant)->json('file.id');
        $this->postJson('/api/v1/lessons/'.$lesson->id.'/library-files', ['file_ids' => [$id]], $this->authHeaders($teacher, $tenant))->assertOk();

        // The enrolled student may open it, and it shows in the library and in
        // the lesson's own file list (so the player never renders a dead card).
        $this->getJson('/api/v1/library/files', $this->authHeaders($student, $tenant))
            ->assertOk()->assertJsonCount(1, 'files');
        $this->getJson('/api/v1/library/files/'.$id.'/ticket', $this->authHeaders($student, $tenant))->assertOk();
        $this->getJson('/api/v1/lessons/'.$lesson->id.'/library-files', $this->authHeaders($student, $tenant))
            ->assertOk()->assertJsonCount(1, 'files');

        // A student who is not enrolled stays out.
        $this->getJson('/api/v1/library/files', $this->authHeaders($stranger, $tenant))
            ->assertOk()->assertJsonCount(0, 'files');
        $this->getJson('/api/v1/library/files/'.$id.'/ticket', $this->authHeaders($stranger, $tenant))->assertStatus(403);
    }

    public function test_a_group_shared_file_is_not_widened_by_a_lesson_attachment(): void
    {
        Storage::fake('local');

        $teacher = $this->makeUser();
        $member = $this->makeUser();
        $other = $this->makeUser();
        $tenant = $this->makeTenant();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $this->attachToTenant($member, $tenant, 'student');
        $this->attachToTenant($other, $tenant, 'student');
        $this->attachSubscription($tenant);

        $course = $this->makeCourse($tenant);
        $lesson = $this->makeLesson($tenant, $course);
        $this->enroll($tenant, $member, $course);
        $this->enroll($tenant, $other, $course);

        $group = CourseGroup::create([
            'id' => UuidV7::generate(),
            'tenant_id' => $tenant->id,
            'course_id' => $course->id,
            'name' => 'شعبة أ',
            'sort_order' => 0,
            'is_active' => true,
        ]);
        $group->members()->attach($member->id);

        $id = $this->uploadPdf($teacher, $tenant)->json('file.id');
        $this->putJson('/api/v1/library/files/'.$id.'/groups', ['group_ids' => [$group->id]], $this->authHeaders($teacher, $tenant))->assertOk();
        $this->postJson('/api/v1/lessons/'.$lesson->id.'/library-files', ['file_ids' => [$id]], $this->authHeaders($teacher, $tenant))->assertOk();

        // Explicit share stays authoritative: the lesson attachment does NOT
        // leak a group-scoped document to every enrolled student.
        $this->getJson('/api/v1/library/files/'.$id.'/ticket', $this->authHeaders($member, $tenant))->assertOk();
        $this->getJson('/api/v1/library/files/'.$id.'/ticket', $this->authHeaders($other, $tenant))->assertStatus(403);
        $this->getJson('/api/v1/library/files', $this->authHeaders($other, $tenant))
            ->assertOk()->assertJsonCount(0, 'files');
        $this->getJson('/api/v1/lessons/'.$lesson->id.'/library-files', $this->authHeaders($other, $tenant))
            ->assertOk()->assertJsonCount(0, 'files');
    }

    public function test_a_file_attached_to_a_group_restricted_lesson_follows_the_lesson_audience(): void
    {
        Storage::fake('local');

        $teacher = $this->makeUser();
        $member = $this->makeUser();
        $other = $this->makeUser();
        $tenant = $this->makeTenant();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $this->attachToTenant($member, $tenant, 'student');
        $this->attachToTenant($other, $tenant, 'student');
        $this->attachSubscription($tenant);

        $course = $this->makeCourse($tenant);
        $lesson = $this->makeLesson($tenant, $course);
        $this->enroll($tenant, $member, $course);
        $this->enroll($tenant, $other, $course);

        $group = CourseGroup::create([
            'id' => UuidV7::generate(),
            'tenant_id' => $tenant->id,
            'course_id' => $course->id,
            'name' => 'شعبة أ',
            'sort_order' => 0,
            'is_active' => true,
        ]);
        $group->members()->attach($member->id);
        $lesson->groups()->attach($group->id);

        // Attach-only file: no explicit share, so the lesson's own audience
        // governs it — including the lesson's group restriction.
        $id = $this->uploadPdf($teacher, $tenant)->json('file.id');
        $this->postJson('/api/v1/lessons/'.$lesson->id.'/library-files', ['file_ids' => [$id]], $this->authHeaders($teacher, $tenant))->assertOk();

        $this->getJson('/api/v1/library/files/'.$id.'/ticket', $this->authHeaders($member, $tenant))->assertOk();
        $this->getJson('/api/v1/library/files/'.$id.'/ticket', $this->authHeaders($other, $tenant))->assertStatus(403);
        $this->getJson('/api/v1/library/files', $this->authHeaders($other, $tenant))
            ->assertOk()->assertJsonCount(0, 'files');
    }

    // ─── Student visibility & sharing ───────────────────────────────

    public function test_an_unshared_file_is_invisible_to_students(): void
    {
        Storage::fake('local');

        $teacher = $this->makeUser();
        $student = $this->makeUser();
        $tenant = $this->makeTenant();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $this->attachToTenant($student, $tenant, 'student');
        $this->attachSubscription($tenant);

        $this->uploadPdf($teacher, $tenant);

        $this->getJson('/api/v1/library/files', $this->authHeaders($student, $tenant))
            ->assertOk()
            ->assertJsonCount(0, 'files');
    }

    public function test_a_file_shared_with_a_course_is_visible_only_to_enrolled_students(): void
    {
        Storage::fake('local');

        $teacher = $this->makeUser();
        $student = $this->makeUser();
        $stranger = $this->makeUser();
        $tenant = $this->makeTenant();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $this->attachToTenant($student, $tenant, 'student');
        $this->attachToTenant($stranger, $tenant, 'student');
        $this->attachSubscription($tenant);

        $course = $this->makeCourse($tenant);
        $this->enroll($tenant, $student, $course);

        $id = $this->uploadPdf($teacher, $tenant)->json('file.id');
        $this->putJson('/api/v1/library/files/'.$id, ['course_ids' => [$course->id]], $this->authHeaders($teacher, $tenant))->assertOk();

        $this->getJson('/api/v1/library/files', $this->authHeaders($student, $tenant))
            ->assertOk()->assertJsonCount(1, 'files');

        $this->getJson('/api/v1/library/files', $this->authHeaders($stranger, $tenant))
            ->assertOk()->assertJsonCount(0, 'files');

        $this->getJson('/api/v1/library/files/'.$id.'/ticket', $this->authHeaders($student, $tenant))->assertOk();
        $this->getJson('/api/v1/library/files/'.$id.'/ticket', $this->authHeaders($stranger, $tenant))->assertStatus(403);
    }

    public function test_a_file_shared_with_a_group_is_visible_only_to_its_members(): void
    {
        Storage::fake('local');

        $teacher = $this->makeUser();
        $member = $this->makeUser();
        $other = $this->makeUser();
        $tenant = $this->makeTenant();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $this->attachToTenant($member, $tenant, 'student');
        $this->attachToTenant($other, $tenant, 'student');
        $this->attachSubscription($tenant);

        $course = $this->makeCourse($tenant);
        $this->enroll($tenant, $member, $course);
        $this->enroll($tenant, $other, $course);

        $group = CourseGroup::create([
            'id' => UuidV7::generate(),
            'tenant_id' => $tenant->id,
            'course_id' => $course->id,
            'name' => 'شعبة أ',
            'sort_order' => 0,
            'is_active' => true,
        ]);
        $group->members()->attach($member->id);

        $id = $this->uploadPdf($teacher, $tenant)->json('file.id');
        $this->putJson('/api/v1/library/files/'.$id.'/groups', ['group_ids' => [$group->id]], $this->authHeaders($teacher, $tenant))->assertOk();

        $this->getJson('/api/v1/library/files', $this->authHeaders($member, $tenant))
            ->assertOk()->assertJsonCount(1, 'files');

        $this->getJson('/api/v1/library/files', $this->authHeaders($other, $tenant))
            ->assertOk()->assertJsonCount(0, 'files');
    }

    public function test_the_library_is_tenant_isolated(): void
    {
        Storage::fake('local');

        $teacherA = $this->makeUser();
        $teacherB = $this->makeUser();
        $tenantA = $this->makeTenant();
        $tenantB = $this->makeTenant();
        $this->attachToTenant($teacherA, $tenantA, 'teacher');
        $this->attachToTenant($teacherB, $tenantB, 'teacher');
        $this->attachSubscription($tenantA);
        $this->attachSubscription($tenantB);

        $id = $this->uploadPdf($teacherA, $tenantA)->json('file.id');

        // Tenant B cannot see nor fetch tenant A's document.
        $this->getJson('/api/v1/library/files', $this->authHeaders($teacherB, $tenantB))
            ->assertOk()->assertJsonCount(0, 'files');

        $this->getJson('/api/v1/library/files/'.$id.'/ticket', $this->authHeaders($teacherB, $tenantB))
            ->assertStatus(404);
    }

    // ─── Serving & protection ───────────────────────────────────────

    public function test_streaming_a_library_file_requires_a_valid_token(): void
    {
        Storage::fake('local');

        $teacher = $this->makeUser();
        $tenant = $this->makeTenant();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $this->attachSubscription($tenant);

        $id = $this->uploadPdf($teacher, $tenant)->json('file.id');

        $this->get('/api/v1/library/files/'.$id.'/file?mode=inline&token=bogus')->assertStatus(403);

        $token = app(FileProtectionService::class)->signLibrary($id, $teacher->id);
        $res = $this->get('/api/v1/library/files/'.$id.'/file?mode=inline&token='.$token);

        $res->assertOk();
        $this->assertStringContainsString('inline', (string) $res->headers->get('Content-Disposition'));
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
        $this->assertSame('nosniff', $res->headers->get('X-Content-Type-Options'));
    }

    public function test_a_library_file_supports_http_range_for_progressive_rendering(): void
    {
        Storage::fake('local');

        $teacher = $this->makeUser();
        $tenant = $this->makeTenant();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $this->attachSubscription($tenant);

        $id = $this->uploadPdf($teacher, $tenant)->json('file.id');
        $token = app(FileProtectionService::class)->signLibrary($id, $teacher->id);
        $url = '/api/v1/library/files/'.$id.'/file?mode=inline&token='.$token;

        $full = $this->get($url);
        $full->assertOk();
        $this->assertSame('bytes', $full->headers->get('Accept-Ranges'));

        $size = strlen($this->pdfContent());
        $partial = $this->get($url, ['Range' => 'bytes=0-3']);
        $partial->assertStatus(206);
        $this->assertSame('bytes 0-3/'.$size, $partial->headers->get('Content-Range'));
    }

    public function test_downloads_are_hidden_by_default_and_shown_when_enabled(): void
    {
        Storage::fake('local');

        $teacher = $this->makeUser();
        $tenant = $this->makeTenant();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $this->attachSubscription($tenant);
        TenantSetting::create(['id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'file_downloads_enabled' => true]);

        $id = $this->uploadPdf($teacher, $tenant)->json('file.id');

        // is_downloadable defaults to false → no attachment URL.
        $this->getJson('/api/v1/library/files/'.$id.'/ticket', $this->authHeaders($teacher, $tenant))
            ->assertOk()
            ->assertJsonPath('is_downloadable', false)
            ->assertJsonPath('download_url', null);

        $this->putJson('/api/v1/library/files/'.$id, ['is_downloadable' => true], $this->authHeaders($teacher, $tenant))->assertOk();

        $res = $this->getJson('/api/v1/library/files/'.$id.'/ticket', $this->authHeaders($teacher, $tenant));
        $res->assertOk()->assertJsonPath('is_downloadable', true);
        $this->assertStringContainsString('mode=attachment', (string) $res->json('download_url'));
    }

    public function test_storage_accounting_counts_a_shared_file_once(): void
    {
        Storage::fake('local');

        $teacher = $this->makeUser();
        $tenant = $this->makeTenant();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $this->attachSubscription($tenant);

        $course = $this->makeCourse($tenant);
        $lessonA = $this->makeLesson($tenant, $course);
        $lessonB = $this->makeLesson($tenant, $course);

        $id = $this->uploadPdf($teacher, $tenant)->json('file.id');
        $size = (int) LibraryFile::find($id)->size_bytes;

        $this->postJson('/api/v1/lessons/'.$lessonA->id.'/library-files', ['file_ids' => [$id]], $this->authHeaders($teacher, $tenant))->assertOk();
        $this->postJson('/api/v1/lessons/'.$lessonB->id.'/library-files', ['file_ids' => [$id]], $this->authHeaders($teacher, $tenant))->assertOk();

        $this->assertSame($size, app(UsageService::class)->storageBytes($tenant->id));
    }

    // ─── Folders (المجلدات) ─────────────────────────────────────────

    public function test_uploading_under_a_category_registers_a_folder_with_a_count(): void
    {
        Storage::fake('local');

        $teacher = $this->makeUser();
        $tenant = $this->makeTenant();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $this->attachSubscription($tenant);

        $this->uploadPdf($teacher, $tenant, 'a.pdf', ['category' => 'دوسيات']);
        $this->uploadPdf($teacher, $tenant, 'b.pdf', ['category' => 'دوسيات']);

        $res = $this->getJson('/api/v1/library/folders', $this->authHeaders($teacher, $tenant));
        $res->assertOk();
        $folders = collect($res->json('folders'));
        $folder = $folders->firstWhere('name', 'دوسيات');
        $this->assertNotNull($folder);
        $this->assertSame(2, $folder['files_count']);
    }

    public function test_a_teacher_can_create_an_empty_folder(): void
    {
        Storage::fake('local');

        $teacher = $this->makeUser();
        $tenant = $this->makeTenant();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $this->attachSubscription($tenant);

        $this->postJson('/api/v1/library/folders', ['name' => 'إجابات نموذجية'], $this->authHeaders($teacher, $tenant))
            ->assertStatus(201)
            ->assertJsonPath('folder.name', 'إجابات نموذجية')
            ->assertJsonPath('folder.files_count', 0);

        $this->getJson('/api/v1/library/folders', $this->authHeaders($teacher, $tenant))
            ->assertOk()->assertJsonFragment(['name' => 'إجابات نموذجية']);
    }

    public function test_a_duplicate_folder_name_is_rejected(): void
    {
        Storage::fake('local');

        $teacher = $this->makeUser();
        $tenant = $this->makeTenant();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $this->attachSubscription($tenant);

        $this->postJson('/api/v1/library/folders', ['name' => 'دوسيات'], $this->authHeaders($teacher, $tenant))->assertStatus(201);
        $this->postJson('/api/v1/library/folders', ['name' => 'دوسيات'], $this->authHeaders($teacher, $tenant))->assertStatus(422);
    }

    public function test_renaming_a_folder_moves_its_files(): void
    {
        Storage::fake('local');

        $teacher = $this->makeUser();
        $tenant = $this->makeTenant();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $this->attachSubscription($tenant);

        $fileId = $this->uploadPdf($teacher, $tenant, 'a.pdf', ['category' => 'قديم'])->json('file.id');
        $folderId = collect($this->getJson('/api/v1/library/folders', $this->authHeaders($teacher, $tenant))->json('folders'))
            ->firstWhere('name', 'قديم')['id'];

        $this->putJson('/api/v1/library/folders/'.$folderId, ['name' => 'جديد'], $this->authHeaders($teacher, $tenant))
            ->assertOk()->assertJsonPath('folder.name', 'جديد');

        $this->assertSame('جديد', LibraryFile::find($fileId)->category);
    }

    public function test_deleting_a_folder_keeps_its_files_uncategorised(): void
    {
        Storage::fake('local');

        $teacher = $this->makeUser();
        $tenant = $this->makeTenant();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $this->attachSubscription($tenant);

        $fileId = $this->uploadPdf($teacher, $tenant, 'a.pdf', ['category' => 'مؤقت'])->json('file.id');
        $folderId = collect($this->getJson('/api/v1/library/folders', $this->authHeaders($teacher, $tenant))->json('folders'))
            ->firstWhere('name', 'مؤقت')['id'];

        $this->deleteJson('/api/v1/library/folders/'.$folderId, [], $this->authHeaders($teacher, $tenant))->assertOk();

        // The document survives; only its folder tag is cleared.
        $this->assertNull(LibraryFile::find($fileId)->category);
        $this->getJson('/api/v1/library/folders', $this->authHeaders($teacher, $tenant))
            ->assertOk()->assertJsonMissing(['name' => 'مؤقت']);
    }

    public function test_a_student_cannot_manage_folders_and_sees_only_their_categories(): void
    {
        Storage::fake('local');

        $teacher = $this->makeUser();
        $student = $this->makeUser();
        $tenant = $this->makeTenant();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $this->attachToTenant($student, $tenant, 'student');
        $this->attachSubscription($tenant);

        $course = $this->makeCourse($tenant);
        $this->enroll($tenant, $student, $course);

        $shared = $this->uploadPdf($teacher, $tenant, 'a.pdf', ['category' => 'دوسيات'])->json('file.id');
        $this->putJson('/api/v1/library/files/'.$shared, ['course_ids' => [$course->id]], $this->authHeaders($teacher, $tenant))->assertOk();
        // A private file in another folder the student must not see.
        $this->uploadPdf($teacher, $tenant, 'b.pdf', ['category' => 'خاص']);

        $this->postJson('/api/v1/library/folders', ['name' => 'منع'], $this->authHeaders($student, $tenant))->assertStatus(403);

        $names = collect($this->getJson('/api/v1/library/folders', $this->authHeaders($student, $tenant))->json('folders'))->pluck('name');
        $this->assertTrue($names->contains('دوسيات'));
        $this->assertFalse($names->contains('خاص'));
    }

    public function test_folders_are_tenant_isolated(): void
    {
        Storage::fake('local');

        $teacherA = $this->makeUser();
        $teacherB = $this->makeUser();
        $tenantA = $this->makeTenant();
        $tenantB = $this->makeTenant();
        $this->attachToTenant($teacherA, $tenantA, 'teacher');
        $this->attachToTenant($teacherB, $tenantB, 'teacher');
        $this->attachSubscription($tenantA);
        $this->attachSubscription($tenantB);

        $this->uploadPdf($teacherA, $tenantA, 'a.pdf', ['category' => 'دوسيات']);

        $names = collect($this->getJson('/api/v1/library/folders', $this->authHeaders($teacherB, $tenantB))->json('folders'))->pluck('name');
        $this->assertFalse($names->contains('دوسيات'));
    }

    public function test_the_raw_storage_path_is_never_exposed(): void
    {
        Storage::fake('local');

        $teacher = $this->makeUser();
        $tenant = $this->makeTenant();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $this->attachSubscription($tenant);

        $res = $this->uploadPdf($teacher, $tenant);
        $path = LibraryFile::first()->storage_path;

        $this->assertStringNotContainsString($path, $res->getContent());

        $list = $this->getJson('/api/v1/library/files', $this->authHeaders($teacher, $tenant));
        $this->assertStringNotContainsString($path, $list->getContent());
    }
}
