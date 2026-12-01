<?php

namespace Tests\Feature;

use App\Models\TenantSetting;
use App\Services\StudentAppService;
use Symfony\Component\Uid\UuidV7;

/**
 * Teacher login-email privacy.
 *
 * Contract: the login email is never part of any unauthenticated payload. The
 * public site (and the mobile teacher-code context) publish a contact email
 * ONLY when the teacher explicitly opted in; they never fall back to the login
 * address. The authenticated owner still sees their own email.
 */
class TeacherEmailPrivacyTest extends TenantTestCase
{
    private function setSiteConfig(string $tenantId, array $siteConfig): void
    {
        TenantSetting::create([
            'id' => UuidV7::generate(),
            'tenant_id' => $tenantId,
            'metadata' => ['site_config' => $siteConfig],
        ]);
    }

    public function test_the_public_teacher_site_never_exposes_the_login_email(): void
    {
        $tenant = $this->makeTenant();

        $res = $this->getJson('/api/v1/public/'.$tenant->slug);

        $res->assertOk();
        $this->assertStringNotContainsString($tenant->email, $res->getContent());
        $this->assertArrayNotHasKey('email', $res->json('site'));
        $res->assertJsonPath('site.site_config.contact_email', null);
    }

    public function test_an_opted_in_contact_email_is_published_instead(): void
    {
        $tenant = $this->makeTenant();
        $this->setSiteConfig($tenant->id, ['contact_email' => 'hello@academy.test']);

        $res = $this->getJson('/api/v1/public/'.$tenant->slug);

        $res->assertOk()
            ->assertJsonPath('site.site_config.contact_email', 'hello@academy.test');
        $this->assertStringNotContainsString($tenant->email, $res->getContent());
    }

    public function test_an_invalid_contact_email_falls_back_to_nothing_not_the_login_email(): void
    {
        $tenant = $this->makeTenant();
        $this->setSiteConfig($tenant->id, ['contact_email' => 'not-an-email']);

        $res = $this->getJson('/api/v1/public/'.$tenant->slug);

        $res->assertOk()->assertJsonPath('site.site_config.contact_email', null);
        $this->assertStringNotContainsString($tenant->email, $res->getContent());
    }

    public function test_the_mobile_teacher_context_does_not_leak_the_login_email(): void
    {
        $tenant = $this->makeTenant();

        $context = app(StudentAppService::class)->appContext($tenant);

        $this->assertArrayNotHasKey('email', $context['site']);
        $this->assertStringNotContainsString($tenant->email, (string) json_encode($context));
    }

    public function test_the_authenticated_owner_still_sees_their_own_email(): void
    {
        $user = $this->makeUser(['email' => 'owner@academy.test']);
        $tenant = $this->makeTenant();
        $this->attachToTenant($user, $tenant, 'teacher');
        $this->attachSubscription($tenant);

        $res = $this->getJson('/api/v1/auth/me', $this->authHeaders($user, $tenant));

        $res->assertOk()->assertJsonPath('user.email', 'owner@academy.test');
    }
}
