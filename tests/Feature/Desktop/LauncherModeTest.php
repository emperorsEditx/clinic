<?php

namespace Tests\Feature\Desktop;

use App\Http\Middleware\RequireLaunchCookie;
use App\Support\Desktop\Desktop;
use App\Support\Desktop\DesktopBackup;
use App\Support\Desktop\LauncherKey;
use App\Support\Settings;
use Illuminate\Foundation\Application;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

/**
 * The portable launcher (CLINIC_DESKTOP_MODE=launcher): data paths, app.key, the launch cookie and the
 * browser versions of the backup folder, restore and exit controls.
 */
class LauncherModeTest extends TestCase
{
    private string $work;

    private string $data;

    private string $folder;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->work = storage_path('framework/testing/launcher-'.Str::random(8));
        $this->data = $this->work.DIRECTORY_SEPARATOR.'data';
        $this->folder = $this->work.DIRECTORY_SEPARATOR.'backups';
        File::ensureDirectoryExists($this->data);
        File::ensureDirectoryExists($this->folder);
        File::ensureDirectoryExists($this->work.DIRECTORY_SEPARATOR.'app'.DIRECTORY_SEPARATOR.'private');
        touch($this->data.DIRECTORY_SEPARATOR.'clinic.sqlite');

        $this->token = Str::random(40);
        config([
            'clinic.desktop' => false,
            'clinic.desktop_mode' => 'launcher',
            'clinic.launcher.data_path' => $this->data,
            'clinic.launcher.token' => $this->token,
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $this->data.DIRECTORY_SEPARATOR.'clinic.sqlite',
        ]);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh');
        $this->seedRoles();

        $this->app->bind(DesktopBackup::class, fn ($app) => new DesktopBackup($app->make(Settings::class), null, $this->work.DIRECTORY_SEPARATOR.'app'));
        app(Settings::class)->set([DesktopBackup::SETTING_FOLDER => $this->folder]);
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite');
        $work = $this->work;
        parent::tearDown();
        File::deleteDirectory($work);
    }

    /** Every launcher-mode request must carry the cookie that /_launch sets. */
    private function launched(): static
    {
        return $this->withUnencryptedCookie(Desktop::LAUNCH_COOKIE, RequireLaunchCookie::cookieValue());
    }

    public function test_launcher_mode_is_detected_and_uses_the_data_folder(): void
    {
        $this->assertSame(Desktop::MODE_LAUNCHER, Desktop::mode());
        $this->assertTrue(Desktop::isLauncher());
        $this->assertTrue(Desktop::running());
        $this->assertSame('sqlite', Desktop::connection());
        $this->assertSame($this->data.DIRECTORY_SEPARATOR.'shutdown.request', Desktop::dataPath(Desktop::SHUTDOWN_FILE));
    }

    public function test_web_mode_has_no_data_folder(): void
    {
        config(['clinic.desktop_mode' => null]);

        $this->assertSame(Desktop::MODE_WEB, Desktop::mode());
        $this->assertFalse(Desktop::isLauncher());
        $this->assertNull(Desktop::dataPath('app.key'));
    }

    public function test_sqlite_uses_the_same_pragmas_as_nativephp(): void
    {
        $this->assertSame([
            'foreign_key_constraints' => true,
            'busy_timeout' => 10000,
            'journal_mode' => 'wal',
            'synchronous' => 'normal',
            'transaction_mode' => 'IMMEDIATE',
        ], Desktop::sqliteOptions());
    }

    /**
     * The boot-time purge must not leave the database cache store on the old connection: a cache write
     * inside a BEGIN IMMEDIATE transaction then waited on itself and first-run setup failed with
     * "database is locked".
     */
    public function test_the_cache_store_follows_the_purged_connection(): void
    {
        config([
            'cache.default' => 'database',
            'database.default' => 'sqlite',
            'database.connections.sqlite' => array_merge(config('database.connections.sqlite'), Desktop::sqliteOptions(), ['busy_timeout' => 500]),
        ]);
        DB::purge('sqlite');
        app('cache')->forgetDriver('database');
        app()->forgetInstance('cache.store');

        $before = Cache::store()->getStore()->getConnection();
        Desktop::purgeConnection('sqlite');

        $this->assertNotSame($before, DB::connection('sqlite'));
        $this->assertSame(DB::connection('sqlite'), Cache::store()->getStore()->getConnection());
        $this->assertSame(DB::connection('sqlite'), app('cache.store')->getStore()->getConnection());

        Cache::forever('clinic_settings.all', ['x']);
        DB::transaction(function () {
            app(Settings::class)->set(['clinic_name' => 'Purged']);
        });
        $this->assertSame('Purged', app(Settings::class)->get('clinic_name'));
    }

    public function test_app_key_is_created_once_and_never_changes(): void
    {
        $key = LauncherKey::ensure($this->data, 'AES-256-CBC');

        $this->assertStringStartsWith('base64:', $key);
        $this->assertSame(32, strlen(base64_decode(substr($key, 7), true)));
        $this->assertSame($key, trim(File::get($this->data.DIRECTORY_SEPARATOR.LauncherKey::FILE)));
        $this->assertSame($key, LauncherKey::ensure($this->data, 'AES-256-CBC'));
    }

    public function test_a_damaged_app_key_is_not_replaced(): void
    {
        File::put($this->data.DIRECTORY_SEPARATOR.LauncherKey::FILE, 'not a key');

        try {
            LauncherKey::ensure($this->data, 'AES-256-CBC');
            $this->fail('A damaged key must not be replaced silently.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('is damaged', $e->getMessage());
        }
        $this->assertSame('not a key', File::get($this->data.DIRECTORY_SEPARATOR.LauncherKey::FILE));
    }

    public function test_requests_without_the_launch_cookie_are_forbidden(): void
    {
        $this->get('/')->assertForbidden()->assertSee('desktop shortcut');
        $this->get('/up')->assertForbidden();
        $this->get('/login')->assertForbidden();
        $this->withUnencryptedCookie(Desktop::LAUNCH_COOKIE, 'wrong')->get('/login')->assertForbidden();
    }

    public function test_a_wrong_or_missing_token_is_forbidden(): void
    {
        $this->get('/_launch')->assertForbidden();
        $this->get('/_launch?token=wrong')->assertForbidden();
        $this->get('/_launch?token='.strtoupper($this->token).'x')->assertForbidden();
    }

    public function test_a_short_configured_token_forbids_everything(): void
    {
        config(['clinic.launcher.token' => 'short']);

        $this->get('/_launch?token=short')->assertForbidden();
        $this->assertNull(RequireLaunchCookie::cookieValue());
    }

    public function test_the_launch_url_sets_a_strict_http_only_cookie(): void
    {
        $response = $this->get('/_launch?token='.$this->token)->assertRedirect('/');

        $cookie = collect($response->headers->getCookies())->first(fn (Cookie $c) => $c->getName() === Desktop::LAUNCH_COOKIE);
        $this->assertNotNull($cookie);
        $this->assertSame(RequireLaunchCookie::cookieValue(), $cookie->getValue());
        $this->assertNotSame($this->token, $cookie->getValue());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame(Cookie::SAMESITE_STRICT, $cookie->getSameSite());
        $this->assertSame(0, $cookie->getExpiresTime());
    }

    public function test_requests_with_the_cookie_reach_the_app(): void
    {
        $admin = $this->admin(); // otherwise every page leads to the first-run setup screen
        $this->launched()->get('/up')->assertOk();
        $this->launched()->get('/login')->assertOk();
        $this->launched()->actingAs($admin)->get('/settings')->assertOk();
    }

    public function test_the_web_deployment_needs_no_cookie(): void
    {
        config(['clinic.desktop_mode' => null]);

        $this->get('/up')->assertOk();
        $this->get('/login')->assertOk();
        $this->get('/_launch?token='.$this->token)->assertNotFound();
    }

    public function test_settings_shows_the_typed_folder_and_restore_list(): void
    {
        $name = basename($this->backups()->create());

        $this->launched()->actingAs($this->admin())->get('/settings')
            ->assertOk()
            ->assertSee('id="backup-folder"', false)
            ->assertSee('Use this folder')
            ->assertSee('<option value="'.$name.'">', false)
            ->assertSee('Upload and restore')
            ->assertDontSee('Choose backup folder…');
    }

    public function test_a_relative_backup_folder_is_refused(): void
    {
        $this->launched()->actingAs($this->admin())->from('/settings')
            ->post(route('desktop.backups.folder'), ['folder' => 'backups'])
            ->assertRedirect('/settings')
            ->assertSessionHasErrors(['folder' => 'Enter the full path of the folder, for example E:\Clinic backups.']);

        $this->assertSame($this->folder, $this->backups()->folder());
    }

    public function test_a_backup_folder_with_dot_dot_is_refused(): void
    {
        $this->launched()->actingAs($this->admin())->from('/settings')
            ->post(route('desktop.backups.folder'), ['folder' => $this->work.DIRECTORY_SEPARATOR.'..'.DIRECTORY_SEPARATOR.'elsewhere'])
            ->assertSessionHasErrors(['folder' => 'The folder path cannot contain "..".']);

        $this->assertSame($this->folder, $this->backups()->folder());
    }

    public function test_a_typed_folder_is_created_and_saved(): void
    {
        $new = $this->work.DIRECTORY_SEPARATOR.'usb'.DIRECTORY_SEPARATOR.'Clinic backups';

        $this->launched()->actingAs($this->admin())->from('/settings')
            ->post(route('desktop.backups.folder'), ['folder' => $new.DIRECTORY_SEPARATOR])
            ->assertRedirect('/settings')
            ->assertSessionHas('success', 'Backups will be saved to '.$new);

        $this->assertDirectoryExists($new);
        $this->assertSame($new, $this->backups()->folder());
    }

    public function test_only_administrators_change_the_folder(): void
    {
        $this->launched()->actingAs($this->doctor())
            ->post(route('desktop.backups.folder'), ['folder' => $this->work])
            ->assertForbidden();
    }

    public function test_restore_from_the_list(): void
    {
        $path = $this->backups()->create();

        $this->launched()->actingAs($this->admin())
            ->post(route('desktop.restore.choose'), ['backup' => basename($path)])
            ->assertRedirect(route('desktop.restore.confirm'))
            ->assertSessionHas('desktop_restore_path', $path);
    }

    public function test_a_backup_not_in_the_folder_is_refused(): void
    {
        $this->launched()->actingAs($this->admin())->from('/settings')
            ->post(route('desktop.restore.choose'), ['backup' => '..\\..\\clinic.sqlite'])
            ->assertRedirect('/settings')
            ->assertSessionHasErrors(['backup' => 'That backup is no longer in the backup folder.']);
    }

    public function test_restore_from_an_uploaded_backup(): void
    {
        $path = $this->backups()->create();
        $upload = new UploadedFile($path, basename($path), 'application/zip', null, true);

        $response = $this->launched()->actingAs($this->admin())
            ->post(route('desktop.restore.choose'), ['upload' => $upload])
            ->assertRedirect(route('desktop.restore.confirm'));

        $stored = $response->baseResponse->getSession()?->get('desktop_restore_path') ?? session('desktop_restore_path');
        $this->assertIsString($stored);
        $this->assertStringStartsWith(str_replace('/', DIRECTORY_SEPARATOR, storage_path('framework/restore-uploads')), str_replace('/', DIRECTORY_SEPARATOR, $stored));
        $this->assertFileExists($stored);
        File::deleteDirectory(storage_path('framework/restore-uploads'));
    }

    public function test_an_uploaded_backup_is_deleted_once_restored(): void
    {
        $admin = $this->admin();
        $path = $this->backups()->create();
        $dir = storage_path('framework/restore-uploads');
        File::ensureDirectoryExists($dir);
        $uploaded = $dir.DIRECTORY_SEPARATOR.'upload-test.zip';
        File::copy($path, $uploaded);

        try {
            $this->launched()->actingAs($admin)->withSession(['desktop_restore_path' => $uploaded])
                ->post(route('desktop.restore'), ['confirm' => '1'])
                ->assertRedirect(route('login'));

            $this->assertFileDoesNotExist($uploaded);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_a_restore_keeps_the_backup_in_the_backup_folder(): void
    {
        $admin = $this->admin();
        $path = $this->backups()->create();

        $this->launched()->actingAs($admin)->withSession(['desktop_restore_path' => $path])
            ->post(route('desktop.restore'), ['confirm' => '1'])
            ->assertRedirect(route('login'));

        $this->assertFileExists($path);
    }

    public function test_quit_asks_the_launcher_to_stop(): void
    {
        $this->launched()->actingAs($this->doctor())->withCredentials()
            ->postJson(route('desktop.quit'))
            ->assertOk()
            ->assertJson(['ok' => true, 'launcher' => true]);

        $this->assertFileExists($this->data.DIRECTORY_SEPARATOR.Desktop::SHUTDOWN_FILE);
    }

    public function test_the_tray_can_ask_for_the_backup_folder_without_making_a_backup(): void
    {
        $this->artisan('clinic:desktop-backup', ['--folder' => true])->expectsOutput($this->folder)->assertSuccessful();

        $this->assertSame([], File::files($this->folder));
    }

    public function test_drive_letter_cache_paths_are_absolute_in_launcher_mode_only(): void
    {
        $path = 'C:\\ClinicMS\\data\\cache\\config.php';
        $saved = array_intersect_key($_SERVER, ['CLINIC_DESKTOP_MODE' => 1, 'APP_CONFIG_CACHE' => 1]);

        try {
            unset($_SERVER['CLINIC_DESKTOP_MODE']);
            $_SERVER['APP_CONFIG_CACHE'] = $path;

            $web = new Application(base_path());
            Desktop::allowDriveLetterCachePaths($web);
            $this->assertNotSame($path, $web->getCachedConfigPath());

            $_SERVER['CLINIC_DESKTOP_MODE'] = 'launcher';
            $launcher = new Application(base_path());
            Desktop::allowDriveLetterCachePaths($launcher);
            $this->assertSame($path, $launcher->getCachedConfigPath());
        } finally {
            unset($_SERVER['CLINIC_DESKTOP_MODE'], $_SERVER['APP_CONFIG_CACHE']);
            $_SERVER = $saved + $_SERVER;
            Application::setInstance($this->app);
        }
    }

    public function test_a_custom_logo_is_embedded_because_there_is_no_storage_link(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('logos/custom.png', 'logo');
        $settings = app(Settings::class);
        $settings->set(['clinic_logo' => 'logos/custom.png']);

        $this->assertStringEndsWith(';base64,'.base64_encode('logo'), $settings->logoUrl());

        $settings->set(['clinic_logo' => null]);
        $this->assertStringEndsWith('/assets/images/silver-line-logo.jpeg', $settings->logoUrl());
    }

    private function backups(): DesktopBackup
    {
        return app(DesktopBackup::class);
    }
}
