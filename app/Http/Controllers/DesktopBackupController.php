<?php

namespace App\Http\Controllers;

use App\Services\AuditLogger;
use App\Support\Desktop\BackupException;
use App\Support\Desktop\Desktop;
use App\Support\Desktop\DesktopBackup;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Native\Desktop\Dialog;
use Native\Desktop\Facades\App as NativeApp;
use Throwable;

/**
 * Desktop-only backups: folder choice, back up now, restore and the exit prompt. Every action returns 404
 * on the web/Docker deployment, which keeps using spatie/laravel-backup.
 */
class DesktopBackupController extends Controller
{
    private const SESSION_RESTORE = 'desktop_restore_path';

    public function __construct(private readonly DesktopBackup $backups) {}

    /** Any signed-in user may back up (the exit prompt offers it to everyone). */
    public function store(Request $request, AuditLogger $audit): JsonResponse|RedirectResponse
    {
        $this->desktopOnly();

        try {
            $path = $this->backups->create();
        } catch (Throwable $e) {
            Log::error('Desktop backup failed', ['exception' => $e]);
            $message = $e instanceof BackupException ? $e->getMessage() : 'The backup failed. See the log for details.';

            return $request->expectsJson()
                ? response()->json(['ok' => false, 'message' => $message], 500)
                : back()->with('error', $message);
        }

        $audit->log('backup_created', null, 'Backup created: '.basename($path));

        return $request->expectsJson()
            ? response()->json(['ok' => true, 'path' => $path])
            : back()->with('success', 'Backup saved to '.$path);
    }

    public function chooseFolder(Request $request, Settings $settings, AuditLogger $audit): RedirectResponse
    {
        $this->desktopOnly();
        $this->authorizeManage($request);

        $folder = Dialog::new()->title('Choose the backup folder')->defaultPath($this->backups->folder())
            ->button('Use this folder')->folders()->open();
        if (! is_string($folder) || $folder === '') {
            return back();
        }
        if (! is_dir($folder) || ! is_writable($folder)) {
            return back()->with('error', 'That folder cannot be written to. Choose another one.');
        }

        $old = $this->backups->folder();
        $settings->set([DesktopBackup::SETTING_FOLDER => $folder], $request->user()->id);
        $audit->log('settings_updated', null, 'Changed the backup folder', [DesktopBackup::SETTING_FOLDER => ['old' => $old, 'new' => $folder]]);

        return back()->with('success', 'Backups will be saved to '.$folder);
    }

    public function chooseRestore(Request $request): RedirectResponse
    {
        $this->desktopOnly();
        $this->authorizeManage($request);

        $file = Dialog::new()->title('Choose a backup to restore')->defaultPath($this->backups->folder())
            ->button('Restore this backup')->files()->filter('Clinic backup', ['zip'])->open();
        if (! is_string($file) || $file === '') {
            return back();
        }

        try {
            $this->backups->inspect($file);
        } catch (BackupException $e) {
            return back()->with('error', $e->getMessage());
        }
        $request->session()->put(self::SESSION_RESTORE, $file);

        return redirect()->route('desktop.restore.confirm');
    }

    public function confirmRestore(Request $request): View|RedirectResponse
    {
        $this->desktopOnly();
        $this->authorizeManage($request);

        $file = $request->session()->get(self::SESSION_RESTORE);
        try {
            $manifest = $file ? $this->backups->inspect($file) : null;
        } catch (BackupException $e) {
            return redirect()->route('settings.edit')->with('error', $e->getMessage());
        }
        if (! $manifest) {
            return redirect()->route('settings.edit');
        }

        return view('settings.restore', ['file' => $file, 'manifest' => $manifest]);
    }

    public function restore(Request $request, AuditLogger $audit): RedirectResponse
    {
        $this->desktopOnly();
        $this->authorizeManage($request);
        $request->validate(['confirm' => ['accepted']], ['confirm.accepted' => 'Tick the box to confirm the restore.']);

        $file = $request->session()->get(self::SESSION_RESTORE);
        if (! $file) {
            return redirect()->route('settings.edit');
        }

        try {
            $safety = $this->backups->create(); // the current data, in case the restore was a mistake
            $manifest = $this->backups->restore($file);
        } catch (Throwable $e) {
            Log::error('Desktop restore failed', ['exception' => $e]);
            $message = $e instanceof BackupException ? $e->getMessage() : 'The restore failed. Your data was not changed; see the log for details.';

            return redirect()->route('desktop.restore.confirm')->with('error', $message);
        }

        // The restored database has its own users and sessions: sign everyone out.
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $audit->log('backup_restored', null, 'Restored backup '.basename($file).' (made '.($manifest['created_at'] ?? '?').'); previous data saved to '.basename($safety));

        return redirect()->route('login')->with('success', 'Backup restored. Your previous data was saved to '.$safety.'. Sign in again.');
    }

    /** Close the desktop app (used by the exit prompt after it has offered a backup). */
    public function quit(): JsonResponse
    {
        $this->desktopOnly();
        NativeApp::quit();

        return response()->json(['ok' => true]);
    }

    private function desktopOnly(): void
    {
        abort_unless(Desktop::running(), 404);
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless($request->user()->can('settings.manage'), 403);
    }
}
