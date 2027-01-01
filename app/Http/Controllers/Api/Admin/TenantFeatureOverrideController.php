<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\PlanFeature;
use App\Models\Tenant;
use App\Models\TenantFeatureOverride;
use App\Plans\EntitlementOverrides;
use App\Plans\PlanEngine;
use App\Plans\SubscriptionState;
use App\Support\AuditLogger;
use App\Support\FeatureCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Super-Admin per-account feature overrides.
 *
 * Lets support raise a single limit (or comp a feature) for ONE account without
 * editing the shared plan — the change PlanEngine merges over the plan's own
 * features. Every route is behind the `admin` middleware (super admin only).
 *
 * The tenant is addressed by id: a Super Admin acts platform-wide, so there is
 * no tenant context to resolve it from.
 */
class TenantFeatureOverrideController extends Controller
{
    public function index(string $tenant): JsonResponse
    {
        Tenant::findOrFail($tenant);

        $overrides = TenantFeatureOverride::withoutTenant()
            ->where('tenant_id', $tenant)
            ->orderBy('feature_key')
            ->get(['feature_key', 'feature_value'])
            ->map(fn (TenantFeatureOverride $o) => [
                'feature_key' => $o->feature_key,
                'feature_value' => $o->feature_value,
            ]);

        return response()->json(['overrides' => $overrides]);
    }

    /**
     * Set (or replace) the override for one feature key on this account.
     */
    public function set(Request $request, string $tenant): JsonResponse
    {
        Tenant::findOrFail($tenant);

        $data = $request->validate([
            'feature_key' => ['required', 'string', 'max:100'],
            'feature_value' => ['required', 'string', 'max:255'],
        ]);

        $catalog = collect(FeatureCatalog::all())->keyBy('key');
        $feature = $catalog->get($data['feature_key']);

        if (! $feature) {
            return response()->json([
                'message' => 'Unknown feature key.',
            ], 422);
        }

        // "Unlimited" must be genuinely unlimited: never let support store a
        // finite cap on top of a plan that grants `unlimited`. Such a value is
        // never a legitimate exception — it is the stale-override defect that
        // capped an upgraded account below its own plan.
        $planValue = $this->planFeatureValue($tenant, $data['feature_key']);

        if (EntitlementOverrides::violatesUnlimited($planValue, $data['feature_value'])) {
            return response()->json([
                'message' => 'هذه الخطة تمنح هذا العنصر بلا حدود، ولا يمكن تحديد سقف رقمي أقل له. أزل الحد من الخطة أو اختر قيمة "unlimited".',
                'plan_value' => $planValue,
            ], 422);
        }

        $override = TenantFeatureOverride::withoutTenant()->updateOrCreate(
            ['tenant_id' => $tenant, 'feature_key' => $data['feature_key']],
            ['feature_value' => $data['feature_value']],
        );

        // The plan snapshot is cached by a global version key: bump it so this
        // account (and every consumer of its snapshot) picks up the new value
        // on the next read instead of after the 300s TTL.
        PlanEngine::bumpVersion();

        AuditLogger::log(
            $request,
            'tenant.feature_override.set',
            TenantFeatureOverride::class,
            $override->id,
            ['feature_key' => $override->feature_key, 'feature_value' => $override->feature_value],
            $tenant,
        );

        return response()->json([
            'override' => [
                'feature_key' => $override->feature_key,
                'feature_value' => $override->feature_value,
            ],
        ]);
    }

    /**
     * Remove an override so the account falls back to its plan's value.
     */
    public function clear(Request $request, string $tenant, string $featureKey): JsonResponse
    {
        Tenant::findOrFail($tenant);

        $deleted = TenantFeatureOverride::withoutTenant()
            ->where('tenant_id', $tenant)
            ->where('feature_key', $featureKey)
            ->delete();

        if ($deleted) {
            PlanEngine::bumpVersion();

            AuditLogger::log(
                $request,
                'tenant.feature_override.clear',
                TenantFeatureOverride::class,
                null,
                ['feature_key' => $featureKey],
                $tenant,
            );
        }

        return response()->json(['deleted' => $deleted > 0]);
    }

    /**
     * The plan's own value for a feature key on this tenant's effective plan,
     * or null when the tenant has no plan (the key is unset → a comp).
     */
    private function planFeatureValue(string $tenantId, string $featureKey): ?string
    {
        $planId = SubscriptionState::make()->resolve($tenantId)['plan_id'] ?? null;

        if (! $planId) {
            return null;
        }

        $value = PlanFeature::where('plan_id', $planId)
            ->where('feature_key', $featureKey)
            ->value('feature_value');

        return $value === null ? null : (string) $value;
    }
}
