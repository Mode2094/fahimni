<?php

namespace App\Support;

use App\Models\PlatformSetting;
use App\Models\StudentDeviceLimit;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\UserDevice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Device-binding policy: a soft cap on how many browsers a single student may
 * watch from within one tenant.
 *
 * Privacy posture (deliberate):
 *  - The only signal used is a client-generated random `X-Device-Id` (a UUID
 *    minted in the browser and mirrored to a first-party cookie). No canvas,
 *    WebGL, audio, font or hardware fingerprinting is performed, and no data
 *    is collected beyond the optional human device name and the last-seen IP.
 *  - The id is therefore forgeable and clearable. This is a friction raiser
 *    against casual account sharing — never an identity guarantee, and never
 *    a reason to lock a legitimate student out permanently (teachers can reset
 *    a student's devices).
 */
class DevicePolicy
{
    public static function policyEnabled(string $tenantId): bool
    {
        $setting = TenantSetting::where('tenant_id', $tenantId)->first();
        $metadata = $setting?->metadata ?? [];

        return (bool) ($metadata['device_policy_enabled'] ?? true);
    }

    public static function maxDevices(string $tenantId): int
    {
        $setting = TenantSetting::where('tenant_id', $tenantId)->first();
        $metadata = $setting?->metadata ?? [];

        return max(1, (int) ($metadata['device_policy_max_devices'] ?? 1));
    }

    public static function allowedDevices(string $tenantId, User $student): int
    {
        $override = StudentDeviceLimit::where('tenant_id', $tenantId)
            ->where('student_id', $student->id)
            ->first();

        return $override ? max(1, $override->max_devices) : self::maxDevices($tenantId);
    }

    public static function registeredDeviceCount(string $tenantId, User $student): int
    {
        return UserDevice::where('tenant_id', $tenantId)
            ->where('user_id', $student->id)
            ->count();
    }

    /**
     * The Arabic-facing limit message the client shows with next steps. The
     * English base line is kept for API/ops; the app maps the
     * "Device limit reached" prefix to a full Arabic explanation.
     */
    public static function limitMessage(int $allowed): string
    {
        return "Device limit reached ({$allowed} device(s)). Contact your teacher to reset your devices.";
    }

    /**
     * Register the device for the student and enforce the limit.
     * Returns an error response array, or null when allowed.
     *
     * The whole check-and-insert runs inside one transaction that first locks
     * the student's row. Without it, two requests racing for the same student
     * (a double-clicked login, a login that overlaps the first video request, a
     * shared account opening several tabs at once) can each read "below the
     * cap" and both insert — duplicating the device or overshooting the limit.
     * The lock serialises them, so the cap is exact and a device is never
     * registered twice.
     */
    public static function register(Request $request, string $tenantId, User $student): ?array
    {
        $deviceId = $request->header('X-Device-Id')
            ?? $request->input('device_id')
            ?? $request->input('device');

        if (! $deviceId) {
            return null;
        }

        $deviceId = substr((string) $deviceId, 0, 100);

        $deviceName = substr((string) ($request->header('X-Device-Name') ?? $request->input('device_name') ?? ''), 0, 190);
        $ip = $request->ip();

        return DB::transaction(function () use ($tenantId, $student, $deviceId, $deviceName, $ip) {
            // Serialise concurrent registrations for this student. lockForUpdate
            // is a no-op on SQLite (tests) but the real database is Postgres.
            User::whereKey($student->id)->lockForUpdate()->first();

            $device = UserDevice::where('tenant_id', $tenantId)
                ->where('user_id', $student->id)
                ->where('device_id', $deviceId)
                ->first();

            if ($device) {
                $device->update([
                    // Never blank an existing label with an empty one.
                    'device_name' => $deviceName !== '' ? $deviceName : $device->device_name,
                    'ip_address' => $ip,
                    'last_seen_at' => now(),
                ]);

                return null;
            }

            $allowed = self::allowedDevices($tenantId, $student);
            $current = self::registeredDeviceCount($tenantId, $student);

            if ($current >= $allowed) {
                return [
                    'status' => Response::HTTP_FORBIDDEN,
                    'message' => self::limitMessage($allowed),
                    'allowed' => $allowed,
                    'registered' => $current,
                ];
            }

            UserDevice::create([
                'tenant_id' => $tenantId,
                'user_id' => $student->id,
                'device_id' => $deviceId,
                'device_name' => $deviceName,
                'ip_address' => $ip,
                'last_seen_at' => now(),
            ]);

            return null;
        });
    }

    public static function globalRegistrationEnabled(): bool
    {
        return (bool) PlatformSetting::get('registration_enabled', true);
    }
}
