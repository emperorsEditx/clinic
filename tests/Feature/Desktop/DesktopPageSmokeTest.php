<?php

namespace Tests\Feature\Desktop;

use App\Models\User;
use App\Support\Desktop\DesktopBackup;
use App\Support\Settings;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Feature\PageSmokeTest;

/**
 * The full every-page, every-role smoke test and role access matrix, re-run with desktop mode on,
 * plus the desktop-only screens (backups, restore) for each role.
 */
class DesktopPageSmokeTest extends PageSmokeTest
{
    private string $backupFolder;

    protected function setUp(): void
    {
        parent::setUp();

        config(['clinic.desktop' => true]);
        $this->backupFolder = storage_path('framework/testing/desktop-smoke-'.Str::random(8));
        File::ensureDirectoryExists($this->backupFolder);
        app(Settings::class)->set([DesktopBackup::SETTING_FOLDER => $this->backupFolder]);
    }

    protected function tearDown(): void
    {
        $folder = $this->backupFolder;
        parent::tearDown();
        File::deleteDirectory($folder);
    }

    public function test_desktop_mode_is_on_for_these_pages(): void
    {
        $admin = User::query()->where('email', 'admin@clinic.test')->first();

        $this->actingAs($admin)->get(route('settings.edit'))->assertOk()->assertSee('Back up now');
    }

    /** Anyone may back up (the exit prompt offers it to everyone); only administrators change the folder or restore. */
    public function test_only_administrators_can_change_the_backup_folder_or_restore(): void
    {
        foreach (['doctor', 'reception', 'lab'] as $who) {
            $user = User::query()->where('email', "$who@clinic.test")->first();
            $this->actingAs($user)->post(route('desktop.backups.folder'))->assertForbidden();
            $this->actingAs($user)->post(route('desktop.restore.choose'))->assertForbidden();
            $this->actingAs($user)->get(route('desktop.restore.confirm'))->assertForbidden();
            $this->actingAs($user)->post(route('desktop.restore'), ['confirm' => 1])->assertForbidden();
        }

        $admin = User::query()->where('email', 'admin@clinic.test')->first();
        // No backup chosen yet, so the confirm page sends the administrator back to settings.
        $this->actingAs($admin)->get(route('desktop.restore.confirm'))->assertRedirect(route('settings.edit'));
    }
}
