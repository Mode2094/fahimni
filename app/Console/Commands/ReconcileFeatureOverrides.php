<?php

namespace App\Console\Commands;

use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Plans\EntitlementOverrides;
use App\Plans\EntitlementReconciler;
use App\Plans\SubscriptionState;
use Illuminate\Console\Command;

/**
 * plans:reconcile-overrides — أزل استثناءات الحدود القديمة التي لم تعد تمنح
 * المزيد فوق الخطة الحالية.
 *
 * A per-account override (`tenant_feature_overrides`) records an exception for
 * ONE account. It is tied to the plan it was created against, so when the
 * account moves to a different plan any exception that grants LESS than the new
 * plan is stale — e.g. `exams_limit = 200` written on a plan whose cap was 50,
 * left behind after an upgrade to an `unlimited` plan. Such a row silently caps
 * a customer below what they pay for.
 *
 * The PlanEngine already refuses to let a finite override cap an `unlimited`
 * plan, and every plan change retires stale exceptions. This command is the
 * audit/repair entry point: it reports (and with no `--dry-run`, removes) every
 * stale override across all accounts. Nothing else is touched — no tenant
 * content, money, subscription or plan row.
 */
class ReconcileFeatureOverrides extends Command
{
    protected $signature = 'plans:reconcile-overrides
        {--dry-run : اعرض ما سيُزال دون تنفيذ}
        {--tenant= : اقتصر على حساب واحد (id)}';

    protected $description = 'Audit and remove per-account feature overrides that no longer raise a limit above the account\'s current plan.';

    public function handle(EntitlementReconciler $reconciler): int
    {
        $tenantId = $this->option('tenant');

        if ($tenantId !== null && ! Tenant::find($tenantId)) {
            $this->error("لا يوجد حساب بهذا المعرّف: {$tenantId}");

            return self::FAILURE;
        }

        if ($tenantId !== null) {
            return $this->reconcileOne($reconciler, $tenantId);
        }

        return $this->reconcileAll($reconciler);
    }

    private function reconcileOne(EntitlementReconciler $reconciler, string $tenantId): int
    {
        $planId = SubscriptionState::make()->resolve($tenantId)['plan_id'] ?? null;
        $plan = $planId ? SubscriptionPlan::with('features')->find($planId) : null;

        if (! $plan) {
            $this->warn('هذا الحساب بلا خطة فعّالة — لا يوجد ما يُقارَن به.');

            return self::SUCCESS;
        }

        $planFeatures = $plan->features
            ->pluck('feature_value', 'feature_key')
            ->map(fn ($v) => (string) $v)
            ->all();

        $stale = $this->staleFor($tenantId, $planFeatures);

        $this->report($stale, $plan->name);

        if ($this->option('dry-run') || $stale === []) {
            return self::SUCCESS;
        }

        $removed = $reconciler->reconcileAgainst($tenantId, $planFeatures);
        $this->info("تمت إزالة {$removed} استثناء قديم.");

        return self::SUCCESS;
    }

    private function reconcileAll(EntitlementReconciler $reconciler): int
    {
        $stale = $reconciler->auditAll();

        $this->report($stale, null);

        if ($this->option('dry-run') || $stale === []) {
            return self::SUCCESS;
        }

        $removed = $reconciler->reconcileAll();
        $this->info("تمت إزالة {$removed} استثناء قديم عبر المنصة.");

        return self::SUCCESS;
    }

    /**
     * @param  list<array{tenant_id: string, plan_id: string, feature_key: string, plan_value: string, override_value: string, ids: list<string>}>  $stale
     */
    private function report(array $stale, ?string $planName): void
    {
        if ($stale === []) {
            $scope = $planName ? "الخطة ({$planName})" : 'كل الحسابات';
            $this->info("لا توجد استثناءات قديمة ضمن {$scope}.");

            return;
        }

        $this->warn('استثناءات قديمة تمنح أقل من الخطة الحالية ('.count($stale).'):');

        $this->table(
            ['tenant_id', 'feature_key', 'plan_value', 'override_value'],
            array_map(
                fn (array $row) => [$row['tenant_id'], $row['feature_key'], $row['plan_value'], $row['override_value']],
                $stale,
            ),
        );
    }

    /**
     * @param  array<string, string>  $planFeatures
     * @return list<array{tenant_id: string, plan_id: string, feature_key: string, plan_value: string, override_value: string, ids: list<string>}>
     */
    private function staleFor(string $tenantId, array $planFeatures): array
    {
        $overrides = \App\Models\TenantFeatureOverride::withoutTenant()
            ->where('tenant_id', $tenantId)
            ->get(['id', 'feature_key', 'feature_value']);

        $stale = [];

        foreach ($overrides as $override) {
            $planValue = $planFeatures[$override->feature_key] ?? null;

            if ($planValue === null) {
                continue;
            }

            if (! EntitlementOverrides::reduces((string) $planValue, (string) $override->feature_value)) {
                continue;
            }

            $stale[] = [
                'tenant_id' => $tenantId,
                'plan_id' => '',
                'feature_key' => (string) $override->feature_key,
                'plan_value' => (string) $planValue,
                'override_value' => (string) $override->feature_value,
                'ids' => [(string) $override->id],
            ];
        }

        return $stale;
    }
}
