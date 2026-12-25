<?php

namespace App\Support\Desktop;

use App\Support\Settings;
use FilesystemIterator;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SQLite3;
use Throwable;
use ZipArchive;

/**
 * Desktop backups without mysqldump.
 *
 * A backup is one zip:
 *   manifest.json    app, format, app version, creation time, migrations and record counts
 *   database.sqlite  a consistent copy of the live database made with VACUUM INTO (safe while in use)
 *   files/...        everything under storage/app (uploads, lab reports, logo)
 *
 * Restore copies the backup database into the live file with SQLite's online backup API, which takes
 * the proper locks instead of swapping files (Windows refuses to replace a file the queue worker has
 * open). The web/Docker deployment keeps using spatie/laravel-backup and never calls this class.
 */
class DesktopBackup
{
    public const FORMAT = 1;

    public const KEEP = 30;

    public const PATTERN = 'clinic-backup-*.zip';

    public const SETTING_FOLDER = 'backup_folder';

    public const SETTING_LAST = 'last_backup_at';

    /** Tables summarised in the manifest so a restore can show what it contains. */
    private const COUNTED = ['users', 'patients', 'appointments', 'visits', 'consultations', 'prescriptions', 'laboratory_reports'];

    public function __construct(
        private readonly Settings $settings,
        private readonly ?string $connection = null,
        private readonly ?string $filesRoot = null,
    ) {}

    public function folder(): string
    {
        $folder = trim((string) $this->settings->get(self::SETTING_FOLDER));

        return $folder !== '' ? $folder : storage_path('backups');
    }

    public function lastBackupAt(): ?Carbon
    {
        $value = $this->settings->get(self::SETTING_LAST);

        return blank($value) ? null : Carbon::parse((string) $value);
    }

    public function backedUpToday(): bool
    {
        return $this->lastBackupAt()?->isToday() ?? false;
    }

    /** Overdue when there has never been a backup or the last one is older than $days days. */
    public function overdue(int $days = 3): bool
    {
        $last = $this->lastBackupAt();

        return $last === null || $last->lt(now()->subDays($days));
    }

    /** Create a backup in the backup folder and return its path. */
    public function create(): string
    {
        $folder = $this->folder();
        File::ensureDirectoryExists($folder);
        if (! is_writable($folder)) {
            throw new BackupException("The backup folder is not writable: $folder");
        }

        $work = $this->tempDir();
        try {
            $db = $work.DIRECTORY_SEPARATOR.'database.sqlite';
            $this->db()->statement('VACUUM INTO '.$this->quote($db));

            // Two backups in the same second (the safety copy made just before a restore) must not
            // overwrite each other; stepping the stamp forward keeps names unique and in time order.
            $stamp = now()->toImmutable();
            do {
                $zipPath = $folder.DIRECTORY_SEPARATOR.'clinic-backup-'.$stamp->format('Ymd-His').'.zip';
                $stamp = $stamp->addSecond();
            } while (file_exists($zipPath) || file_exists($zipPath.'.part'));
            $partial = $zipPath.'.part';
            $zip = new ZipArchive;
            if ($zip->open($partial, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new BackupException("Could not create a backup file in $folder");
            }
            $zip->addFromString('manifest.json', json_encode($this->manifest($db), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $zip->addFile($db, 'database.sqlite');
            foreach ($this->storedFiles($folder) as $absolute => $relative) {
                $zip->addFile($absolute, 'files/'.$relative);
            }
            if (! $zip->close()) {
                throw new BackupException('Could not finish writing the backup file.');
            }
            rename($partial, $zipPath);
        } finally {
            File::deleteDirectory($work);
        }

        $this->settings->set([self::SETTING_LAST => now()->toIso8601String()]);
        $this->prune();

        return $zipPath;
    }

    /**
     * Backups in the backup folder, newest first, keyed by file name. The launcher's restore list offers
     * only these names, so a request can never point the restore at another path.
     *
     * @return array<string, string> file name => full path
     */
    public function available(): array
    {
        $files = glob($this->folder().DIRECTORY_SEPARATOR.self::PATTERN) ?: [];
        rsort($files); // names sort by timestamp

        $list = [];
        foreach ($files as $file) {
            if (is_file($file)) {
                $list[basename($file)] = $file;
            }
        }

        return $list;
    }

    /** Keep the newest KEEP backups in the backup folder; delete older ones. */
    public function prune(): int
    {
        $files = glob($this->folder().DIRECTORY_SEPARATOR.self::PATTERN) ?: [];
        rsort($files); // names sort by timestamp

        $removed = 0;
        foreach (array_slice($files, self::KEEP) as $old) {
            $removed += (int) @unlink($old);
        }

        return $removed;
    }

    /**
     * Validate a backup without changing anything and return its manifest.
     *
     * @return array<string, mixed>
     */
    public function inspect(string $zipPath): array
    {
        $work = $this->tempDir();
        try {
            return $this->extract($zipPath, $work, withFiles: false);
        } finally {
            File::deleteDirectory($work);
        }
    }

    /**
     * Replace the live database and stored files with a backup. The caller takes a safety backup first.
     *
     * @return array<string, mixed> the restored backup's manifest
     */
    public function restore(string $zipPath): array
    {
        if (! class_exists(SQLite3::class)) {
            throw new BackupException('This build of the app cannot restore backups (the PHP sqlite3 extension is missing).');
        }

        $work = $this->tempDir();
        try {
            $manifest = $this->extract($zipPath, $work, withFiles: true);
            $keepFolder = $this->settings->get(self::SETTING_FOLDER);

            $connection = $this->db();
            $live = $connection->getDatabaseName();
            $connection->disconnect();

            $source = new SQLite3($work.DIRECTORY_SEPARATOR.'database.sqlite', SQLITE3_OPEN_READONLY);
            $target = new SQLite3($live);
            $target->busyTimeout(15000);
            $ok = $source->backup($target);
            $source->close();
            $target->close();
            if (! $ok) {
                throw new BackupException('The database is busy. Close other windows and try again.');
            }

            Desktop::purgeConnection($this->connection);
            $this->replaceFiles($work.DIRECTORY_SEPARATOR.'files');

            // A backup from an earlier version gets the newer migrations applied.
            Artisan::call('migrate', ['--force' => true, '--database' => $this->connection ?? DB::getDefaultConnection()]);

            $this->settings->flush();
            // The backup folder belongs to this laptop, not to the backup.
            $this->settings->set([self::SETTING_FOLDER => $keepFolder]);

            return $manifest;
        } finally {
            File::deleteDirectory($work);
        }
    }

    /** @return array<string, mixed> */
    private function extract(string $zipPath, string $work, bool $withFiles): array
    {
        $zip = new ZipArchive;
        if (! is_file($zipPath) || $zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new BackupException('That file is not a readable backup.');
        }

        try {
            $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
            if (! is_array($manifest) || ($manifest['app'] ?? null) !== 'clinic' || ! isset($manifest['format'])) {
                throw new BackupException('That file is not a clinic backup.');
            }
            if ((int) $manifest['format'] > self::FORMAT) {
                throw new BackupException('That backup was made by a newer version of the app. Update the app first.');
            }

            $db = $work.DIRECTORY_SEPARATOR.'database.sqlite';
            $stream = $zip->getStream('database.sqlite');
            if ($stream === false) {
                throw new BackupException('The backup has no database.');
            }
            $out = fopen($db, 'wb');
            stream_copy_to_stream($stream, $out);
            fclose($out);
            fclose($stream);

            $this->checkDatabase($db);

            if ($withFiles) {
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $name = (string) $zip->getNameIndex($i);
                    if (! str_starts_with($name, 'files/') || str_ends_with($name, '/')) {
                        continue;
                    }
                    $relative = substr($name, 6);
                    if ($relative === '' || str_contains($relative, '..') || str_contains($relative, ':') || str_starts_with($relative, '/') || str_contains($relative, '\\')) {
                        throw new BackupException('The backup contains an unsafe file name.');
                    }
                    $dest = $work.DIRECTORY_SEPARATOR.'files'.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
                    File::ensureDirectoryExists(dirname($dest));
                    $in = $zip->getStream($name);
                    $out = fopen($dest, 'wb');
                    stream_copy_to_stream($in, $out);
                    fclose($out);
                    fclose($in);
                }
            }
        } finally {
            $zip->close();
        }

        return $manifest;
    }

    private function checkDatabase(string $path): void
    {
        try {
            $pdo = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $integrity = $pdo->query('PRAGMA integrity_check')->fetchColumn();
            $hasMigrations = (bool) $pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'migrations'")->fetchColumn();
            $migrations = $hasMigrations ? $pdo->query('SELECT migration FROM migrations')->fetchAll(PDO::FETCH_COLUMN) : [];
            $pdo = null;
        } catch (Throwable) {
            throw new BackupException('The database in that backup is damaged.');
        }

        if ($integrity !== 'ok') {
            throw new BackupException('The database in that backup is damaged.');
        }
        if (! $hasMigrations) {
            throw new BackupException('The backup database is not a clinic database.');
        }
        if (array_diff($migrations, $this->knownMigrations())) {
            throw new BackupException('That backup was made by a newer version of the app. Update the app first.');
        }
    }

    /** @return array<string, mixed> */
    private function manifest(string $db): array
    {
        $pdo = new PDO('sqlite:'.$db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        $counts = [];
        foreach (array_intersect(self::COUNTED, $tables) as $table) {
            $counts[$table] = (int) $pdo->query("SELECT COUNT(*) FROM \"$table\"")->fetchColumn();
        }
        $migrations = in_array('migrations', $tables, true) ? $pdo->query('SELECT migration FROM migrations ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) : [];
        $pdo = null;

        return [
            'app' => 'clinic',
            'format' => self::FORMAT,
            'app_version' => (string) config('nativephp.version'),
            'created_at' => now()->toIso8601String(),
            'migrations' => count($migrations),
            'last_migration' => end($migrations) ?: null,
            'counts' => $counts,
        ];
    }

    /** @return list<string> */
    private function knownMigrations(): array
    {
        $migrator = app('migrator');

        return array_keys($migrator->getMigrationFiles(array_merge([database_path('migrations')], $migrator->paths())));
    }

    /** @return array<string, string> absolute path => path relative to storage/app, using "/" */
    private function storedFiles(string $skipFolder): array
    {
        $root = $this->root();
        if (! is_dir($root)) {
            return [];
        }
        $skip = rtrim((string) realpath($skipFolder), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        $files = [];
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($items as $file) {
            $path = $file->getPathname();
            if (! $file->isFile() || $file->getFilename() === '.gitignore' || str_starts_with($path, $skip)) {
                continue;
            }
            $files[$path] = str_replace('\\', '/', substr($path, strlen($root) + 1));
        }

        return $files;
    }

    private function replaceFiles(string $from): void
    {
        $root = $this->root();
        $keep = rtrim((string) realpath($this->folder()), DIRECTORY_SEPARATOR);
        File::ensureDirectoryExists($root);

        foreach (File::directories($root) as $dir) {
            if ($keep !== '' && str_starts_with($keep.DIRECTORY_SEPARATOR, rtrim((string) realpath($dir), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)) {
                continue; // never delete a backup folder that the user placed inside storage/app
            }
            File::deleteDirectory($dir);
        }
        foreach (File::files($root) as $file) {
            if ($file->getFilename() !== '.gitignore') {
                File::delete($file->getPathname());
            }
        }
        if (is_dir($from)) {
            File::copyDirectory($from, $root);
        }
    }

    private function root(): string
    {
        return rtrim($this->filesRoot ?? storage_path('app'), '\\/');
    }

    private function db(): Connection
    {
        $connection = DB::connection($this->connection);
        if ($connection->getDriverName() !== 'sqlite') {
            throw new BackupException('Desktop backups need the SQLite database.');
        }

        return $connection;
    }

    private function quote(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }

    private function tempDir(): string
    {
        $dir = storage_path('framework'.DIRECTORY_SEPARATOR.'backup-'.Str::random(12));
        File::ensureDirectoryExists($dir);

        return $dir;
    }
}
