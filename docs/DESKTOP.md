# Desktop app (Windows, offline)

The clinic can also ship as an offline Windows desktop app, built with
[NativePHP Desktop v2](https://nativephp.com) (`nativephp/desktop`). The app installs from a single
`.exe`. It bundles its own PHP 8.3 runtime and Electron shell and stores its data in a local SQLite database.
The target laptop needs **no** PHP, MySQL, Composer, Node or Laragon.

The web/VPS deployment ([DEPLOYMENT.md](DEPLOYMENT.md)) is unchanged. It still runs on MySQL, the Docker
image, the queue and scheduler containers, and spatie/laravel-backup. Desktop-only behaviour is switched on
only when the app runs inside NativePHP (or when `CLINIC_DESKTOP=true` is set for local testing). See
`App\Support\Desktop\Desktop::running()`.

## Installer or launcher?

There are two desktop builds of the same app. This page is about the **installer**. The **portable launcher** is
described in [LAUNCHER.md](LAUNCHER.md).

|                         | Installer (NativePHP)                         | Portable launcher                            |
|-------------------------|-----------------------------------------------|----------------------------------------------|
| Build command           | `composer desktop:build`                      | `composer launcher:build`                    |
| The clinic gets         | An installer                                  | One exe that is copied and started           |
| Window                  | Electron, bundled                             | Microsoft Edge, already part of Windows      |
| Size                    | About 145 MB                                  | Target under 80 MB (not measured yet)        |
| Data                    | `%APPDATA%`                                   | `%LOCALAPPDATA%\ClinicMS\data`               |
| Save, print, folder box | Native windows                                | Edge's own download and print, typed folder  |
| Updates                 | Run the new installer                         | Exit, then start the new exe                 |

Use the launcher for old or small PCs (4 GB RAM, slow disk) and where nothing may be installed. Use the installer
where native dialogs matter or Edge is missing. The two keep **separate data**. Move between them with a backup and
a restore.

## How the desktop app differs from the web deployment

| Area           | Web / VPS                                 | Desktop                                                                                       |
|----------------|-------------------------------------------|-----------------------------------------------------------------------------------------------|
| Database       | MySQL                                     | SQLite in the user's app-data folder (`nativephp` connection, WAL mode)                       |
| First user     | `php artisan db:seed` / manual            | First-run setup screen creates the first administrator                                        |
| Roles, labs    | Seeders                                   | Re-synced automatically after every migrate; the lab test catalogue is seeded only if empty   |
| Queue          | `queue` container                         | NativePHP queue worker on the `default` queue (database driver)                               |
| Scheduler      | `scheduler` container, `dailyAt()`        | Daily catch-up: each task runs once per day, as soon as the app is open at or after its time |
| Backups        | spatie/laravel-backup                     | Zip backups to a chosen folder, restore from the Settings page, prompt on exit                |
| PDFs, printing | Browser                                   | Built-in Chromium PDF viewer, native Save dialog, native print                                |

## Build machine prerequisites

These are only needed on the machine that **builds** the installer, not on the clinic laptop.

- Windows 10/11 x64
- PHP 8.3 with the usual Laravel extensions, plus `pdo_sqlite`, `sqlite3` and `zip`
- Composer 2
- Node.js 20+ and npm
- Network access for the first build. electron-builder downloads Electron, NSIS and 7-Zip, and NativePHP
  downloads the PHP runtime unless it is already in `nativephp/binaries/` or provided by `nativephp/php-bin`.

```bash
composer install
```

```bash
npm install
```

## Running in development

```bash
composer desktop:dev
```

This runs `php artisan native:run` (the Electron window) and `npm run dev` (Vite) together. The dev app uses
its own SQLite database in NativePHP's dev app-data folder. Your MySQL `.env` settings are not used for it.
DevTools are available only while `APP_DEBUG=true`.

## Building the installer

```bash
composer desktop:build
```

This clears the config cache and runs `php artisan native:build win x64`. The output is:

```
nativephp/electron/dist/Clinic Management System-<version>-setup.exe
```

The installer is an NSIS one-click, per-user install (no admin rights needed), about 145 MB. The `dist`
folder is git-ignored.

App metadata lives in `config/nativephp.php` and can be overridden from the build machine's environment:

| Key                     | Default                  |
|-------------------------|--------------------------|
| `NATIVEPHP_APP_ID`      | `com.clinic.management`  |
| `NATIVEPHP_APP_VERSION` | `1.0.0`                  |

Bump `NATIVEPHP_APP_VERSION` for every release. **Do not change the app id after the first install.**
Windows uses it to find the existing installation and its data folder.

### Secrets: what goes into the build

The developer `.env` is **never** copied as-is. `App\Support\Desktop\DesktopBuilder` (bound in
`DesktopServiceProvider`) replaces NativePHP's env cleanup:

- **Allowlist only.** It keeps only the keys in `DesktopBuilder::ALLOWED_KEYS`: `APP_NAME`, locale and
  timezone keys, `BCRYPT_ROUNDS`, `LOG_*`, `CLINIC_NAME`, `LAB_REPORT_MAX_KB` and the `NATIVEPHP_APP_*` keys.
  Everything else is dropped, including all `DB_*`, `MAIL_*`, `AWS_*`, backup passwords and API keys.
- **Forced values.** `APP_ENV=production` and `APP_DEBUG=false`. `LOG_*` keys are copied from the build
  machine's `.env`, so set `LOG_LEVEL=warning` (or higher) there before a release build.
- **APP_KEY.** It takes `DESKTOP_APP_KEY` from the build machine's environment, if set. Otherwise it
  generates a fresh key for every build. The developer's `APP_KEY` is never shipped.

> **Set `DESKTOP_APP_KEY` for release builds.** Without it, each new version ships a different key, and
> installing an update signs everyone out (sessions and remember-me cookies become invalid). Generate one
> with `php artisan key:generate --show` and keep it in your password manager, not in git.

`cleanup_exclude_files` in `config/nativephp.php` also keeps development files out of the bundle: tests,
docs, Docker and CI files, `.env*`, local databases, logs, `node_modules`, the build output and similar.
`tests/Feature/Desktop/DesktopBuildConfigTest.php` checks both rules.

To verify a build yourself, open
`nativephp/electron/resources/app/.env` (or the copy inside the built app) and check that only allowlisted
keys are present.

## First run on the clinic laptop

1. Run the setup `.exe`. Windows SmartScreen may warn about an unknown publisher (see
   [Code signing](#code-signing)).
2. On first launch, NativePHP creates the SQLite database and runs the migrations. The roles, permissions
   and lab test catalogue are created automatically (`DesktopBootstrap`). No demo data is added.
3. The **first-run setup** screen asks for the clinic administrator's name, email and password. Once any
   user exists (soft-deleted users included), the screen is locked for good.
4. Sign in as that administrator and create the other staff accounts (doctor, receptionist, lab
   technician) under Users.

Upgrades work the same way. Install the new `.exe` over the old one. Pending migrations run on launch and
roles and permissions are re-synced. Existing data is kept.

## Where data is stored

Everything lives in the per-user app-data folder that NativePHP/Electron picks for the app id, under
`%APPDATA%`:

- `database/database.sqlite`, plus its `-wal` and `-shm` files
- `storage/app`: uploaded lab reports and other files
- `storage/backups`: the default backup folder

Uninstalling the app leaves this folder in place, so reinstalling keeps the data. Delete it by hand only
when the data is really no longer needed, and back it up first.

SQLite is tuned in `DesktopServiceProvider` (WAL journal, `busy_timeout`, `synchronous=NORMAL`,
`transaction_mode`) so that the window, the queue worker and the scheduler can share the database safely.

## Backups and restore

Backups are handled by `App\Support\Desktop\DesktopBackup` and `DesktopBackupController`. These routes
return 404 outside the desktop app.

A backup is a zip named `clinic-backup-<timestamp>.zip`. It contains:

- `manifest.json`: when the backup was made, the app version and row counts
- `database.sqlite`: a consistent snapshot made with `VACUUM INTO`
- `files/`: the contents of `storage/app`

When backups happen:

- **Daily.** An automatic backup runs at 10:00, or as soon as the app is opened after 10:00 if it was
  closed at that time.
- **On demand.** Any signed-in user can click "Back up now".
- **On exit.** "Exit the app" in the user menu asks whether to back up first.
- **Before a restore.** A safety backup of the current data is always taken first.

Further rules:

- **Retention.** The newest 30 backups in the folder are kept, and older ones are deleted.
- **Overdue warning.** The dashboard warns when the last backup is more than 3 days old.
- **Folder.** Only users with `settings.manage` (administrators) can change the backup folder, in
  Settings. Choose a USB drive or a synced folder (OneDrive etc.) so a backup survives a dead laptop. The
  default is `storage/backups` inside the app-data folder, which is on the same disk.

To **restore** (administrators only): open Settings, then "Restore a backup", pick a zip and check the
manifest. Tick the confirmation and restore. The database is replaced using SQLite's online backup API, the
uploaded files are replaced, and newer migrations are applied if the backup came from an older version.
Everyone is then signed out, so sign in with an account from the backup.

> Closing the window with the title-bar **X** quits without the backup prompt. Train staff to use
> "Exit the app", or rely on the daily backup.

## Scheduler and queue

`routes/console.php` registers the daily tasks. In desktop mode they go through
`App\Support\Desktop\DailyCatchUp`, which runs each task once per calendar day, at or after its time. The
last run is stored in `clinic_settings` as `task_last_run.<name>`.

| Task                       | Time  |
|----------------------------|-------|
| `clinic:daily-maintenance` | 00:15 |
| `clinic:desktop-backup`    | 10:00 |

The web deployment keeps its plain `dailyAt()` schedule.

The NativePHP queue worker (`queue_workers` in `config/nativephp.php`) processes the `default` queue. Today
its only job is the in-app lab result notifications.

## PDFs, downloads and printing

The main window is set up in `NativeAppServiceProvider`. It is 1280×800 (minimum 1024×680), remembers its
size and position, and has no menu bar.

- **PDFs.** Prescriptions and lab reports open in Chromium's built-in PDF viewer (`plugins: true`), which
  has its own print and save buttons.
- **Downloads.** Excel and PDF exports open the native Windows "Save as" dialog.
- **PHP limits.** Set through the window's `phpIni`: 512 MB memory, 20 MB uploads, 25 MB POST.

## Tests

```bash
composer test
```

These run with the normal suite:

- `tests/Feature/Desktop/DesktopBuildConfigTest.php`: the env allowlist, the forced values, the APP_KEY
  replacement and the build exclusions.
- `tests/Feature/Desktop/DesktopPageSmokeTest.php`: the main pages for all four roles in desktop mode on
  SQLite, and the admin-only backup and restore routes.
- The rest of `tests/Feature/Desktop/` covers backups and restore, first-run setup, daily catch-up, the env
  builder, PDFs and downloads, desktop-mode detection and SQLite-safe sequence numbers.

## Troubleshooting

- **"Windows protected your PC" / SmartScreen.** The installer is unsigned. Click "More info", then "Run
  anyway", or sign the build (see [Code signing](#code-signing)).
- **Smart App Control blocks the app or `php.exe`.** On Windows 11 machines with Smart App Control on,
  unsigned binaries are blocked outright ("An Application Control policy has blocked this file"), and
  there is no "Run anyway". Sign the build, or turn Smart App Control off on that laptop (Windows
  Security → App & browser control). On many Windows builds it cannot be turned back on without
  resetting Windows, so signing is the better fix.
- **"Database is locked".** This should not happen with WAL and `busy_timeout`. If it does, close the
  app completely (check Task Manager for leftover `php.exe`) and reopen it.
- **First build fails while downloading.** The build machine needs internet for Electron, NSIS and the
  PHP runtime. Later builds use the cache.
- **A "file source doesn't exist … extras" warning during the build** is harmless.
- **Logs.** `storage/logs` in the app-data folder.

## Code signing

The current build is **unsigned**. For a real rollout, buy a code-signing certificate (an EV or OV
certificate, or Azure Trusted Signing) and configure it for electron-builder. Signing avoids the SmartScreen
warning and is required on PCs with Smart App Control on. See NativePHP's publishing docs for the
environment variables the build reads.

## Known limits and open decisions

What is not yet verified on a real install:

- The installed app has not been tried on a clean laptop. The build ran, but the bundled `php.exe` was
  blocked by Smart App Control on the build PC, so the exit prompt, the folder picker and all four roles
  in the packaged app are unchecked. They are covered by tests in desktop mode.
- The bundled PHP's extension list (`pdo_sqlite`, `sqlite3`, `zip`, `gd`, `mbstring`, `intl`, `fileinfo`,
  `openssl`) was read from the binary, not checked with `php -m`. Excel export depends on `zip`, `gd` and
  `xml`.

Decisions still open:

- **Code signing.** Which certificate to use, and who holds it.
- **`DESKTOP_APP_KEY`.** It must be set for release builds, otherwise every upgrade signs users out.
- **App id `com.clinic.management`.** Confirm it before the first real install, because it cannot change
  afterwards.
- **Backup retention (30), daily time (10:00) and overdue threshold (3 days).** These are constants in
  `DesktopBackup`.
- **Window X skips the backup prompt.** This could be changed to intercept the close.
- **Who can back up.** Any signed-in user can make a backup (by design). Restore and the folder setting
  are admin-only.
- **Uninstall keeps app data.** This is intentional. Document it for the clinic.
- **SQLite IMMEDIATE transactions** need PHP 8.4's `Pdo\Sqlite`. On 8.3 the `transaction_mode` setting
  is best effort, and `busy_timeout` covers contention.
- **Child windows** (PDF pop-ups) use Electron's default size.
- **Queue retries** use the Laravel defaults.
