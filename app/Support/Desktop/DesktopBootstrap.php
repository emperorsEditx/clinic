<?php

namespace App\Support\Desktop;

use App\Models\LaboratoryTest;
use Database\Seeders\LaboratoryTestSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Schema;

/**
 * Reference data the desktop app needs after every migrate.
 *
 * - Roles and permissions are defined in code, so they are re-synced every time (idempotent) and
 *   new permissions arrive with app updates.
 * - The lab test catalogue is seeded only when the table is empty, so the clinic's own edits are kept.
 *
 * It never creates users (the first administrator comes from the setup screen) and never runs DemoSeeder.
 */
final class DesktopBootstrap
{
    public static function run(): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('laboratory_tests')) {
            return;
        }

        (new RolesAndPermissionsSeeder)->run();

        if (! LaboratoryTest::query()->exists()) {
            (new LaboratoryTestSeeder)->run();
        }
    }
}
