<?php

namespace Tests\Feature\Desktop;

use App\Models\Patient;
use App\Support\Desktop\BackupException;
use App\Support\Desktop\DesktopBackup;
use App\Support\Settings;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schedule as ScheduleFacade;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

/**
 * Desktop backups need a real SQLite file (VACUUM INTO and the online backup API cannot work on
 * :memory: or inside RefreshDatabase's transaction), so each test migrates its own temporary database.
 */
class DesktopBackupTest extends TestCase
{
    private string $work;

    private string $folder;

    private string $files;

    protected function setUp(): void
    {
        parent::setUp();

        $this->work = storage_path('framework/testing/desktop-backup-'.Str::random(8));
        $this->folder = $this->work.DIRECTORY_SEPARATOR.'backups';
        $this->files = $this->work.DIRECTORY_SEPARATOR.'app';
        File::ensureDirectoryExists($this->folder);
        File::ensureDirectoryExists($this->files.DIRECTORY_SEPARATOR.'private');
        touch($this->work.DIRECTORY_SEPARATOR.'clinic.sqlite');

        config(['clinic.desktop' => true, 'database.default' => 'sqlite', 'database.connections.sqlite.database' => $this->work.DIRECTORY_SEPARATOR.'clinic.sqlite']);
        DB::purge('sqlite');
        Artisan::call('migrate:fresh');
        $this->seedRoles();

        $this->app->bind(DesktopBackup::class, fn ($app) => new DesktopBackup($app->make(Settings::class), null, $this->files));
        app(Settings::class)->set([DesktopBackup::SETTING_FOLDER => $this->folder]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DB::purge('sqlite');
        $work = $this->work;
        parent::tearDown();
        File::deleteDirectory($work);
    }

    private function backups(): DesktopBackup
    {
        return app(DesktopBackup::class);
    }

    public function test_routes_are_not_found_on_the_web_deployment(): void
    {
        config(['clinic.desktop' => false]);
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('desktop.backups.store'))->assertNotFound();
        $this->actingAs($admin)->post(route('desktop.backups.folder'))->assertNotFound();
        $this->actingAs($admin)->get(route('desktop.restore.confirm'))->assertNotFound();
        $this->actingAs($admin)->post(route('desktop.quit'))->assertNotFound();
    }

    public function test_create_writes_a_zip_with_database_files_and_manifest(): void
    {
        $this->patient(['full_name' => 'Backed']);
        file_put_contents($this->files.'/private/report.pdf', 'pdf bytes');

        $path = $this->backups()->create();

        $this->assertFileExists($path);
        $this->assertMatchesRegularExpression('/clinic-backup-\d{8}-\d{6}\.zip$/', $path);
        $this->assertFileDoesNotExist($path.'.part');
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $manifest = json_decode($zip->getFromName('manifest.json'), true);
        $this->assertSame('clinic', $manifest['app']);
        $this->assertSame(1, $manifest['counts']['patients']);
        $this->assertNotFalse($zip->locateName('database.sqlite'));
        $this->assertSame('pdf bytes', $zip->getFromName('files/private/report.pdf'));
        $zip->close();

        $this->assertTrue($this->backups()->backedUpToday());
        $this->assertFalse($this->backups()->overdue());
    }

    public function test_two_backups_in_the_same_second_do_not_overwrite_each_other(): void
    {
        Carbon::setTestNow('2026-11-24 10:00:00');

        $first = $this->backups()->create();
        $second = $this->backups()->create();

        $this->assertNotSame($first, $second);
        $this->assertStringEndsWith('clinic-backup-20261124-100000.zip', $first);
        $this->assertStringEndsWith('clinic-backup-20261124-100001.zip', $second);
    }

    public function test_prune_keeps_the_newest_thirty(): void
    {
        for ($i = 1; $i <= 33; $i++) {
            touch(sprintf('%s/clinic-backup-202611%02d-100000.zip', $this->folder, $i));
        }

        $this->assertSame(3, $this->backups()->prune());
        $this->assertCount(30, glob($this->folder.'/clinic-backup-*.zip'));
        $this->assertFileDoesNotExist($this->folder.'/clinic-backup-20261101-100000.zip');
        $this->assertFileExists($this->folder.'/clinic-backup-20261133-100000.zip');
    }

    public function test_inspect_rejects_a_file_that_is_not_a_backup(): void
    {
        file_put_contents($this->folder.'/notes.zip', 'not a zip');

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('That file is not a readable backup.');
        $this->backups()->inspect($this->folder.'/notes.zip');
    }

    public function test_inspect_rejects_a_backup_from_a_newer_app(): void
    {
        $zip = new ZipArchive;
        $zip->open($this->folder.'/future.zip', ZipArchive::CREATE);
        $zip->addFromString('manifest.json', json_encode(['app' => 'clinic', 'format' => 99]));
        $zip->close();

        $this->expectExceptionMessage('That backup was made by a newer version of the app. Update the app first.');
        $this->backups()->inspect($this->folder.'/future.zip');
    }

    public function test_restore_brings_back_the_database_and_files_and_keeps_the_folder_setting(): void
    {
        $this->patient(['full_name' => 'Original']);
        file_put_contents($this->files.'/private/report.pdf', 'original');
        $backup = $this->backups()->create();

        Patient::query()->delete();
        $this->patient(['full_name' => 'Later']);
        file_put_contents($this->files.'/private/report.pdf', 'changed');
        file_put_contents($this->files.'/private/new.pdf', 'new');

        $manifest = $this->backups()->restore($backup);

        $this->assertSame(1, $manifest['counts']['patients']);
        $this->assertSame(['Original'], Patient::query()->pluck('full_name')->all());
        $this->assertSame('original', file_get_contents($this->files.'/private/report.pdf'));
        $this->assertFileDoesNotExist($this->files.'/private/new.pdf');
        $this->assertSame($this->folder, app(Settings::class)->get(DesktopBackup::SETTING_FOLDER));
    }

    public function test_back_up_now_as_json_for_any_signed_in_user(): void
    {
        $this->actingAs($this->receptionist())->postJson(route('desktop.backups.store'))
            ->assertOk()->assertJson(['ok' => true]);

        $this->assertCount(1, glob($this->folder.'/clinic-backup-*.zip'));
        $this->assertDatabaseHas('activity_logs', ['action' => 'backup_created']);
    }

    public function test_admin_chooses_the_backup_folder_with_the_native_dialog(): void
    {
        $chosen = $this->work.DIRECTORY_SEPARATOR.'usb';
        File::ensureDirectoryExists($chosen);
        Http::fake(['*dialog/open' => Http::response(['result' => [$chosen]])]);

        $this->actingAs($this->admin())->from(route('settings.edit'))->post(route('desktop.backups.folder'))
            ->assertRedirect(route('settings.edit'))->assertSessionHas('success', 'Backups will be saved to '.$chosen);

        $this->assertSame($chosen, $this->backups()->folder());
        Http::assertSent(fn ($request) => str_ends_with($request->url(), 'dialog/open'));
    }

    public function test_a_missing_folder_is_refused(): void
    {
        Http::fake(['*dialog/open' => Http::response(['result' => [$this->work.DIRECTORY_SEPARATOR.'missing']])]);

        $this->actingAs($this->admin())->from(route('settings.edit'))->post(route('desktop.backups.folder'))
            ->assertSessionHas('error', 'That folder cannot be written to. Choose another one.');

        $this->assertSame($this->folder, $this->backups()->folder());
    }

    public function test_only_administrators_change_the_folder_or_restore(): void
    {
        foreach ([$this->doctor(), $this->receptionist(), $this->labTech()] as $user) {
            $this->actingAs($user)->post(route('desktop.backups.folder'))->assertForbidden();
            $this->actingAs($user)->post(route('desktop.restore.choose'))->assertForbidden();
            $this->actingAs($user)->get(route('desktop.restore.confirm'))->assertForbidden();
            $this->actingAs($user)->post(route('desktop.restore'), ['confirm' => '1'])->assertForbidden();
        }
    }

    public function test_restore_flow_confirms_then_restores_and_signs_out(): void
    {
        $admin = $this->admin();
        $this->patient(['full_name' => 'Original']);
        $backup = $this->backups()->create();
        $this->patient(['full_name' => 'Later']);
        Http::fake(['*dialog/open' => Http::response(['result' => [$backup]])]);

        $this->actingAs($admin)->post(route('desktop.restore.choose'))->assertRedirect(route('desktop.restore.confirm'));
        $this->get(route('desktop.restore.confirm'))->assertOk()
            ->assertSee(basename($backup))->assertSee('Restore this backup');

        $this->post(route('desktop.restore'))->assertSessionHasErrors(['confirm' => 'Tick the box to confirm the restore.']);
        $this->assertSame(2, Patient::query()->count());

        $this->post(route('desktop.restore'), ['confirm' => '1'])
            ->assertRedirect(route('login'))->assertSessionHas('success');

        $this->assertGuest();
        $this->assertSame(['Original'], Patient::query()->pluck('full_name')->all());
        // The safety backup made before the restore is in the folder too.
        $this->assertCount(2, glob($this->folder.'/clinic-backup-*.zip'));
        $this->assertDatabaseHas('activity_logs', ['action' => 'backup_restored']);
    }

    public function test_choosing_a_damaged_backup_shows_an_error(): void
    {
        file_put_contents($this->folder.'/bad.zip', 'nope');
        Http::fake(['*dialog/open' => Http::response(['result' => [$this->folder.'/bad.zip']])]);

        $this->actingAs($this->admin())->from(route('settings.edit'))->post(route('desktop.restore.choose'))
            ->assertRedirect(route('settings.edit'))->assertSessionHas('error', 'That file is not a readable backup.');
    }

    public function test_quit_asks_electron_to_close_the_app(): void
    {
        Http::fake();

        $this->actingAs($this->doctor())->postJson(route('desktop.quit'))->assertOk()->assertJson(['ok' => true]);

        Http::assertSent(fn ($request) => str_ends_with($request->url(), 'app/quit'));
    }

    public function test_dashboard_warns_when_backups_are_overdue(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('dashboard'))->assertOk()->assertSee('No backup has been made yet.');

        app(Settings::class)->set([DesktopBackup::SETTING_LAST => now()->subDays(4)->toIso8601String()]);
        $this->get(route('dashboard'))->assertSee('data-backup-warning', false)->assertSee('Back up now');

        $this->backups()->create();
        $this->get(route('dashboard'))->assertDontSee('data-backup-warning', false);
    }

    public function test_settings_page_shows_the_backups_card_on_the_desktop_only(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('settings.edit'))->assertSee('Choose backup folder')->assertSee($this->folder);

        config(['clinic.desktop' => false]);
        $this->get(route('settings.edit'))->assertDontSee('Choose backup folder');
    }

    public function test_scheduled_backup_runs_once_a_day(): void
    {
        $this->app->forgetInstance(Schedule::class);
        $this->app->singleton(Schedule::class, fn () => new Schedule);
        ScheduleFacade::clearResolvedInstance(Schedule::class);
        require base_path('routes/console.php');

        $event = collect(app(Schedule::class)->events())
            ->first(fn (Event $e) => str_contains((string) $e->command, 'clinic:desktop-backup'));
        $this->assertNotNull($event);
        Carbon::setTestNow(now()->setTime(10, 5));
        $this->assertTrue($event->filtersPass($this->app));

        $this->artisan('clinic:desktop-backup')->expectsOutputToContain('Backup written to')->assertSuccessful();
        $this->artisan('clinic:desktop-backup')->expectsOutput('A backup was already made today.')->assertSuccessful();
        $this->assertCount(1, glob($this->folder.'/clinic-backup-*.zip'));
    }
}
