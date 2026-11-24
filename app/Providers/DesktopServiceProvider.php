<?php

namespace App\Providers;

use App\Support\Desktop\Desktop;
use App\Support\Desktop\DesktopBootstrap;
use App\Support\Desktop\DesktopBuilder;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\NoPendingMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Native\Desktop\Builder\Builder;
use Native\Desktop\Drivers\Electron\ElectronServiceProvider;

/**
 * Desktop-only wiring. Does nothing unless the app runs under NativePHP (or CLINIC_DESKTOP=true),
 * so the web/Docker deployment and its MySQL connection are unaffected.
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
     * transaction_mode. This provider boots after NativePHP's, so patch the config and drop any
     * connection it already opened; the next query reconnects with these pragmas.
     */
    private function hardenSqliteConnection(): void
    {
        $key = 'database.connections.'.Desktop::CONNECTION;
        if (! is_array(config($key))) {
            return;
        }

        config([$key => array_merge(config($key), Desktop::sqliteOptions())]);
        DB::purge(Desktop::CONNECTION);
    }
}
