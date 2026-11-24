<?php

namespace Tests\Feature\Desktop;

use App\Support\Desktop\DesktopBuilder;
use Native\Desktop\Builder\Builder;
use Tests\TestCase;

class DesktopBuilderTest extends TestCase
{
    private string $env;

    protected function setUp(): void
    {
        parent::setUp();
        $this->env = tempnam(sys_get_temp_dir(), 'env');
    }

    protected function tearDown(): void
    {
        @unlink($this->env);
        parent::tearDown();
    }

    public function test_native_build_uses_the_desktop_builder(): void
    {
        $this->assertInstanceOf(DesktopBuilder::class, app(Builder::class));
    }

    public function test_bundled_env_keeps_only_safe_keys_and_gets_a_new_app_key(): void
    {
        $devKey = 'base64:'.base64_encode(str_repeat('d', 32));

        file_put_contents($this->env, implode("\n", [
            '# developer comment',
            'APP_NAME="Silver Line"',
            'APP_ENV=local',
            'APP_DEBUG=true',
            "APP_KEY={$devKey}",
            'APP_URL=https://clinic.example.com',
            'APP_TIMEZONE=Asia/Karachi',
            'CLINIC_NAME="Silver Line"',
            'DB_CONNECTION=mysql',
            'DB_PASSWORD=db-secret',
            'MAIL_PASSWORD=mail-secret',
            'AWS_SECRET_ACCESS_KEY=aws-secret',
            'BACKUP_ARCHIVE_PASSWORD=backup-secret',
            'ADMIN_PASSWORD=admin-secret',
            'SOME_NEW_THIRD_PARTY_SECRET_THING=leak',
            'LOG_LEVEL=debug',
        ]));

        (new DesktopBuilder(buildPath: sys_get_temp_dir()))->cleanEnvFile($this->env);

        $contents = file_get_contents($this->env);

        foreach (['db-secret', 'mail-secret', 'aws-secret', 'backup-secret', 'admin-secret', 'leak', $devKey, 'clinic.example.com', 'developer comment'] as $secret) {
            $this->assertStringNotContainsString($secret, $contents);
        }

        $this->assertStringContainsString('APP_NAME="Silver Line"', $contents);
        $this->assertStringContainsString('CLINIC_NAME="Silver Line"', $contents);
        $this->assertStringContainsString('APP_TIMEZONE=Asia/Karachi', $contents);
        $this->assertStringContainsString('APP_ENV=production', $contents);
        $this->assertStringContainsString('APP_DEBUG=false', $contents);
        $this->assertStringContainsString('LOG_LEVEL=warning', $contents);
        $this->assertStringNotContainsString('LOG_LEVEL=debug', $contents);
        $this->assertSame(1, preg_match_all('/^APP_KEY=base64:\S{44}$/m', $contents));
        $this->assertSame(1, substr_count($contents, 'APP_ENV='));
    }

    public function test_a_configured_desktop_app_key_is_reused_across_builds(): void
    {
        $key = 'base64:'.base64_encode(str_repeat('k', 32));
        putenv("DESKTOP_APP_KEY={$key}");
        $_ENV['DESKTOP_APP_KEY'] = $_SERVER['DESKTOP_APP_KEY'] = $key;

        try {
            $this->assertSame($key, DesktopBuilder::appKey());
        } finally {
            putenv('DESKTOP_APP_KEY');
            unset($_ENV['DESKTOP_APP_KEY'], $_SERVER['DESKTOP_APP_KEY']);
        }

        $this->assertNotSame($key, DesktopBuilder::appKey());
    }
}
