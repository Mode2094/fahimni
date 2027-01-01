<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\CourseGroup;
use App\Models\Lesson;
use App\Models\LibraryFile;
use App\Models\LibraryFolder;
use App\Models\TenantSetting;
use App\Models\User;
use App\Plans\QuotaService;
use App\Services\FileProtectionService;
use App\Support\StoragePathGuard;
use App\Support\UploadValidator;
use App\Traits\AuthorizesTenantAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\Uid\UuidV7;

/**
 * The independent document library («المكتبة»).
 *
 * Teacher endpoints manage the tenant's documents (upload many, categorise,
 * rename, move, share to courses/groups, attach to lessons, delete). Everything
 * a student can retrieve is gated by FileProtectionService, and the served URL
 * is a short-lived HMAC token — the raw storage path never leaves the server.
 */
class LibraryFileController extends Controller
{
    use AuthorizesTenantAccess;

    /** Previewable, library-friendly types (the viewer renders these). */
    private const ALLOWED_MIMES = 'pdf,png,jpg,jpeg,webp';

    public function __construct(
        private readonly FileProtectionService $protection,
    ) {}

    // ─── Listing ────────────────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $staff = $this->isTenantStaff($request);

        $query = LibraryFile::query()->with(['courses:id,title', 'groups:id,name,course_id']);

        if (! $staff) {
            $query->visibleToStudent((string) $user->id);
        }

        if ($request->filled('q')) {
            // Postgres supports case-insensitive ILIKE; SQLite's LIKE is
            // already case-insensitive for ASCII, so both behave the same.
            $like = \Illuminate\Support\Facades\DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $q = '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $request->input('q')).'%';
            $query->where(function ($w) use ($q, $like) {
                $w->where('title', $like, $q)
                    ->orWhere('original_name', $like, $q)
                    ->orWhere('category', $like, $q);
            });
        }

        if ($request->filled('category')) {
            $query->where('category', $request->input('category'));
        }

        if ($request->filled('course_id')) {
            $query->whereHas('courses', fn ($c) => $c->where('courses.id', $request->input('course_id')));
        }

        $sort = match ($request->input('sort')) {
            'title' => 'title',
            'size' => 'size_bytes',
            default => 'created_at',
        };
        $dir = strtolower((string) $request->input('dir')) === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sort, $dir)->orderByDesc('created_at');

        $files = $query->get();

        return response()->json([
            'files' => $files->map(fn (LibraryFile $f) => $this->present($f, $staff))->values(),
            'can_manage' => $staff,
        ]);
    }

    public function categories(Request $request): JsonResponse
    {
        $staff = $this->isTenantStaff($request);

        $query = LibraryFile::query()->whereNotNull('category')->where('category', '!=', '');

        if (! $staff) {
            $query->visibleToStudent((string) $request->user()->id);
        }

        return response()->json([
            'categories' => $query->distinct()->orderBy('category')->pluck('category')->values(),
        ]);
    }

    // ─── Folders (مجلدات المكتبة) ──────────────────────────────────

    /**
     * Named folders. Staff get the tenant's real folders (legacy free-text
     * categories are folded in as folders the first time), each with a file
     * count. A student only ever sees the categories of files visible to them.
     */
    public function folders(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $tenantId = (string) $this->tenantId($request);

        if (! $this->isTenantStaff($request)) {
            $names = LibraryFile::query()->visibleToStudent((string) $user->id)
                ->whereNotNull('category')->where('category', '!=', '')
                ->distinct()->orderBy('category')->pluck('category');

            return response()->json([
                'folders' => $names->map(fn ($name) => [
                    'id' => $name, 'name' => $name, 'files_count' => null,
                ])->values(),
            ]);
        }

        // Promote every legacy category into a real folder row (idempotent).
        $legacy = LibraryFile::where('tenant_id', $tenantId)
            ->whereNotNull('category')->where('category', '!=', '')
            ->distinct()->pluck('category');
        foreach ($legacy as $name) {
            $this->ensureFolder($tenantId, $name);
        }

        $folders = LibraryFolder::where('tenant_id', $tenantId)
            ->orderBy('sort_order')->orderBy('name')->get();

        $counts = LibraryFile::where('tenant_id', $tenantId)
            ->whereNotNull('category')->where('category', '!=', '')
            ->selectRaw('category, count(*) as total')
            ->groupBy('category')->pluck('total', 'category');

        return response()->json([
            'folders' => $folders->map(fn (LibraryFolder $f) => [
                'id' => $f->id,
                'name' => $f->name,
                'files_count' => (int) ($counts[$f->name] ?? 0),
            ])->values(),
        ]);
    }

    public function storeFolder(Request $request): JsonResponse
    {
        $this->requireTenantStaff($request);

        $tenantId = (string) $this->tenantId($request);

        $name = trim((string) $request->validate(['name' => 'required|string|max:100'])['name']);

        if ($name === '') {
            return response()->json(['message' => 'Folder name is required.'], 422);
        }

        if (LibraryFolder::where('tenant_id', $tenantId)->where('name', $name)->exists()) {
            return response()->json(['message' => 'A folder with this name already exists.'], 422);
        }

        $folder = LibraryFolder::create([
            'id' => UuidV7::generate(),
            'tenant_id' => $tenantId,
            'name' => $name,
            'sort_order' => ((int) LibraryFolder::where('tenant_id', $tenantId)->max('sort_order')) + 1,
        ]);

        return response()->json([
            'folder' => ['id' => $folder->id, 'name' => $folder->name, 'files_count' => 0],
        ], 201);
    }

    public function updateFolder(Request $request, string $id): JsonResponse
    {
        $this->requireTenantStaff($request);

        $folder = LibraryFolder::findOrFail($id);
        $tenantId = (string) $folder->tenant_id;

        $name = trim((string) $request->validate(['name' => 'required|string|max:100'])['name']);

        if ($name === '') {
            return response()->json(['message' => 'Folder name is required.'], 422);
        }

        if ($name !== $folder->name && LibraryFolder::where('tenant_id', $tenantId)
            ->where('name', $name)->where('id', '!=', $folder->id)->exists()) {
            return response()->json(['message' => 'A folder with this name already exists.'], 422);
        }

        // Moving the files is a rename of their category, kept in one
        // transaction so a file is never left pointing at a gone folder name.
        \Illuminate\Support\Facades\DB::transaction(function () use ($folder, $tenantId, $name) {
            LibraryFile::where('tenant_id', $tenantId)->where('category', $folder->name)
                ->update(['category' => $name]);
            $folder->update(['name' => $name]);
        });

        return response()->json([
            'folder' => ['id' => $folder->id, 'name' => $folder->name, 'files_count' => null],
        ]);
    }

    public function destroyFolder(Request $request, string $id): JsonResponse
    {
        $this->requireTenantStaff($request);

        $folder = LibraryFolder::findOrFail($id);

        // Deleting a folder never deletes documents — they fall back to
        // uncategorised so nothing is lost by a rename/cleanup mistake.
        LibraryFile::where('tenant_id', $folder->tenant_id)->where('category', $folder->name)
            ->update(['category' => null]);
        $folder->delete();

        return response()->json(['message' => 'Folder deleted.']);
    }

    // ─── Management ─────────────────────────────────────────────────

    public function store(Request $request): JsonResponse
    {
        $this->requireTenantStaff($request);

        $tenantId = (string) $this->tenantId($request);

        $request->validate([
            'file' => 'required|file|max:102400|mimes:'.self::ALLOWED_MIMES,
            'title' => 'nullable|string|max:255',
            'category' => 'nullable|string|max:100',
        ]);

        $file = $request->file('file');

        try {
            UploadValidator::generic($file);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $extension = strtolower((string) $file->getClientOriginalExtension());

        // Plan enforcement: file + pdf count and storage (same gates as the
        // legacy lesson-file upload, so limits/accounting stay identical).
        $quota = app(QuotaService::class);
        $quota->assertCan($tenantId, 'files');

        if ($extension === 'pdf') {
            $quota->assertCan($tenantId, 'pdfs');
        }

        $quota->assertCan($tenantId, 'storage', (int) $file->getSize());

        $path = $file->store('library-files/'.$tenantId, 'local');

        $original = $file->getClientOriginalName();
        $title = trim((string) $request->input('title'));

        $libraryFile = LibraryFile::create([
            'id' => UuidV7::generate(),
            'tenant_id' => $tenantId,
            'uploaded_by' => $request->user()->id,
            'title' => $title !== '' ? $title : pathinfo($original, PATHINFO_FILENAME),
            'category' => $request->filled('category') ? trim((string) $request->input('category')) : null,
            'original_name' => $original,
            'storage_path' => $path,
            'mime_type' => $file->getMimeType(),
            'size_bytes' => (int) $file->getSize(),
            'extension' => $extension,
            'is_downloadable' => false,
            'metadata' => [],
        ]);

        // A typed folder name becomes a real folder so it survives empty.
        $this->ensureFolder($tenantId, $libraryFile->category);

        return response()->json([
            'file' => $this->present($libraryFile, true),
        ], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $this->requireTenantStaff($request);

        $libraryFile = LibraryFile::findOrFail($id);

        $data = $request->validate([
            'title' => 'sometimes|string|max:255',
            'category' => 'sometimes|nullable|string|max:100',
            'is_downloadable' => 'sometimes|boolean',
            'course_ids' => 'sometimes|array',
            'course_ids.*' => 'uuid',
            'group_ids' => 'sometimes|array',
            'group_ids.*' => 'uuid',
        ]);

        $libraryFile->fill(collect($data)->only(['title', 'category', 'is_downloadable'])->all())->save();

        $tenantId = (string) $libraryFile->tenant_id;

        $this->ensureFolder($tenantId, $libraryFile->category);

        if ($request->has('course_ids')) {
            $ids = Course::where('tenant_id', $tenantId)->whereIn('id', (array) $data['course_ids'])->pluck('id');
            $libraryFile->courses()->sync($ids);
        }

        if ($request->has('group_ids')) {
            $ids = CourseGroup::where('tenant_id', $tenantId)->whereIn('id', (array) $data['group_ids'])->pluck('id');
            $libraryFile->groups()->sync($ids);
        }

        return response()->json(['file' => $this->present($libraryFile->fresh(), true)]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->requireTenantStaff($request);

        $libraryFile = LibraryFile::findOrFail($id);

        // Detach from every consumer first so no lesson keeps a dangling
        // reference; the stored object is kept (soft delete) for recoverability.
        $libraryFile->lessons()->detach();
        $libraryFile->courses()->detach();
        $libraryFile->groups()->detach();
        $libraryFile->delete();

        return response()->json(['message' => 'Library file deleted.']);
    }

    /**
     * Share a file with specific groups only (members see it), keeping any
     * explicit course shares that were already set.
     */
    public function assignGroups(Request $request, string $id): JsonResponse
    {
        $this->requireTenantStaff($request);

        $libraryFile = LibraryFile::findOrFail($id);

        $data = $request->validate([
            'group_ids' => 'present|array',
            'group_ids.*' => 'uuid',
        ]);

        $ids = CourseGroup::where('tenant_id', $libraryFile->tenant_id)
            ->whereIn('id', $data['group_ids'])
            ->pluck('id');

        $libraryFile->groups()->sync($ids);

        return response()->json(['file' => $this->present($libraryFile->fresh(), true)]);
    }

    // ─── Lesson attachments (many files per lesson) ─────────────────

    public function lessonFiles(Request $request, string $lesson): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $lessonModel = Lesson::findOrFail($lesson);
        $staff = $this->isTenantStaff($request);

        abort_unless(
            $staff || $this->protection->canAccess($lessonModel, $user),
            403,
        );

        $files = $lessonModel->libraryFiles()->orderByPivot('sort_order')->get();

        if (! $staff) {
            // Only surface documents the student can actually open, so the
            // player never renders a file that would 403 behind it.
            $files = $files
                ->filter(fn (LibraryFile $f) => $this->protection->canAccessLibraryFile($f, $user))
                ->values();
        }

        return response()->json([
            'files' => $files->map(fn (LibraryFile $f) => $this->present($f, $staff))->values(),
        ]);
    }

    public function attachLesson(Request $request, string $lesson): JsonResponse
    {
        $this->requireTenantStaff($request);

        $lessonModel = Lesson::findOrFail($lesson);

        $data = $request->validate([
            'file_ids' => 'required|array|min:1',
            'file_ids.*' => 'uuid',
        ]);

        $ids = LibraryFile::where('tenant_id', $lessonModel->tenant_id)
            ->whereIn('id', $data['file_ids'])
            ->pluck('id');

        // Attach without detaching: a lesson accumulates files instead of
        // replacing the previous attachment.
        $sorted = [];
        foreach ($ids->values() as $i => $fileId) {
            $sorted[$fileId] = ['sort_order' => $i];
        }

        $lessonModel->libraryFiles()->syncWithoutDetaching($sorted);

        return response()->json([
            'files' => $lessonModel->libraryFiles()->orderByPivot('sort_order')->get()
                ->map(fn (LibraryFile $f) => $this->present($f, true))->values(),
        ]);
    }

    public function detachLesson(Request $request, string $lesson, string $fileId): JsonResponse
    {
        $this->requireTenantStaff($request);

        $lessonModel = Lesson::findOrFail($lesson);
        $lessonModel->libraryFiles()->detach($fileId);

        return response()->json(['message' => 'Detached.']);
    }

    // ─── Serving ────────────────────────────────────────────────────

    /**
     * Authenticated: hand out short-lived signed URLs. `preview_url` is
     * inline-only (viewer), `download_url` an attachment and only when the
     * teacher enabled downloads and the tenant still allows them.
     */
    public function ticket(Request $request, string $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $file = LibraryFile::findOrFail($id);

        if (! $this->protection->canAccessLibraryFile($file, $user)) {
            return response()->json(['message' => 'No access to this file.'], 403);
        }

        $settings = TenantSetting::where('tenant_id', $file->tenant_id)->first();
        $downloadsEnabled = (bool) ($settings?->file_downloads_enabled ?? true);

        $previewable = $this->protection->isPreviewable((string) $file->extension);
        $downloadable = $downloadsEnabled && (bool) $file->is_downloadable;

        $previewUrl = $previewable
            ? $this->protection->libraryFileUrl($file, $user, FileProtectionService::DEFAULT_TTL, 'inline')
            : null;
        $downloadUrl = $downloadable
            ? $this->protection->libraryFileUrl($file, $user, FileProtectionService::DEFAULT_TTL, 'attachment')
            : null;

        return response()->json([
            'url' => $previewUrl ?? $downloadUrl,
            'preview_url' => $previewUrl,
            'download_url' => $downloadUrl,
            'previewable' => $previewable,
            'is_downloadable' => $downloadable,
        ]);
    }

    /**
     * Token endpoint consumed by the PDF.js fetch / <img> / <a> (no
     * Authorization header). Verifies the signed token, re-checks access,
     * guards the path and streams the file.
     */
    public function download(Request $request, string $id): BinaryFileResponse|JsonResponse
    {
        $file = LibraryFile::withoutTenant()->findOrFail($id);

        $user = $this->protection->resolveUserFromLibraryToken((string) $request->query('token', ''), $file);

        if (! $user) {
            return response()->json(['message' => 'Invalid or expired file token.'], 403);
        }

        if (! $this->protection->canAccessLibraryFile($file, $user)) {
            return response()->json(['message' => 'No access to this file.'], 403);
        }

        if (! StoragePathGuard::isSafe($file->storage_path, ['library-files'])) {
            return response()->json(['message' => 'Invalid file path.'], 404);
        }

        if (! str_starts_with((string) $file->storage_path, 'library-files/'.$file->tenant_id.'/')) {
            return response()->json(['message' => 'Invalid file path.'], 404);
        }

        $settings = TenantSetting::where('tenant_id', $file->tenant_id)->first();
        $downloadsEnabled = (bool) ($settings?->file_downloads_enabled ?? true);

        $previewable = $this->protection->isPreviewable((string) $file->extension);
        $downloadable = $downloadsEnabled && (bool) $file->is_downloadable;

        switch ($request->query('mode')) {
            case 'inline':
                if (! $previewable) {
                    return response()->json(['message' => 'This file type cannot be previewed.'], 403);
                }
                $disposition = 'inline';
                break;

            case 'attachment':
                if (! $downloadable) {
                    return response()->json(['message' => 'Downloads are disabled for this file.'], 403);
                }
                $disposition = 'attachment';
                break;

            default:
                if ($downloadable) {
                    $disposition = 'attachment';
                } elseif ($previewable) {
                    $disposition = 'inline';
                } else {
                    return response()->json(['message' => 'This file cannot be viewed or downloaded.'], 403);
                }
        }

        $disk = Storage::disk('local');

        if (! $disk->exists($file->storage_path)) {
            return response()->json(['message' => 'File missing.'], 404);
        }

        $name = $file->original_name ?? basename($file->storage_path);

        return response()->file($disk->path($file->storage_path), [
            'Content-Disposition' => $disposition.'; filename="'.rawurlencode($name).'"',
            'Content-Type' => $this->resolveMimeType($file),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function resolveMimeType(LibraryFile $file): string
    {
        $mime = (string) ($file->mime_type ?? '');

        if ($mime !== '' && $mime !== 'application/octet-stream') {
            return $mime;
        }

        return match (strtolower((string) $file->extension)) {
            'pdf' => 'application/pdf',
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            default => $mime !== '' ? $mime : 'application/octet-stream',
        };
    }

    /** Idempotently register a folder name for a tenant (no-op when blank). */
    private function ensureFolder(string $tenantId, ?string $name): void
    {
        $name = trim((string) $name);

        if ($name === '') {
            return;
        }

        $folder = LibraryFolder::where('tenant_id', $tenantId)->where('name', $name)->first();

        if (! $folder) {
            LibraryFolder::create([
                'id' => UuidV7::generate(),
                'tenant_id' => $tenantId,
                'name' => $name,
                'sort_order' => ((int) LibraryFolder::where('tenant_id', $tenantId)->max('sort_order')) + 1,
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function present(LibraryFile $file, bool $staff): array
    {
        if ($staff) {
            $file->loadMissing(['courses:id,title', 'groups:id,name,course_id']);
        }

        return [
            'id' => $file->id,
            'title' => $file->title,
            'category' => $file->category,
            'original_name' => $file->original_name,
            'extension' => $file->extension,
            'mime_type' => $file->mime_type,
            'size_bytes' => $file->size_bytes,
            'is_downloadable' => (bool) $file->is_downloadable,
            'previewable' => $this->protection->isPreviewable((string) $file->extension),
            'created_at' => $file->created_at?->toIso8601String(),
            // Ticket endpoint — the viewer fetches signed URLs from here.
            'url' => '/library/files/'.$file->id.'/ticket',
            // Management metadata only for staff (students don't need the
            // sharing graph, and it must not leak group names to peers).
            'course_ids' => $staff ? $file->courses->pluck('id')->values() : null,
            'group_ids' => $staff ? $file->groups->pluck('id')->values() : null,
            'courses' => $staff ? $file->courses->map(fn ($c) => ['id' => $c->id, 'title' => $c->title])->values() : null,
            'groups' => $staff ? $file->groups->map(fn ($g) => ['id' => $g->id, 'name' => $g->name])->values() : null,
        ];
    }
}
