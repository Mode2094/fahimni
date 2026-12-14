<?php

use App\Models\Tenant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Privacy scrub: legacy rows stored the teacher's LOGIN email inside the
 * public `site_config.contact_email`, which is served on unauthenticated
 * public pages (`/public/{slug}` and the tenant's own domain).
 *
 * The controller now suppresses such duplicates defensively, but we also blank
 * the stored value so the private address is not persisted where it does not
 * belong. Only exact (case-insensitive) copies of the tenant login email are
 * removed — a genuinely different opted-in address is left untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('tenant_settings')
            ->whereNotNull('metadata')
            ->chunkById(200, function ($rows): void {
                foreach ($rows as $row) {
                    $metadata = is_string($row->metadata) ? json_decode($row->metadata, true) : $row->metadata;

                    if (! is_array($metadata)) {
                        continue;
                    }

                    $email = trim((string) ($metadata['site_config']['contact_email'] ?? ''));

                    if ($email === '') {
                        continue;
                    }

                    $loginEmail = trim((string) (Tenant::query()->whereKey($row->tenant_id)->value('email') ?? ''));

                    if ($loginEmail === '' || strcasecmp($email, $loginEmail) !== 0) {
                        continue;
                    }

                    $metadata['site_config']['contact_email'] = null;

                    DB::table('tenant_settings')
                        ->where('id', $row->id)
                        ->update(['metadata' => json_encode($metadata)]);
                }
            }, column: 'id');
    }

    public function down(): void
    {
        // Irreversible by design: the removed value was a private address that
        // must not be restored onto a public payload.
    }
};
