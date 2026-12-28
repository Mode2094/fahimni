<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserDevice;
use App\Support\DevicePolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Symfony\Component\Uid\UuidV7;

/**
 * إعادة تعيين الأجهزة يجب أن تُفرِغ المقعد فعلاً.
 *
 * The reported loop: a teacher resets a student's devices, yet the next login
 * still hits «تم تجاوز الحد». The cause is a still-open session on a removed
 * device re-registering itself through a protected endpoint and re-consuming
 * the released slot. A reset now revokes the affected sessions so the slot
 * stays released and the student can log in from the device they want.
 */
class DeviceResetRevocationTest extends TenantTestCase
{
    use RefreshDatabase;

    private function makeStudentWithDevice(Tenant $tenant, string $deviceId = 'dev-a'): User
    {
        $student = $this->makeUser();
        $this->attachToTenant($student, $tenant, 'student');

        $course = Course::factory()->create(['tenant_id' => $tenant->id]);
        Enrollment::create([
            'id' => UuidV7::generate(), 'tenant_id' => $tenant->id,
            'course_id' => $course->id, 'user_id' => $student->id,
            'status' => 'active', 'enrolled_at' => now(), 'metadata' => [],
        ]);

        UserDevice::create([
            'tenant_id' => $tenant->id, 'user_id' => $student->id,
            'device_id' => $deviceId, 'device_name' => 'Browser',
            'last_seen_at' => now(),
        ]);

        return $student;
    }

    private function registerRequest(string $deviceId, ?string $deviceName = null): Request
    {
        $request = Request::create('/api/v1/videos/x/playback', 'GET');
        $request->headers->set('X-Device-Id', $deviceId);
        if ($deviceName !== null) {
            $request->headers->set('X-Device-Name', $deviceName);
        }

        return $request;
    }

    private function teacherFor(Tenant $tenant): User
    {
        $teacher = $this->makeUser();
        $this->attachToTenant($teacher, $tenant, 'teacher');

        return $teacher;
    }

    public function test_a_single_reset_frees_the_only_slot_and_revokes_sessions(): void
    {
        $tenant = $this->makeTenant();
        $this->attachSubscription($tenant);
        $teacher = $this->teacherFor($tenant);

        $student = $this->makeStudentWithDevice($tenant, 'old-device');

        // A live mobile session bound to the removed device.
        $token = $student->createToken('mobile-auth-token')->accessToken;
        $token->device_id = 'old-device';
        $token->save();

        $before = (int) $student->fresh()->auth_version;

        $this->withHeaders($this->authHeaders($teacher, $tenant))
            ->postJson("/api/v1/teacher/students/{$student->id}/reset-devices")
            ->assertOk()
            ->assertJsonPath('deleted', 1);

        $this->assertSame(0, UserDevice::withoutTenant()->where('user_id', $student->id)->count());

        // The reset is authoritative: the old session cannot silently
        // re-register and take the slot back.
        $this->assertSame($before + 1, (int) $student->fresh()->auth_version);
        $this->assertSame(0, $student->fresh()->tokens()->count());

        // With the default cap of 1 the student can now register a brand-new
        // device immediately — no repeated resets.
        $this->assertNull(DevicePolicy::register($this->registerRequest('new-device', 'Chrome · Android'), $tenant->id, $student));
        $this->assertSame(1, DevicePolicy::registeredDeviceCount($tenant->id, $student));
    }

    public function test_removing_one_device_frees_exactly_that_slot(): void
    {
        $tenant = $this->makeTenant();
        $this->attachSubscription($tenant);
        $teacher = $this->teacherFor($tenant);

        $student = $this->makeStudentWithDevice($tenant, 'device-one');
        UserDevice::create([
            'tenant_id' => $tenant->id, 'user_id' => $student->id,
            'device_id' => 'device-two', 'device_name' => 'Other',
            'last_seen_at' => now(),
        ]);

        $target = UserDevice::withoutTenant()
            ->where('user_id', $student->id)
            ->where('device_id', 'device-one')
            ->firstOrFail();

        $this->withHeaders($this->authHeaders($teacher, $tenant))
            ->deleteJson("/api/v1/teacher/students/{$student->id}/devices/{$target->id}")
            ->assertOk()
            ->assertJsonPath('deleted', 1);

        $this->assertSame(1, DevicePolicy::registeredDeviceCount($tenant->id, $student));
        $this->assertNull(
            UserDevice::withoutTenant()->where('user_id', $student->id)->where('device_id', 'device-one')->first()
        );
    }

    public function test_removing_a_device_that_is_not_there_is_a_404(): void
    {
        $tenant = $this->makeTenant();
        $this->attachSubscription($tenant);
        $teacher = $this->teacherFor($tenant);

        $student = $this->makeStudentWithDevice($tenant, 'device-one');

        $this->withHeaders($this->authHeaders($teacher, $tenant))
            ->deleteJson("/api/v1/teacher/students/{$student->id}/devices/".UuidV7::generate())
            ->assertStatus(404);
    }

    public function test_a_student_cannot_remove_a_device(): void
    {
        $tenant = $this->makeTenant();
        $this->attachSubscription($tenant);

        $student = $this->makeStudentWithDevice($tenant, 'device-one');
        $target = UserDevice::withoutTenant()->where('user_id', $student->id)->firstOrFail();

        $this->withHeaders($this->authHeaders($student, $tenant))
            ->deleteJson("/api/v1/teacher/students/{$student->id}/devices/{$target->id}")
            ->assertStatus(403);

        $this->assertSame(1, DevicePolicy::registeredDeviceCount($tenant->id, $student));
    }

    public function test_a_repeat_registration_of_the_same_device_never_duplicates(): void
    {
        $tenant = $this->makeTenant();
        $this->attachSubscription($tenant);

        $student = $this->makeStudentWithDevice($tenant, 'same-device');

        // Opening/reloading the app fires the same device id again.
        $this->assertNull(DevicePolicy::register($this->registerRequest('same-device', 'Chrome · macOS'), $tenant->id, $student));
        $this->assertNull(DevicePolicy::register($this->registerRequest('same-device'), $tenant->id, $student));

        $this->assertSame(1, DevicePolicy::registeredDeviceCount($tenant->id, $student));
    }
}
