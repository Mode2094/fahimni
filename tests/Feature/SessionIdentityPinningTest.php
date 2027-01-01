<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The session cookie name and the Redis key namespace define "who is signed
 * in". Laravel derives both from APP_NAME when no explicit key is set
 * (config/session.php, config/database.php), so renaming the app renamed the
 * cookie AND orphaned every live Redis session at once — the platform-wide
 * forced logout of 2027-01-01 that stranded a student mid-worksheet.
 *
 * These tests lock in the fix from both ends: the config files must read a
 * dedicated key, and every deployed environment template must pin that key.
 * Removing either half re-opens the incident.
 */
class SessionIdentityPinningTest extends TestCase
{
    private const COOKIE = 'fhmny-session';

    private const PREFIX = 'fhmny-database-';

    public function test_config_reads_session_identity_from_dedicated_env_keys(): void
    {
        $this->assertStringContainsString(
            "'SESSION_COOKIE'",
            $this->read('config/session.php'),
            'The session cookie name must come from SESSION_COOKIE, never from APP_NAME.',
        );

        $this->assertStringContainsString(
            "'REDIS_PREFIX'",
            $this->read('config/database.php'),
            'The Redis key namespace must come from REDIS_PREFIX, never from APP_NAME.',
        );
    }

    public function test_installer_pins_session_cookie_and_redis_prefix(): void
    {
        $installer = $this->read('deploy/scripts/fresh-install.sh');

        $this->assertStringContainsString('SESSION_COOKIE', $installer);
        $this->assertStringContainsString('REDIS_PREFIX', $installer);
        $this->assertStringContainsString(self::COOKIE, $installer);
        $this->assertStringContainsString(self::PREFIX, $installer);
    }

    public function test_installer_never_silently_rewrites_app_name(): void
    {
        // The regression: the installer unconditionally set APP_NAME on every
        // run, so a cosmetic rename leaked into session identity. It must now
        // only fill the value when it is absent.
        $installer = $this->read('deploy/scripts/fresh-install.sh');

        $this->assertStringContainsString(
            'if [ -z "$(env_value "$ENVF" APP_NAME)" ]; then',
            $installer,
        );
    }

    public function test_env_templates_pin_session_cookie_and_redis_prefix(): void
    {
        // common.env.example feeds init-env.sh for a fresh install; .env.example
        // is the documented reference. Both must carry the pinned keys.
        foreach (['deploy/env/common.env.example', '.env.example'] as $file) {
            $contents = $this->read($file);

            $this->assertStringContainsString('SESSION_COOKIE='.self::COOKIE, $contents, $file);
            $this->assertStringContainsString('REDIS_PREFIX='.self::PREFIX, $contents, $file);
        }
    }

    public function test_arabic_auth_messages_are_present_and_used(): void
    {
        $this->assertFileExists(base_path('lang/ar/auth.php'));

        // Every key the English file exposes must have an Arabic counterpart:
        // a missing file or key silently falls back to English on an otherwise
        // fully Arabic UI — the bug this pins down.
        $english = require base_path('lang/en/auth.php');
        $arabic = require base_path('lang/ar/auth.php');

        foreach (array_keys($english) as $key) {
            if (! is_string($key)) {
                continue;
            }

            $this->assertArrayHasKey($key, $arabic, "lang/ar/auth.php is missing '{$key}'");
            $this->assertMatchesRegularExpression(
                '/[\x{0600}-\x{06FF}]/u',
                (string) $arabic[$key],
                "'auth.{$key}' is not Arabic",
            );
        }

        app()->setLocale('ar');
        $arabicFailed = (string) __('auth.failed');

        app()->setLocale('en');
        $englishFailed = (string) __('auth.failed');

        $this->assertNotSame($englishFailed, $arabicFailed);
    }

    private function read(string $relative): string
    {
        $path = base_path($relative);
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
