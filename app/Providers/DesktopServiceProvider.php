<?php

namespace App\Providers;

use App\Support\Desktop\Desktop;
use App\Support\Desktop\DesktopBootstrap;
use App\Support\Desktop\DesktopBuilder;
use App\Support\Desktop\LauncherKey;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\NoPendingMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Laravel\SerializableClosure\SerializableClosure;
use Native\Desktop\Builder\Builder;
use Native\Desktop\Drivers\Electron\ElectronServiceProvider;

/**
 * Desktop-only wiring. Does nothing unless the app runs under NativePHP (or CLINIC_DESKTOP=true) or the
 * portable launcher (CLINIC_DESKTOP_MODE=launcher), so the web/Docker deployment and its MySQL
 * connection are unaffected.
 */
class DesktopServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // `php artisan native:build` resolves the Builder from the container. Swap in the one that
        // strips the bundled .env down to an allowlist and replaces APP_KEY. Registered after
        // NativePHP's own binding (package providers register first), so this one wins.
        if (class_exists(Builder::class)) {
            $this->app->bind(Builder::class, fn () => new DesktopBuilder(
                buildPath: ElectronServiceProvider::buildPath(),
            ));
        }

        if (Desktop::isLauncher()) {
            $this->ensureLauncherKey();
        }
    }

    public function boot(): void
    {
        if (! Desktop::running()) {
            return;
        }

        $this->hardenSqliteConnection();

        Event::listen([MigrationsEnded::class, NoPendingMigrations::class], function () {
            DesktopBootstrap::run();
        });
    }

    /**
     * NativePHP registers its own "nativephp" SQLite connection without busy_timeout, synchronous or
     * transaction_mode; the launcher uses the stock "sqlite" connection. This provider boots after
     * NativePHP's, so patch the active desktop connection and drop any connection already opened;
     * the next query reconnects with these pragmas.
     */
    private function hardenSqliteConnection(): void
    {
        $connection = Desktop::connection();
        $key = 'database.connections.'.$connection;
        if (! is_array(config($key))) {
            return;
        }

        config([$key => array_merge(config($key), Desktop::sqliteOptions())]);
        Desktop::purgeConnection($connection);
    }

    /**
     * The Go launcher passes APP_KEY from <data>\app.key. If it did not (an older launcher, or artisan
     * run by hand with CLINIC_DESKTOP_MODE=launcher), read or create that file here. Without a data
     * folder there is nowhere safe to keep a key, so fail loudly instead of running with none.
     */
    private function ensureLauncherKey(): void
    {
        if (filled(config('app.key'))) {
            return;
        }

        $dataPath = Desktop::dataPath();
        if ($dataPath === null) {
            throw new \RuntimeException('Launcher mode needs CLINIC_DATA_PATH (or APP_KEY) to be set.');
        }

        config(['app.key' => LauncherKey::ensure($dataPath, (string) config('app.cipher', 'AES-256-CBC'))]);
        // The encryption provider registered before this one and skipped this while the key was empty.
        if (class_exists(SerializableClosure::class)) {
            $key = (string) config('app.key');
            SerializableClosure::setSecretKey(base64_decode(substr($key, 7)));
        }
    }
}
