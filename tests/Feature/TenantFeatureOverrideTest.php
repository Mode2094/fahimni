<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Exam;
use App\Models\User;
use App\Plans\Exceptions\QuotaExceededException;
use App\Plans\PlanEngine;
use App\Plans\QuotaService;
use Symfony\Component\Uid\UuidV7;

/**
 * Per-account feature overrides: support raises ONE limit for ONE account
 * without editing the shared plan. The override must be visible everywhere the
 * plan is read (PlanEngine snapshot, QuotaService gates and the dashboard) and
 * must never leak to another account on the same plan.
 */
class TenantFeatureOverrideTest extends TenantTestCase
{
    private function superAdmin(): User
    {
        $user = $this->makeUser();
        $user->forceFill(['is_super_admin' => true, 'is_active' => true])->save();

        return $user;
    }

    private function courseFor(string $tenantId, string $teacherId): Course
    {
        return Course::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenantId, 'teacher_id' => $teacherId,
            'title' => 'Calculus', 'slug' => 'calculus-'.UuidV7::generate(), 'is_published' => true,
        ]);
    }

    public function test_admin_raises_a_limit_for_one_account_only(): void
    {
        $engine = app(PlanEngine::class);

        $tenantA = $this->makeTenant();
        $this->attachSubscription($tenantA);
        $tenantB = $this->makeTenant();
        $this->attachSubscription($tenantB);

        $admin = $this->superAdmin();

        // Baseline: both accounts read their plan's limit.
        $this->assertSame('100', (string) $engine->value($tenantA->id, 'exams_limit'));

        $this->putJson("/api/v1/admin/tenants/{$tenantA->id}/feature-overrides", [
            'feature_key' => 'exams_limit',
            'feature_value' => '250',
        ], $this->authHeaders($admin, $tenantA))
            ->assertOk()
            ->assertJsonPath('override.feature_key', 'exams_limit')
            ->assertJsonPath('override.feature_value', '250');

        // Target account sees the override; the sibling account is untouched.
        $this->assertSame('250', (string) $engine->value($tenantA->id, 'exams_limit'));
        $this->assertSame('100', (string) $engine->value($tenantB->id, 'exams_limit'));

        // Clearing falls back to the plan value.
        $this->deleteJson("/api/v1/admin/tenants/{$tenantA->id}/feature-overrides/exams_limit", [], $this->authHeaders($admin, $tenantA))
            ->assertOk()
            ->assertJsonPath('deleted', true);
        $this->assertSame('100', (string) $engine->value($tenantA->id, 'exams_limit'));
    }

    public function test_the_override_is_enforced_by_the_quota_service(): void
    {
        $engine = app(PlanEngine::class);
        $quota = app(QuotaService::class);

        $tenant = $this->makeTenant();
        $this->attachSubscription($tenant);
        $teacher = $this->makeUser();
        $this->attachToTenant($teacher, $tenant, 'teacher');
        $admin = $this->superAdmin();

        $course = $this->courseFor($tenant->id, $teacher->id);

        Exam::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id, 'course_id' => $course->id,
            'title' => 'تمرين 1', 'pass_mark_percent' => 0, 'max_attempts' => 3,
            'is_published' => true, 'duration_minutes' => 10,
            'assessment_mode' => Exam::MODE_GRADED, 'sort_order' => 1, 'metadata' => [],
        ]);

        // Lower the cap to the current usage → the next exam is blocked.
        $this->putJson("/api/v1/admin/tenants/{$tenant->id}/feature-overrides", [
            'feature_key' => 'exams_limit',
            'feature_value' => '1',
        ], $this->authHeaders($admin, $tenant))->assertOk();

        // The dashboard reflects the effective limit, not the plan's 100.
        $this->assertSame(1, $quota->status($tenant->id)['exams']['limit']);

        $this->expectException(QuotaExceededException::class);
        $quota->assertCan($tenant->id, 'exams');
    }

    public function test_a_non_admin_cannot_set_an_override(): void
    {
        $tenant = $this->makeTenant();
        $this->attachSubscription($tenant);
        $teacher = $this->makeUser();
        $this->attachToTenant($teacher, $tenant, 'teacher');

        $this->putJson("/api/v1/admin/tenants/{$tenant->id}/feature-overrides", [
            'feature_key' => 'exams_limit',
            'feature_value' => 'unlimited',
        ], $this->authHeaders($teacher, $tenant))->assertStatus(403);

        $this->assertDatabaseCount('tenant_feature_overrides', 0);
    }

    public function test_an_unknown_feature_key_is_rejected(): void
    {
        $tenant = $this->makeTenant();
        $this->attachSubscription($tenant);
        $admin = $this->superAdmin();

        $this->putJson("/api/v1/admin/tenants/{$tenant->id}/feature-overrides", [
            'feature_key' => 'not_a_real_feature',
            'feature_value' => '1',
        ], $this->authHeaders($admin, $tenant))->assertStatus(422);

        $this->assertDatabaseCount('tenant_feature_overrides', 0);
    }
}
