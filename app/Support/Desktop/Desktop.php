<?php

namespace App\Support\Desktop;

/**
 * Single switch for desktop-only behaviour. The web/Docker deployment never enables it.
 */
final class Desktop
{
    /** Name of the connection NativePHP registers for the app-data SQLite file. */
    public const CONNECTION = 'nativephp';

    public static function running(): bool
    {
        return (bool) config('nativephp-internal.running') || (bool) config('clinic.desktop');
    }

    /**
     * Connection options applied on top of NativePHP's own SQLite connection.
     *
     * @return array<string, mixed>
     */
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
