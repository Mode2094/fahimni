<?php

use App\Models\Tenant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Completes the public contact-email scrub started in
 * `2026_12_01_000002_scrub_duplicated_public_contact_email`.
 *
 * That migration resolved the tenant through the `Tenant` model, which applies
 * the SoftDeletes global scope — so duplicates belonging to SOFT-DELETED
 * tenants were skipped. They are not publicly served today, but the private
 * address should still not sit in a public-facing config field (it would leak
 * again if the tenant were ever restored, or on a restore-to-staging drill).
 *
 * `withTrashed()` closes that gap. Idempotent and additive.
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

                    $loginEmail = trim((string) (Tenant::withTrashed()->whereKey($row->tenant_id)->value('email') ?? ''));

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
        // Irreversible by design: the removed value was a private address.
    }
};
