<?php

namespace App\Support\Desktop;

use Illuminate\Support\Str;
use Native\Desktop\Builder\Builder;

/**
 * NativePHP's builder with a stricter .env clean-up for the Windows installer.
 *
 * NativePHP copies the developer's .env into the build and strips the keys listed in
 * nativephp.cleanup_env_keys. On top of that this builder:
 *  - keeps only an allowlist of keys, so a new secret added to .env later can never ship by accident;
 *  - replaces APP_KEY so the developer's key never ships (NativePHP signs Electron events with it);
 *  - forces APP_ENV=production and APP_DEBUG=false.
 *
 * Only the copy in the build directory is touched; the project's own .env is never modified.
 */
class DesktopBuilder extends Builder
{
    /** Keys (Str::is patterns) that may stay in the bundled .env. */
    public const ALLOWED_KEYS = [
        'APP_NAME',
        'APP_KEY',
        'APP_ENV',
        'APP_DEBUG',
        'APP_LOCALE',
        'APP_FALLBACK_LOCALE',
        'APP_FAKER_LOCALE',
        'APP_TIMEZONE',
        'APP_MAINTENANCE_DRIVER',
        'BCRYPT_ROUNDS',
        'LOG_*',
        'CLINIC_NAME',
        'LAB_REPORT_MAX_KB',
        'NATIVEPHP_APP_ID',
        'NATIVEPHP_APP_VERSION',
        'NATIVEPHP_APP_AUTHOR',
        'NATIVEPHP_APP_COPYRIGHT',
        'NATIVEPHP_APP_DESCRIPTION',
        'NATIVEPHP_DEEPLINK_SCHEME',
    ];

    public function __construct(?string $buildPath = null, ?string $sourcePath = null)
    {
        parent::__construct($buildPath, $sourcePath);
    }

    public function cleanEnvFile(?string $envPath = null): void
    {
        parent::cleanEnvFile($envPath);

        $envFile = $envPath ?? $this->buildPath('app/'.app()->environmentFile());

        $lines = collect(file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES))
            ->filter(fn (string $line) => str_contains($line, '=')
                && Str::is(self::ALLOWED_KEYS, trim(Str::before($line, '='))))
            ->reject(fn (string $line) => Str::startsWith(trim($line), ['APP_KEY=', 'APP_ENV=', 'APP_DEBUG=']))
            ->push('APP_ENV=production')
            ->push('APP_DEBUG=false')
            ->push('APP_KEY='.self::appKey());

        file_put_contents($envFile, $lines->join("\n")."\n");
    }

    /**
     * DESKTOP_APP_KEY (set in the build machine's environment, never committed) keeps the key stable
     * across releases so users stay signed in after an upgrade. Without it every build gets a fresh key;
     * the app stores no encrypted data, so a new key only ends existing sessions.
     */
    public static function appKey(): string
    {
        $configured = (string) env('DESKTOP_APP_KEY', '');

        if (str_starts_with($configured, 'base64:') && strlen((string) base64_decode(substr($configured, 7), true)) === 32) {
            return $configured;
        }

        return 'base64:'.base64_encode(random_bytes(32));
    }
}
