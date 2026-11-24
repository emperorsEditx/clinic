<?php

namespace App\Providers;

use App\Support\Desktop\Desktop;
use App\Support\Desktop\DesktopBootstrap;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\NoPendingMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Desktop-only wiring. Does nothing unless the app runs under NativePHP (or CLINIC_DESKTOP=true),
 * so the web/Docker deployment and its MySQL connection are unaffected.
 */
class DesktopServiceProvider extends ServiceProvider
{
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
