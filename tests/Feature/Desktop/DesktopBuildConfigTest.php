<?php

namespace Tests\Feature\Desktop;

use App\Support\Desktop\DesktopBuilder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * What ends up inside the packaged app: dev tooling, tests, docs, caches and local data must stay out,
 * the application itself must go in. Uses NativePHP's real copy step against a throwaway source tree.
 */
class DesktopBuildConfigTest extends TestCase
{
    private string $work;

    protected function setUp(): void
    {
        parent::setUp();
        $this->work = storage_path('framework/testing/desktop-build-'.Str::random(8));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->work);
        parent::tearDown();
    }

    public function test_dev_files_secrets_and_local_data_are_left_out_of_the_build(): void
    {
        $excluded = [
            '.env.example', '.env.backup', '.git/config', '.github/workflows/ci.yml', '.idea/workspace.xml', '.vscode/settings.json',
            '.claude/settings.json', '.phpunit.result.cache', 'phpunit.xml', 'tests/Feature/ExampleTest.php',
            'docs/DEPLOY.md', 'README.md', 'Dockerfile', 'docker-compose.yml', 'docker/nginx.conf',
            'node_modules/vite/index.js', 'resources/js/app.js', 'resources/css/app.css', 'package.json', 'vite.config.js',
            'bootstrap/cache/config.php', 'bootstrap/cache/routes-v7.php',
            'storage/logs/laravel.log', 'storage/app/private/lab-reports/cbc.pdf', 'storage/oauth-private.key',
            'database/database.sqlite', 'database/database.sqlite-wal', 'public/hot',
            'launcher/config.go', 'scripts/build-launcher.ps1', 'dist/ClinicMS-1.0.0.exe', 'build/launcher/stage/app/artisan',
        ];
        $included = [
            'artisan', 'composer.json', 'app/Models/Patient.php', 'config/app.php', 'routes/web.php',
            'resources/views/dashboard.blade.php', 'public/index.php', 'public/build/manifest.json',
            'database/migrations/0001_01_01_000000_create_users_table.php', 'vendor/autoload.php',
            'vendor/acme/package/dist/index.php', 'vendor/acme/package/scripts/run.php',
        ];

        $source = $this->work.'/src';
        foreach (array_merge($excluded, $included) as $file) {
            File::ensureDirectoryExists(dirname("$source/$file"));
            File::put("$source/$file", 'x');
        }

        (new DesktopBuilder(buildPath: $this->work.'/build', sourcePath: $source))->copyToBuildDirectory();

        $app = $this->work.'/build/app';
        foreach ($excluded as $file) {
            $this->assertFileDoesNotExist("$app/$file", "$file should not be bundled");
        }
        foreach ($included as $file) {
            $this->assertFileExists("$app/$file", "$file should be bundled");
        }
    }

    public function test_composer_has_the_desktop_scripts(): void
    {
        $scripts = json_decode(File::get(base_path('composer.json')), true, flags: JSON_THROW_ON_ERROR)['scripts'];

        $this->assertArrayHasKey('desktop:dev', $scripts);
        $this->assertStringContainsString('native:run', implode(' ', $scripts['desktop:dev']));
        $this->assertContains('@php artisan native:build win x64 --no-interaction', $scripts['desktop:build']);
        // A cached config would bake developer settings into the build, so it is cleared first.
        $this->assertContains('@php artisan config:clear --ansi', $scripts['desktop:build']);
    }

    public function test_composer_has_the_launcher_build_script(): void
    {
        $scripts = json_decode(File::get(base_path('composer.json')), true, flags: JSON_THROW_ON_ERROR)['scripts'];

        $this->assertStringContainsString('scripts/build-launcher.ps1', implode(' ', $scripts['launcher:build']));
        $this->assertFileExists(base_path('scripts/build-launcher.ps1'));
    }

    public function test_the_launcher_build_bundles_no_key_and_fails_closed(): void
    {
        $script = File::get(base_path('scripts/build-launcher.ps1'));

        preg_match('/^\$EnvKeys = (.+?)\R\R/ms', $script, $match);
        $this->assertNotEmpty($match);
        preg_match_all("/'([A-Z_]+)'/", $match[1], $keys);
        // LOG_* can hold webhook addresses, so it is narrower than the NativePHP list.
        $this->assertSame([], array_diff($keys[1], DesktopBuilder::ALLOWED_KEYS));
        $this->assertNotContains('APP_KEY', $keys[1]);
        $this->assertStringContainsString("'CLINIC_DESKTOP_MODE=launcher'", $script);
        // NativePHP reads this file on every full page, so the trimming must keep it.
        $this->assertStringContainsString('livewire-dispatcher.js', $script);
    }

    public function test_the_launcher_build_signs_programs_only_and_checks_the_result(): void
    {
        $script = File::get(base_path('scripts/build-launcher.ps1'));

        // Windows PowerShell ignores -Include with -LiteralPath, so signtool would also be given text files.
        $this->assertDoesNotMatchRegularExpression('/-LiteralPath\b.*\s-Include\b/', $script);
        $this->assertStringContainsString("Extension -in '.exe', '.dll'", $script);
        $this->assertStringContainsString('TimeStamperCertificate', $script);
    }

    public function test_the_prebuild_step_compiles_the_front_end(): void
    {
        $this->assertContains('npm run build', config('nativephp.prebuild'));
    }
}
