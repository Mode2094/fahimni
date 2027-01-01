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

        $deviceId = substr(self::normalizeUtf8((string) $deviceId), 0, 100);

        if ($deviceId === '') {
            return null;
        }

        // Header values travel as Latin-1, so a browser sends "Windows · …" as
        // the single byte 0xB7 — which Postgres rejects as invalid UTF-8. That
        // aborted this transaction and returned 500 from the caller (video
        // playback). Normalise the label before it ever reaches the database.
        $deviceName = self::sanitizeDeviceName(
            (string) ($request->header('X-Device-Name') ?? $request->input('device_name') ?? '')
        );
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

    /**
     * Coerce a client-supplied device label into a string Postgres can store.
     *
     * HTTP header values are Latin-1 on the wire: the browser sends "Windows · …"
     * as the single byte 0xB7, not the UTF-8 pair C2 B7. Postgres rejects that
     * lone byte ("invalid byte sequence for encoding UTF8"), which used to abort
     * the registration transaction and 500 the endpoint that triggered it. Body
     * input is already UTF-8, so: keep valid UTF-8 untouched, otherwise re-decode
     * as Windows-1252, then drop control characters and cap the length.
     */
    private static function sanitizeDeviceName(string $value): string
    {
        return trim(mb_substr(self::normalizeUtf8($value), 0, 190));
    }

    /**
     * Ensure a value read from a client header is valid UTF-8, so a raw wire
     * byte can never make a database write fail. Latin-1 (the header default) is
     * re-decoded as Windows-1252; control characters are dropped.
     */
    private static function normalizeUtf8(string $value): string
    {
        if ($value === '') {
            return '';
        }

        if (! mb_check_encoding($value, 'UTF-8')) {
            $value = mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
        }

        return preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? '';
    }
}
