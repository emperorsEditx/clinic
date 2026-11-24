<?php

namespace Tests\Feature\Desktop;

use App\Models\LaboratoryTest;
use App\Models\User;
use App\Providers\DesktopServiceProvider;
use App\Support\Desktop\Desktop;
use App\Support\Desktop\DesktopBootstrap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DesktopModeTest extends TestCase
{
    use RefreshDatabase;

    public function test_desktop_mode_is_off_for_the_web_deployment(): void
    {
        $this->assertFalse(Desktop::running());
    }

    public function test_desktop_mode_follows_the_nativephp_runtime_or_config_flag(): void
    {
        config(['nativephp-internal.running' => true]);
        $this->assertTrue(Desktop::running());

        config(['nativephp-internal.running' => false, 'clinic.desktop' => true]);
        $this->assertTrue(Desktop::running());
    }

    public function test_provider_leaves_connections_alone_outside_desktop_mode(): void
    {
        config(['database.connections.nativephp' => ['driver' => 'sqlite', 'database' => ':memory:']]);

        (new DesktopServiceProvider($this->app))->boot();

        $this->assertArrayNotHasKey('busy_timeout', config('database.connections.nativephp'));
    }

    public function test_provider_hardens_the_nativephp_sqlite_connection(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'clinic').'.sqlite';
        touch($file);
        config([
            'clinic.desktop' => true,
            'database.connections.nativephp' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => ''],
        ]);

        try {
            (new DesktopServiceProvider($this->app))->boot();

            $conn = DB::connection('nativephp');
            $this->assertSame('wal', strtolower((string) $conn->selectOne('PRAGMA journal_mode')->journal_mode));
            $this->assertSame(10000, (int) $conn->selectOne('PRAGMA busy_timeout')->timeout);
            $this->assertSame(1, (int) $conn->selectOne('PRAGMA foreign_keys')->foreign_keys);
            $this->assertSame(1, (int) $conn->selectOne('PRAGMA synchronous')->synchronous); // NORMAL
        } finally {
            DB::purge('nativephp');
            foreach ([$file, $file.'-wal', $file.'-shm'] as $f) {
                @unlink($f);
            }
        }
    }

    public function test_bootstrap_seeds_roles_and_lab_catalogue_but_no_users(): void
    {
        DesktopBootstrap::run();

        $this->assertEqualsCanonicalizing(
            [User::ROLE_ADMIN, User::ROLE_DOCTOR, User::ROLE_RECEPTIONIST, User::ROLE_LAB],
            Role::query()->pluck('name')->all(),
        );
        $this->assertTrue(LaboratoryTest::query()->exists());
        $this->assertSame(0, User::query()->count());
    }

    public function test_bootstrap_is_idempotent_and_keeps_the_clinics_lab_catalogue(): void
    {
        DesktopBootstrap::run();
        LaboratoryTest::query()->where('id', '!=', LaboratoryTest::query()->min('id'))->delete();

        DesktopBootstrap::run();

        $this->assertSame(1, LaboratoryTest::query()->count());
        $this->assertSame(4, Role::query()->count());
    }
}
