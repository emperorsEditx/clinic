<?php

namespace App\Support\Desktop;

use Illuminate\Foundation\Application;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;

/**
 * Single switch for desktop-only behaviour. The web/Docker deployment never enables it.
 *
 * Two desktop modes exist:
 *  - "nativephp": the Electron installer (NativePHP), with native dialogs and its own SQLite connection.
 *  - "launcher":  the portable ClinicMS.exe launcher (FrankenPHP + Edge --app), selected with
 *                 CLINIC_DESKTOP_MODE=launcher. It uses the plain "sqlite" connection and browser UI.
 */
final class Desktop
{
    /** Name of the connection NativePHP registers for the app-data SQLite file. */
    public const CONNECTION = 'nativephp';

    /** Connection the launcher points at <data>\database\database.sqlite (DB_DATABASE). */
    public const LAUNCHER_CONNECTION = 'sqlite';

    public const MODE_WEB = 'web';

    public const MODE_NATIVEPHP = 'nativephp';

    public const MODE_LAUNCHER = 'launcher';

    /** Cookie the launcher's one-time /_launch visit sets; every other request needs it. */
    public const LAUNCH_COOKIE = 'clinic_launch';

    /** File the launcher polls; written by the Exit button to ask it to shut down. */
    public const SHUTDOWN_FILE = 'shutdown.request';

    public static function mode(): string
    {
        if (config('nativephp-internal.running')) {
            return self::MODE_NATIVEPHP;
        }
        if (config('clinic.desktop_mode') === self::MODE_LAUNCHER) {
            return self::MODE_LAUNCHER;
        }

        return config('clinic.desktop') ? self::MODE_NATIVEPHP : self::MODE_WEB;
    }

    public static function running(): bool
    {
        return self::mode() !== self::MODE_WEB;
    }

    public static function isLauncher(): bool
    {
        return self::mode() === self::MODE_LAUNCHER;
    }

    /** The SQLite connection the current desktop mode stores its data in. */
    public static function connection(): string
    {
        return self::isLauncher() ? self::LAUNCHER_CONNECTION : self::CONNECTION;
    }

    /** Launcher data folder (%LOCALAPPDATA%\ClinicMS\data), or null outside launcher mode. */
    public static function dataPath(string $path = ''): ?string
    {
        $root = config('clinic.launcher.data_path');
        if (! self::isLauncher() || ! is_string($root) || $root === '') {
            return null;
        }

        return rtrim($root, '\\/').($path !== '' ? DIRECTORY_SEPARATOR.ltrim($path, '\\/') : '');
    }

    /**
     * Laravel treats an APP_*_CACHE value as absolute only when it starts with a slash, so the launcher's
     * C:\... paths would end up inside the (replaceable) app folder. Runs before configuration is loaded,
     * hence the direct environment check; NativePHP and the web deployment keep Laravel's own behaviour.
     */
    public static function allowDriveLetterCachePaths(Application $app): void
    {
        if (Env::get('CLINIC_DESKTOP_MODE') !== self::MODE_LAUNCHER) {
            return;
        }

        foreach ([...range('A', 'Z'), ...range('a', 'z')] as $drive) {
            $app->addAbsoluteCachePathPrefix($drive.':\\');
            $app->addAbsoluteCachePathPrefix($drive.':/');
        }
    }

    /**
     * Connection options applied on top of the desktop SQLite connection.
     *
     * @return array<string, mixed>
     */
    /**
     * Drops the given connection and every database cache store resolved on it.
     *
     * DB::purge alone leaves an already-built database cache store (and its lock store) holding the old
     * Connection object, which then reconnects on its own. SQLite then sees two connections from one
     * request: a transaction on the new one (BEGIN IMMEDIATE) blocks a cache write on the old one, and the
     * request waits out busy_timeout and fails with "database is locked". First-run setup hit exactly that.
     */
    public static function purgeConnection(?string $connection = null): void
    {
        $connection ??= DB::getDefaultConnection();
        DB::purge($connection);

        if (! app()->resolved('cache')) {
            return;
        }

        $stores = [];
        foreach ((array) config('cache.stores') as $name => $store) {
            if (($store['driver'] ?? null) !== 'database') {
                continue;
            }
            $uses = [$store['connection'] ?? null, $store['lock_connection'] ?? null];
            foreach ($uses as $used) {
                if (($used ?? DB::getDefaultConnection()) === $connection) {
                    $stores[] = $name;
                    break;
                }
            }
        }

        if ($stores !== []) {
            app('cache')->forgetDriver($stores);
            // cache.store is a singleton holding the default repository.
            app()->forgetInstance('cache.store');
        }
    }

    public static function sqliteOptions(): array
    {
        return [
            'foreign_key_constraints' => true,
            'busy_timeout' => 10000,
            'journal_mode' => 'wal',
            'synchronous' => 'normal',
            'transaction_mode' => 'IMMEDIATE',
        ];
    }
}
