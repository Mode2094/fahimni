<?php

use App\Plans\EntitlementReconciler;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * Repair stale per-account feature overrides.
 *
 * A per-account override is an exception tied to the plan it was created
 * against. When an account moved to a different plan, an override that granted
 * LESS than the new plan was left in place and kept capping the account below
 * what it pays for. The reported case: a teacher on the Professional plan had
 * `exams_limit` raised to 200 by support; the account was then upgraded to a
 * plan granting `unlimited`, but the stale `200` survived and blocked the
 * teacher at 200 exams while the UI told them to upgrade.
 *
 * This migration removes every override that no longer raises a limit above the
 * account's current plan (see EntitlementReconciler). Overrides that still grant
 * more — support comps and raised caps — are preserved, as is all tenant
 * content, money, subscription and plan data.
 *
 * The PlanEngine also refuses, at read time, to let a finite override cap an
 * `unlimited` plan, so behaviour is already correct even if this cleanup is
 * skipped; the migration keeps the stored records truthful.
 */
return new class extends Migration
{
    public function up(): void
    {
        try {
            $removed = app(EntitlementReconciler::class)->reconcileAll();

            if ($removed > 0) {
                Log::warning('Reconciled stale tenant feature overrides.', ['removed' => $removed]);
            }
        } catch (\Throwable $e) {
            // Never fail a deploy for a best-effort data repair: the read-time
            // guard protects behaviour, and `plans:reconcile-overrides` can be
            // re-run on demand.
            Log::warning('Stale feature-override reconciliation failed.', ['error' => $e->getMessage()]);
        }
    }

    public function down(): void
    {
        // A removed stale exception cannot be reconstructed — and re-adding it
        // would reintroduce the defect. No-op.
    }
};
