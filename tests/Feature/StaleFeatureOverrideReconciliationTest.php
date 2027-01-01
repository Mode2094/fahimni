<?php

namespace Tests\Feature;

use App\Models\PlanFeature;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantFeatureOverride;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Plans\EntitlementReconciler;
use App\Plans\PlanEngine;
use App\Plans\QuotaService;
use Illuminate\Support\Str;

/**
 * Regression tests for the "stale per-account override" defect.
 *
 * Support raised `exams_limit` to 200 for an account on a plan whose cap was 50.
 * The account was then upgraded to a plan granting `unlimited`, but the stored
 * exception survived and kept capping it at 200 — while the UI told the teacher
 * to upgrade a plan they already had the top tier of.
 *
 * Two guarantees under test:
 *   1. An `unlimited` plan entitlement is genuinely unlimited: no finite
 *      override may cap it — at read time or at the admin write path.
 *   2. A plan change retires any exception that no longer grants more than the
 *      new plan, so a stale cap cannot survive an upgrade.
 * Everything else about overrides (raising a finite cap, comps, intentional
 * same-plan clamps, tenant isolation) is preserved.
 */
class StaleFeatureOverrideReconciliationTest extends TenantTestCase
{
    private function superAdmin(): User
    {
        $user = $this->makeUser();
        $user->forceFill(['is_super_admin' => true, 'is_active' => true])->save();

        return $user;
    }

    private function makePlan(array $features): SubscriptionPlan
    {
        $plan = SubscriptionPlan::create([
            'id' => (string) Str::uuid(),
            'name' => 'Plan '.Str::random(5),
            'slug' => 'plan-'.Str::random(6),
            'monthly_price' => 59.00,
            'yearly_price' => 590.00,
            'currency' => 'USD',
            'trial_days' => 7,
            'is_active' => true,
            'is_public' => true,
            'sort_order' => 0,
        ]);

        foreach ($features as $key => $value) {
            PlanFeature::create([
                'id' => (string) Str::uuid(),
                'plan_id' => $plan->id,
                'feature_key' => $key,
                'feature_value' => $value,
                'feature_type' => 'string',
                'sort_order' => 0,
            ]);
        }

        return $plan;
    }

    private function subscribe(Tenant $tenant, SubscriptionPlan $plan): TenantSubscription
    {
        return TenantSubscription::withoutTenant()->create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
            'auto_renew' => false,
        ]);
    }

    private function override(string $tenantId, string $key, string $value): void
    {
        TenantFeatureOverride::withoutTenant()->create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'feature_key' => $key,
            'feature_value' => $value,
        ]);
    }

    public function test_a_finite_override_cannot_cap_an_unlimited_plan(): void
    {
        $engine = app(PlanEngine::class);
        $quota = app(QuotaService::class);

        $tenant = $this->makeTenant();
        $plan = $this->makePlan(['exams_limit' => 'unlimited', 'courses_limit' => '20']);
        $this->subscribe($tenant, $plan);
        $this->override($tenant->id, 'exams_limit', '200');

        PlanEngine::bumpVersion();

        // The plan's `unlimited` wins over the stale finite exception.
        $this->assertTrue($engine->isUnlimited($tenant->id, 'exams_limit'));
        $this->assertNull($engine->limit($tenant->id, 'exams_limit'));

        // ... and enforcement agrees: creating another exam is never blocked.
        $quota->assertCan($tenant->id, 'exams');
        $this->assertTrue(true);
    }

    public function test_the_admin_api_rejects_a_finite_cap_on_an_unlimited_plan(): void
    {
        $tenant = $this->makeTenant();
        $plan = $this->makePlan(['exams_limit' => 'unlimited']);
        $this->subscribe($tenant, $plan);
        $admin = $this->superAdmin();

        $this->putJson("/api/v1/admin/tenants/{$tenant->id}/feature-overrides", [
            'feature_key' => 'exams_limit',
            'feature_value' => '200',
        ], $this->authHeaders($admin, $tenant))->assertStatus(422);

        $this->assertDatabaseCount('tenant_feature_overrides', 0);
    }

    public function test_the_admin_api_still_allows_raising_a_finite_limit(): void
    {
        $engine = app(PlanEngine::class);

        $tenant = $this->makeTenant();
        $plan = $this->makePlan(['exams_limit' => '50']);
        $this->subscribe($tenant, $plan);
        $admin = $this->superAdmin();

        $this->putJson("/api/v1/admin/tenants/{$tenant->id}/feature-overrides", [
            'feature_key' => 'exams_limit',
            'feature_value' => '200',
        ], $this->authHeaders($admin, $tenant))->assertOk();

        $this->assertSame('200', (string) $engine->value($tenant->id, 'exams_limit'));
    }

    public function test_an_intentional_clamp_on_a_finite_plan_is_still_honoured(): void
    {
        $engine = app(PlanEngine::class);

        $tenant = $this->makeTenant();
        $plan = $this->makePlan(['exams_limit' => '100']);
        $this->subscribe($tenant, $plan);
        $admin = $this->superAdmin();

        $this->putJson("/api/v1/admin/tenants/{$tenant->id}/feature-overrides", [
            'feature_key' => 'exams_limit',
            'feature_value' => '1',
        ], $this->authHeaders($admin, $tenant))->assertOk();

        // Same-plan clamp is a legitimate support action — preserved.
        $this->assertSame('1', (string) $engine->value($tenant->id, 'exams_limit'));
    }

    public function test_upgrading_the_plan_retires_a_stale_override(): void
    {
        $engine = app(PlanEngine::class);
        $reconciler = app(EntitlementReconciler::class);

        $tenant = $this->makeTenant();
        $lower = $this->makePlan(['exams_limit' => '50']);
        $this->subscribe($tenant, $lower);
        $this->override($tenant->id, 'exams_limit', '200');

        $higher = $this->makePlan(['exams_limit' => 'unlimited']);

        // Move the account up, as a manual admin upgrade / Freemius sync would.
        TenantSubscription::withoutTenant()->where('tenant_id', $tenant->id)
            ->update(['plan_id' => $higher->id]);
        PlanEngine::bumpVersion();

        $removed = $reconciler->reconcileTenant($tenant->id, $higher->id);

        $this->assertSame(1, $removed);
        $this->assertDatabaseCount('tenant_feature_overrides', 0);
        $this->assertTrue($engine->isUnlimited($tenant->id, 'exams_limit'));
    }

    public function test_reconciliation_keeps_an_override_the_plan_does_not_define(): void
    {
        $reconciler = app(EntitlementReconciler::class);

        $tenant = $this->makeTenant();
        $plan = $this->makePlan(['exams_limit' => 'unlimited']);
        $this->subscribe($tenant, $plan);

        // A comped feature absent from the plan: the exception is the only grant.
        $this->override($tenant->id, 'white_label', 'true');

        $removed = $reconciler->reconcileTenant($tenant->id, $plan->id);

        $this->assertSame(0, $removed);
        $this->assertDatabaseHas('tenant_feature_overrides', [
            'tenant_id' => $tenant->id,
            'feature_key' => 'white_label',
        ]);
    }

    public function test_reconciliation_is_isolated_to_the_target_account(): void
    {
        $reconciler = app(EntitlementReconciler::class);

        $tenantA = $this->makeTenant();
        $planA = $this->makePlan(['exams_limit' => 'unlimited']);
        $this->subscribe($tenantA, $planA);
        $this->override($tenantA->id, 'exams_limit', '200'); // stale

        $tenantB = $this->makeTenant();
        $planB = $this->makePlan(['exams_limit' => '50']);
        $this->subscribe($tenantB, $planB);
        $this->override($tenantB->id, 'exams_limit', '500'); // a valid raise

        $reconciler->reconcileTenant($tenantA->id, $planA->id);

        $this->assertDatabaseMissing('tenant_feature_overrides', ['tenant_id' => $tenantA->id]);
        $this->assertDatabaseHas('tenant_feature_overrides', [
            'tenant_id' => $tenantB->id,
            'feature_key' => 'exams_limit',
            'feature_value' => '500',
        ]);
    }

    public function test_the_reconcile_command_dry_run_reports_without_deleting(): void
    {
        $tenant = $this->makeTenant();
        $plan = $this->makePlan(['exams_limit' => 'unlimited']);
        $this->subscribe($tenant, $plan);
        $this->override($tenant->id, 'exams_limit', '200');

        $this->artisan('plans:reconcile-overrides', ['--dry-run' => true])
            ->assertExitCode(0);

        $this->assertDatabaseCount('tenant_feature_overrides', 1);

        $this->artisan('plans:reconcile-overrides')
            ->assertExitCode(0);

        $this->assertDatabaseCount('tenant_feature_overrides', 0);
    }
}
