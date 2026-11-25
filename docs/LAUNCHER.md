# Portable launcher (Windows, offline)

The launcher is a second, lighter desktop build next to the NativePHP installer. It is **one file**,
`ClinicMS-<version>.exe`. The clinic copies it to a PC and double-clicks it. Nothing is installed on that PC:
no PHP, MySQL, Composer, Node or Laragon, and no administrator rights are needed.

The exe is a small Go program ([launcher/](../launcher)). It carries PHP, the FrankenPHP web server, the
Visual C++ runtime DLLs and the app inside itself, and shows the clinic in a Microsoft Edge app window. It
replaces neither the NativePHP build ([DESKTOP.md](DESKTOP.md)) nor the web deployment
([DEPLOYMENT.md](DEPLOYMENT.md)).

PHP code asks `App\Support\Desktop\Desktop::isLauncher()` whether it runs here. That is decided by
`CLINIC_DESKTOP_MODE=launcher`.

Target: Windows 10/11, 64-bit, 4 GB RAM, slow disk, no internet. Windows 7 and 8 are not supported.

> **Status.** Version 1.0.0 was built and started on the development PC (Windows 11, 25 November 2026). It has **not
> been tried on a clean Windows PC**, on Windows 10, or on a slow disk with 4 GB RAM. Nobody has clicked through the
> app in it yet. See [Known limits](#known-limits) and [Checks before a release](#checks-before-a-release).

| Measured (RAM after 1.5 to 2 minutes idle) | Target | Result |
|---|---|---|
| Exe size | under 80 MB | 73.9 MB |
| First start, no data | none | 50 s (6 s unpacking, 41 s creating the database, 3 s server) |
| Second start | under 5 s | 1.6 s, with the files still in the Windows file cache |
| Idle RAM without Edge, working set | under 150 MB | **about 169 MB after a second start, 244 MB after a first: over the target** |
| Idle RAM without Edge, private part | (same) | about 70 to 74 MB |

The working set counts pages of program files that Windows can drop when memory is needed, and counts DLLs shared
by two processes twice. The private part is memory that only this program uses. An idle PC with 4 GB RAM was not
tested.

## Build machine prerequisites

These are only needed on the machine that **builds** the exe.

- Windows 10/11 x64
- PHP 8.3 with the usual Laravel extensions, plus `pdo_sqlite`, `sqlite3` and `zip`
- Composer 2
- Node.js 20+ and npm
- Git
- Go 1.26 or newer. Either on `PATH`, or unzipped so that `build\launcher\go\bin\go.exe` exists, or passed with
  `-Go`.
- The FrankenPHP archive, pinned by version and SHA-256 in the build script. Pass `-Download` once to fetch it,
  or put it at `build\launcher\cache\frankenphp-1.13.6-windows-x86_64.zip` yourself.
- `vcruntime140.dll`, `vcruntime140_1.dll` and `msvcp140.dll` from the Visual C++ runtime. By default they are
  copied from `C:\Windows\System32`, and their Microsoft signature is checked. Use `-VcRuntimeDir` for another
  folder.

## Building the exe

```bash
composer launcher:build
```

The first time, when FrankenPHP is not in the cache yet, or to set a version:

```bash
powershell -NoProfile -ExecutionPolicy Bypass -File scripts\build-launcher.ps1 -Version 1.2.0 -Download
```

The result is `dist\ClinicMS-<version>.exe`. Without `-Version` the version is `NATIVEPHP_APP_VERSION` (environment,
then `.env`), then `1.0.0`. **Use a new version for every release**: each version unpacks into its own folder.

To check only the app part, without Go or FrankenPHP:

```bash
powershell -NoProfile -ExecutionPolicy Bypass -File scripts\build-launcher.ps1 -StageOnly
```

The script stages the files, installs production Composer packages, builds the front end, removes what the clinic
does not need, adds FrankenPHP, zips everything and compiles the launcher around the zip. It deletes files only
inside `build\launcher`.

### Secrets: what goes into the build

- Only files **tracked by git** under a fixed list of folders are staged. Your `.env`, databases, uploads and logs
  are ignored by git and cannot get in. A final check stops the build if something like that is found.
- A new `.env` is written from an allowlist (`$EnvKeys` in the script). It has **no `APP_KEY`**. Each clinic gets
  its own key on first start.
- The bundled `.env` sets `CLINIC_DESKTOP_MODE=launcher`, so the app refuses every request when it is started
  without the launcher's secret.

### Code signing

Without a certificate nothing is signed. Windows SmartScreen will warn, and **Smart App Control can block the program
completely**, with no "run anyway" button. A certificate is strongly recommended. Do not tell a clinic to turn the
protection off.

Signing only the exe may not be enough. It carries 38 programs and DLLs, and 35 of them are unsigned, because
FrankenPHP ships them that way. On the development PC, with Smart App Control on, the exe itself started, but Windows
blocked `php_mbstring.dll` once, during the first start. The start went on without it, and later processes loaded it.
If `php_pdo_sqlite.dll` or `php_openssl.dll` were blocked instead, the clinic would probably not start. So, when a
certificate is given, the build script signs the 35 bundled files as well as the exe. It stops if a file it signed has
no valid signature or no timestamp. **This has not been run with a real certificate yet.**

#### Getting a certificate

Both routes check the identity of the publisher, a company or a person. The owner has to do that and the payment
themselves. Prices and rules are from Microsoft's pages, read on 25 November 2026
([options](https://learn.microsoft.com/en-us/windows/apps/package-and-deploy/code-signing-options),
[Artifact Signing](https://learn.microsoft.com/en-us/azure/artifact-signing/quickstart)).

|                | Azure Artifact Signing                                  | OV certificate from a CA         |
|----------------|---------------------------------------------------------|----------------------------------|
| Cost           | about 10 USD a month                                    | about 150 to 300 USD a year      |
| Companies      | US, Canada, EU, UK; the second page lists eight more countries | worldwide                 |
| Persons        | US and Canada only                                      | an IV certificate, see below     |
| Key            | kept by Microsoft                                       | on a USB token or in a cloud HSM |
| Identity check | 1 to 30 business days, or longer                        | ask the CA                       |

The publisher of ClinicMS is a person. In the US or Canada, use Artifact Signing. Anywhere else, buy an IV
(individual) certificate from a CA, for example [SSL.com](https://www.ssl.com/products/software-integrity/code-signing/)
(read on 25 November 2026; it showed no price or list of countries, so ask first):

- No company and no business papers are needed. The person's verified name is shown as the publisher.
- The key is on a hardware token or in a cloud HSM, such as SSL.com's eSigner. The build needs the certificate in the
  Windows certificate store, where `signtool` can use it. Before paying for a cloud key, ask whether that works.

For both routes:

- Self-signed certificates do not help on a clinic's PC. EV certificates cost more and no longer skip SmartScreen.
- SmartScreen can still warn at first with any certificate, until the publisher is known. Keep the same publisher.
- Smart App Control accepts only certificates from providers that Microsoft trusts. RSA and ECC both work
  ([source](https://learn.microsoft.com/en-us/windows/apps/develop/smart-app-control/code-signing-for-smart-app-control)).
- Never commit a certificate, a key or a password.

#### Signing the build

The build machine needs `signtool.exe` from the Windows SDK, on `PATH` or passed with `-SignTool`. Nothing is needed
on the clinic's PC. Give one of the two:

- **Certificate from a CA:** set `CLINIC_SIGN_THUMBPRINT` or pass `-SignThumbprint`.
- **Azure Artifact Signing:** set `CLINIC_SIGN_DLIB` and `CLINIC_SIGN_METADATA`, or pass `-SignDlib` (the x64
  `Azure.CodeSigning.Dlib.dll`) and `-SignMetadata` (your `metadata.json`). Sign in to Azure first, for example with
  the Azure CLI, as a user with the role *Artifact Signing Certificate Profile Signer*. What to install is on
  [Microsoft's page](https://learn.microsoft.com/en-us/azure/artifact-signing/how-to-signing-integrations).

The timestamp server needs internet during the build. `-TimestampUrl` changes it.

## What the clinic does

1. Copy `ClinicMS-<version>.exe` to the PC, for example to the Desktop.
2. Double-click it. The first start unpacks the program and takes longest. A small window says so.
3. Fill in the set-up screen. It creates the first administrator.

The clinic icon sits in the tray, next to the clock:

| Menu item          | What it does                                                          |
|--------------------|-----------------------------------------------------------------------|
| Open               | Opens the clinic window                                               |
| Back up now        | Makes a backup                                                        |
| Open backup folder | Shows the backups in Explorer                                         |
| Logs               | Opens the log folder                                                  |
| Exit               | Makes a backup if there is none today, then stops everything          |

Closing the window with the **X** leaves the clinic running in the tray. Double-clicking the exe again opens the
window again. Use **Exit** in the tray or in the app before shutting the PC down.

## Where data is stored

| What                                  | Where                                                |
|---------------------------------------|------------------------------------------------------|
| Program files, unpacked per version   | `%LOCALAPPDATA%\ClinicMS\app\<version>\`             |
| Database                              | `%LOCALAPPDATA%\ClinicMS\data\database\`             |
| Uploads, lab reports, default backups | `%LOCALAPPDATA%\ClinicMS\data\storage\`              |
| Encryption key                        | `%LOCALAPPDATA%\ClinicMS\data\app.key`               |
| Logs                                  | `%LOCALAPPDATA%\ClinicMS\data\logs\`                 |
| Edge window profile                   | `%LOCALAPPDATA%\ClinicMS\data\edge\`                 |

Each Windows user has separate data. The data folder is not shared with the NativePHP app. To move from one to the
other, make a backup in the old app and restore it in the new one.

Keep the whole data folder private. Treat it like patient files.

## Backups and restore

Backups work as in the NativePHP app. See [Backups and restore](DESKTOP.md#backups-and-restore). The differences:

- The folder is typed in Settings, because a browser window has no folder picker. The default is
  `data\storage\backups`, **on the same disk**. Choose a USB drive or a synced folder.
- To restore, pick a backup from the list in Settings or upload one. Uploads are limited to 20 MB, so put a larger
  backup in the backup folder and pick it from the list.

## Updates

1. Use **Exit** in the tray. Starting a newer exe while the old one runs only opens the old window.
2. Make sure there is a backup from today. The launcher does **not** make one before it updates the database.
3. Start the new exe. It unpacks next to the old version, updates the database and starts. The old program folder
   is removed only after the new version has started. The data folder is kept.

Do not go back to an older exe after an update. The older program would run on a newer database, and nothing stops
it. Restore a backup made by that version instead.

## Removing it completely

Back up first, and copy the backup off the PC. Then Exit in the tray and delete:

1. the `ClinicMS-<version>.exe` file
2. the folder `%LOCALAPPDATA%\ClinicMS`. **This deletes all patient data on this PC.**

The launcher writes nothing else that must be removed: no service, no registry entries and no Start-menu items.

## How it is protected

- The server listens on `127.0.0.1` only, on port 47811, or the next free one.
- Each start makes a new secret. The window opens `/_launch?token=…`, which sets a cookie. Every page handled by the
  app answers 403 without that cookie, including for other programs on the same PC.
- Built CSS, JavaScript and images under `/build` hold no patient data and are served without the cookie.
- The bundled PHP runs with `APP_ENV=production` and `APP_DEBUG=false`.

## Troubleshooting

| Problem                                | What to do                                                                  |
|----------------------------------------|-----------------------------------------------------------------------------|
| "The clinic could not start."          | Read `launcher.log`, then `server.log` and `php.log` in the log folder      |
| `php.log`: "An Application Control policy has blocked this file" | Smart App Control. See [Code signing](#code-signing) |
| The first start takes a minute or more | Normal. It unpacks and creates the database. Later starts are quick         |
| "No web browser could be opened."      | Install Microsoft Edge                                                      |
| Nothing happens, or Windows blocks it  | The exe is unsigned. See [Code signing](#code-signing)                      |
| 403 page                               | It was opened in another browser. Use Open in the tray                      |
| "Today's backup could not be made."    | Check the backup folder and free disk space. A removed USB drive is typical |

## Tests

```bash
php artisan test tests/Feature/Desktop
```

```bash
cd launcher && go vet ./... && go test ./...
```

`go test` runs without the payload: `launcher/payload/PLACEHOLDER` stands in for it.

## Checks before a release

On a clean Windows 10 PC without developer tools:

- [ ] First-run set-up, then sign in as each of the four roles
- [ ] Patient, appointment, check-in, consultation
- [ ] Prescription PDF: view and print
- [ ] Lab request, report upload and preview
- [ ] Excel and PDF export
- [ ] Back up, restore, sign in again
- [ ] Exit from the tray leaves no `php.exe` or `frankenphp.exe` running. Start again
- [ ] Update from the previous version with the data kept
- [ ] Opening the address in another browser gives 403
- [ ] Write down exe size, first and second start time and idle RAM

## Known limits

- An older exe on a newer database is not prevented.
- There is no automatic backup before a database update.
- A backup larger than 20 MB cannot be uploaded. Pick it from the folder list.
- An uploaded backup that is never restored stays on disk until the next upload.
- Windows user names with non-English letters are not tested. Folder paths with `"`, `$` or `{` do not work.
- The exe and most files inside it are unsigned until there is a certificate: see [Code signing](#code-signing).
- FrankenPHP 1.13.6 bundles PHP 8.5, while the build machine and the PHPUnit run use PHP 8.3.
