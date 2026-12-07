<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Named folders inside the document library («المكتبة»).
 *
 * A folder is a teacher-named grouping such as «دوسيات» or «إجابات». A file
 * belongs to a folder through its existing `category` value (folder name), so
 * no bytes move and the legacy category filter keeps working — the folder
 * table only adds an existence/rename/delete anchor plus empty folders.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('library_folders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('name', 100);
            $table->integer('sort_order')->default(0);
            $table->timestampsTz();

            $table->unique(['tenant_id', 'name']);
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('library_folders');
    }
};
