<?php

namespace App\Plans;

use App\Models\SubscriptionPlan;
use Illuminate\Support\Facades\DB;

/**
 * Reconciles per-account feature overrides against the account's current plan.
 *
 * `EntitlementOverrides` guarantees the `unlimited` invariant at read time. This
 * service additionally retires the *stale exception* class: an override is tied
 * to the plan it was created against, so when the account moves to a different
 * plan any override that would grant LESS than the new plan is removed. That is
 * how `exams_limit = 200` — written while an account was on a plan whose cap was
 * 50 — gets cleared when the account is upgraded to a plan granting
 * `unlimited`, instead of silently capping it.
 *
 *   - an override that RAISES a limit (comp / support exception) is kept;
 *   - an override for a key the plan does not define is kept (the exception is
 *     the only grant);
 *   - an override that LOWERS a limit is removed.
 *
 * It runs whenever a plan changes (manual admin operation, Freemius sync) and on
 * demand via `plans:reconcile-overrides`. Nothing here touches tenant content,
 * money, subscriptions or plans.
 */
final class EntitlementReconciler
{
    /**
     * Reconcile one tenant against a plan.
     *
     * @return int the number of stale overrides removed
     */
    public function reconcileTenant(string $tenantId, ?string $planId = null): int
    {
        $planFeatures = $this->planFeatures($planId ?? $this->effectivePlanId($tenantId));

        if ($planFeatures === []) {
            return 0;
        }

        return $this->reconcileAgainst($tenantId, $planFeatures);
    }

    /**
     * Reconcile every tenant that has at least one override.
     *
     * @return int the number of stale overrides removed
     */
    public function reconcileAll(): int
    {
        $removed = 0;

        foreach ($this->auditAll() as $entry) {
            $removed += $this->delete($entry['ids']);
        }

        return $removed;
    }

    /**
     * Non-destructive audit: every stored override that grants less than its
     * account's current plan. Used by the `--dry-run` report and by phone-home
     * checks. Never mutates anything.
     *
     * @return list<array{tenant_id: string, plan_id: string, feature_key: string, plan_value: string, override_value: string, ids: list<string>}>
     */
    public function auditAll(): array
    {
        $rows = DB::table('tenant_feature_overrides')
            ->orderBy('tenant_id')
            ->orderBy('feature_key')
            ->get(['id', 'tenant_id', 'feature_key', 'feature_value']);

        if ($rows->isEmpty()) {
            return [];
        }

        $planCache = [];
        $stale = [];

        foreach ($rows as $row) {
            $tenantId = (string) $row->tenant_id;

            if (! array_key_exists($tenantId, $planCache)) {
                $planId = $this->effectivePlanId($tenantId);
                $planCache[$tenantId] = [
                    'plan_id' => $planId,
                    'features' => $this->planFeatures($planId),
                ];
            }

            $planFeatures = $planCache[$tenantId]['features'];
            $planValue = $planFeatures[$row->feature_key] ?? null;

            if ($planValue === null) {
                continue;
            }

            if (! EntitlementOverrides::reduces((string) $planValue, (string) $row->feature_value)) {
                continue;
            }

            $stale[] = [
                'tenant_id' => $tenantId,
                'plan_id' => $planCache[$tenantId]['plan_id'] ?? '',
                'feature_key' => (string) $row->feature_key,
                'plan_value' => (string) $planValue,
                'override_value' => (string) $row->feature_value,
                'ids' => [(string) $row->id],
            ];
        }

        return $stale;
    }

    /**
     * Remove this tenant's overrides that reduce the given plan's features.
     *
     * @param  array<string, string>  $planFeatures
     * @return int the number of overrides removed
     */
    public function reconcileAgainst(string $tenantId, array $planFeatures): int
    {
        $staleIds = $this->staleIds($tenantId, $planFeatures);

        return $this->delete($staleIds);
    }

    /**
     * @param  array<string, string>  $planFeatures
     * @return list<string>
     */
    private function staleIds(string $tenantId, array $planFeatures): array
    {
        $staleIds = [];

        $overrides = DB::table('tenant_feature_overrides')
            ->where('tenant_id', $tenantId)
            ->get(['id', 'feature_key', 'feature_value']);

        foreach ($overrides as $override) {
            $planValue = $planFeatures[$override->feature_key] ?? null;

            // The plan does not define this key: the override is the only grant
            // (a comp) and must be kept.
            if ($planValue === null) {
                continue;
            }

            if (EntitlementOverrides::reduces((string) $planValue, (string) $override->feature_value)) {
                $staleIds[] = (string) $override->id;
            }
        }

        return $staleIds;
    }

    /**
     * @param  list<string>  $ids
     * @return int
     */
    private function delete(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        DB::table('tenant_feature_overrides')->whereIn('id', $ids)->delete();

        // The effective snapshot of at least one tenant changed — invalidate the
        // plan cache immediately. A momentarily unavailable cache must not break
        // the caller/migration: the next change bumps again.
        try {
            PlanEngine::bumpVersion();
        } catch (\Throwable) {
            // best-effort cache invalidation
        }

        return count($ids);
    }

    /**
     * @return array<string, string>
     */
    private function planFeatures(?string $planId): array
    {
        if (! $planId) {
            return [];
        }

        $plan = SubscriptionPlan::with('features')->find($planId);

        if (! $plan) {
            return [];
        }

        return $plan->features
            ->pluck('feature_value', 'feature_key')
            ->map(fn ($v) => (string) $v)
            ->all();
    }

    private function effectivePlanId(string $tenantId): ?string
    {
        $state = SubscriptionState::make()->resolve($tenantId);

        return $state['plan_id'] ?? null;
    }
}
