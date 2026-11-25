<?php

namespace App\Http\Controllers;

use App\Services\AuditLogger;
use App\Support\Desktop\BackupException;
use App\Support\Desktop\Desktop;
use App\Support\Desktop\DesktopBackup;
use App\Support\Settings;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Native\Desktop\Dialog;
use Native\Desktop\Facades\App as NativeApp;
use Throwable;

/**
 * Desktop-only backups: folder choice, back up now, restore and the exit prompt. Every action returns 404
 * on the web/Docker deployment, which keeps using spatie/laravel-backup.
 *
 * NativePHP mode uses native dialogs. Launcher mode (Edge --app) has none, so the folder is a typed path,
 * a restore is picked from the backup folder's list or uploaded, and Exit asks the launcher to stop.
 */
class DesktopBackupController extends Controller
{
    private const SESSION_RESTORE = 'desktop_restore_path';

    /** Uploaded backups wait here (outside storage/app, which a restore replaces) until confirmed. */
    private const UPLOAD_DIR = 'framework/restore-uploads';

    private const NOT_WRITABLE = 'That folder cannot be written to. Choose another one.';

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

        if (Desktop::isLauncher()) {
            $folder = $this->typedFolder($request);
        } else {
            $folder = Dialog::new()->title('Choose the backup folder')->defaultPath($this->backups->folder())
                ->button('Use this folder')->folders()->open();
            if (! is_string($folder) || $folder === '') {
                return back();
            }
        }
        if (! $this->writable($folder)) {
            return back()->withInput()->with('error', self::NOT_WRITABLE);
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

        if (Desktop::isLauncher()) {
            $file = $this->launcherRestoreFile($request);
        } else {
            $file = Dialog::new()->title('Choose a backup to restore')->defaultPath($this->backups->folder())
                ->button('Restore this backup')->files()->filter('Clinic backup', ['zip'])->open();
            if (! is_string($file) || $file === '') {
                return back();
            }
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
        $this->deleteUpload($file);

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

        if (Desktop::isLauncher()) {
            // The launcher polls for this file, then stops PHP, its workers and the Edge window it opened.
            $file = Desktop::dataPath(Desktop::SHUTDOWN_FILE);
            if ($file === null || @file_put_contents($file, now()->toIso8601String()) === false) {
                return response()->json(['ok' => false, 'message' => 'Could not ask the app to close. Use Exit in the tray icon menu.'], 500);
            }

            return response()->json(['ok' => true, 'launcher' => true]);
        }

        NativeApp::quit();

        return response()->json(['ok' => true]);
    }

    /** Launcher: the folder typed into the settings form, created if it does not exist yet. */
    private function typedFolder(Request $request): string
    {
        $data = $request->validate([
            'folder' => ['required', 'string', 'max:260', function (string $attribute, mixed $value, Closure $fail): void {
                $value = trim((string) $value);
                if (! self::isAbsolutePath($value)) {
                    $fail('Enter the full path of the folder, for example E:\Clinic backups.');
                } elseif (preg_match('~(^|[\\\\/])\.\.([\\\\/]|$)~', $value)) {
                    $fail('The folder path cannot contain "..".');
                }
            }],
        ], [], ['folder' => 'backup folder']);

        $folder = trim($data['folder']);
        // Keep "E:\" as the drive root; otherwise drop trailing separators.
        if (! preg_match('~^[A-Za-z]:[\\\\/]$~', $folder) && $folder !== '/') {
            $folder = rtrim($folder, '\\/');
        }
        if (! is_dir($folder)) {
            @mkdir($folder, 0755, true);
        }

        return $folder;
    }

    /** A drive path (C:\... or C:/...), a network share (\\server\share...) or, off Windows, /path. */
    private static function isAbsolutePath(string $path): bool
    {
        return (bool) preg_match('~^([A-Za-z]:[\\\\/]|\\\\\\\\[^\\\\/]+[\\\\/][^\\\\/]+|/)~', $path);
    }

    /** is_writable() is unreliable on Windows (ACLs, USB drives), so write and delete a probe file. */
    private function writable(string $folder): bool
    {
        if (! is_dir($folder)) {
            return false;
        }
        $probe = rtrim($folder, '\\/').DIRECTORY_SEPARATOR.'.clinic-write-test-'.Str::random(8);
        if (@file_put_contents($probe, 'ok') === false) {
            return false;
        }
        @unlink($probe);

        return true;
    }

    /** Launcher: a backup named from the backup folder's list, or an uploaded zip. */
    private function launcherRestoreFile(Request $request): string
    {
        $available = $this->backups->available();
        $request->validate([
            'backup' => ['nullable', 'required_without:upload', 'string', Rule::in(array_keys($available))],
            'upload' => ['nullable', 'required_without:backup', 'file', 'extensions:zip'],
        ], [
            'backup.required_without' => 'Choose a backup from the list or upload a backup file.',
            'upload.required_without' => 'Choose a backup from the list or upload a backup file.',
            'backup.in' => 'That backup is no longer in the backup folder.',
            'upload.extensions' => 'Upload a clinic backup .zip file.',
        ]);

        if ($request->filled('backup')) {
            return $available[$request->input('backup')];
        }

        // Keep only the latest upload: earlier ones were either restored or abandoned.
        $dir = storage_path(self::UPLOAD_DIR);
        File::deleteDirectory($dir);
        File::ensureDirectoryExists($dir);

        return $request->file('upload')->move($dir, 'upload-'.Str::random(12).'.zip')->getPathname();
    }

    /** An uploaded copy holds patient data and is not needed once restored. Never touches the backup folder. */
    private function deleteUpload(string $file): void
    {
        $dir = realpath(storage_path(self::UPLOAD_DIR));
        $path = realpath($file);
        if ($dir !== false && $path !== false && dirname($path) === $dir) {
            File::delete($path);
        }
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
