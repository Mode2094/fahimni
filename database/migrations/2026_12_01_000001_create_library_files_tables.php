<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Independent PDF/document library («المكتبة»).
 *
 * A `library_files` row is the ONE stored object for a document. It is
 * attached to courses / student groups / lessons through pivots, so the same
 * PDF can be reused across many lessons and courses without duplicating bytes
 * on disk (storage is charged once — see UsageService).
 *
 * This is additive: existing lesson `file_contents` rows keep working through
 * their own legacy endpoints and are never rewritten by this feature.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('library_files', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('uploaded_by')->nullable();
            $table->string('title');
            $table->string('category', 100)->nullable();
            $table->string('original_name');
            $table->string('storage_path', 500);
            $table->string('mime_type')->nullable();
            $table->bigInteger('size_bytes')->default(0);
            $table->string('extension', 20)->nullable();
            $table->boolean('is_downloadable')->default(false);
            $table->jsonb('metadata')->nullable();
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->index(['tenant_id', 'category']);
            $table->index(['tenant_id', 'created_at']);
            $table->index('extension');
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('uploaded_by')->references('id')->on('users')->nullOnDelete();
        });

        // Shared with an explicit course → visible to every enrolled student.
        Schema::create('library_file_course', function (Blueprint $table) {
            $table->uuid('library_file_id');
            $table->uuid('course_id');
            $table->timestampsTz();

            $table->primary(['library_file_id', 'course_id']);
            $table->index('course_id');
            $table->foreign('library_file_id')->references('id')->on('library_files')->cascadeOnDelete();
            $table->foreign('course_id')->references('id')->on('courses')->cascadeOnDelete();
        });

        // Shared with specific student groups → visible only to their members
        // (who must also be enrolled in the group's course).
        Schema::create('library_file_group', function (Blueprint $table) {
            $table->uuid('library_file_id');
            $table->uuid('course_group_id');
            $table->timestampsTz();

            $table->primary(['library_file_id', 'course_group_id']);
            $table->index('course_group_id');
            $table->foreign('library_file_id')->references('id')->on('library_files')->cascadeOnDelete();
            $table->foreign('course_group_id')->references('id')->on('course_groups')->cascadeOnDelete();
        });

        // Attached inside a lesson → the lesson shows every attached file
        // (multiple documents per lesson, nothing replaced).
        Schema::create('library_file_lesson', function (Blueprint $table) {
            $table->uuid('library_file_id');
            $table->uuid('lesson_id');
            $table->integer('sort_order')->default(0);
            $table->timestampsTz();

            $table->primary(['library_file_id', 'lesson_id']);
            $table->index('lesson_id');
            $table->foreign('library_file_id')->references('id')->on('library_files')->cascadeOnDelete();
            $table->foreign('lesson_id')->references('id')->on('lessons')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('library_file_lesson');
        Schema::dropIfExists('library_file_group');
        Schema::dropIfExists('library_file_course');
        Schema::dropIfExists('library_files');
    }
};
