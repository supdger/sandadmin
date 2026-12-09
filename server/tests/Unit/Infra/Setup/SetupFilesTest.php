<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Setup;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Setup\CliOptions;
use Sandadmin\Infra\Setup\EnvFileWriter;
use Sandadmin\Infra\Setup\InstallLock;
use Sandadmin\Infra\Setup\JwtConfigWriter;
use Sandadmin\Infra\Setup\SetupException;

/** 安装期文件契约：.env 原子 0600，安装锁防重入，CLI 只接受显式长选项。 */
final class SetupFilesTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $dir = sys_get_temp_dir() . '/sand-setup-files-' . bin2hex(random_bytes(6));
        if (!mkdir($dir, 0700, true)) {
            self::fail('无法创建临时目录');
        }
        $this->dir = $dir;
    }

    protected function tearDown(): void
    {
        foreach (scandir($this->dir) ?: [] as $name) {
            $file = $this->dir . '/' . $name;
            if ($name !== '.' && $name !== '..' && is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    public function testEnvWriterReplacesTemplateAndKeepsSecretFilePrivate(): void
    {
        $template = $this->dir . '/.env.example';
        $target = $this->dir . '/.env';
        file_put_contents($template, "DB_HOST = localhost\n# COMMENT=x\nREDIS_PASSWORD = ''\n");
        EnvFileWriter::write($template, $target, [
            'DB_HOST' => 'db.internal',
            'REDIS_PASSWORD' => 'sp ace$quote"',
            'SAND_CRYPTO_KEY' => 'v1=abc+def/000=',
        ]);

        $content = file_get_contents($target);
        self::assertIsString($content);
        self::assertStringContainsString("DB_HOST=db.internal\n", $content);
        self::assertStringContainsString('REDIS_PASSWORD="sp ace\\$quote\\""', $content);
        self::assertStringContainsString('SAND_CRYPTO_KEY=v1=abc+def/000=', $content);
        self::assertSame('0600', sprintf('0%o', fileperms($target) & 0777));
    }

    public function testInstallLockRefusesSecondAcquire(): void
    {
        $file = $this->dir . '/install.lock';
        $lock = new InstallLock($file);
        $lock->acquire('1.0.0');
        $lock->complete('1.0.0', ['database_driver' => 'postgres', 'admin_username' => 'admin']);

        $content = json_decode((string) file_get_contents($file), true);
        self::assertIsArray($content);
        self::assertSame('installed', $content['state'] ?? null);
        self::assertArrayNotHasKey('password', $content);
        self::assertArrayNotHasKey('SAND_CRYPTO_KEY', $content);

        $second = new InstallLock($file);
        $this->expectException(SetupException::class);
        $this->expectExceptionMessage('拒绝重复安装');
        $second->acquire('1.0.1');
    }

    public function testJwtWriterGeneratesDistinctSecretsWithoutOverwriting(): void
    {
        $template = $this->dir . '/jwt-template.php';
        $target = $this->dir . '/jwt-app.php';
        file_put_contents(
            $template,
            "<?php return ['jwt' => ['access_secret_key' => '__JWT_ACCESS_SECRET_KEY__', 'refresh_secret_key' => '__JWT_REFRESH_SECRET_KEY__']];
",
        );

        self::assertTrue(JwtConfigWriter::write($template, $target));
        $first = file_get_contents($target);
        self::assertIsString($first);
        self::assertStringNotContainsString('__JWT_ACCESS_SECRET_KEY__', $first);
        self::assertStringNotContainsString('__JWT_REFRESH_SECRET_KEY__', $first);
        self::assertSame('0600', sprintf('0%o', fileperms($target) & 0777));
        self::assertSame(1, preg_match("/'access_secret_key' => '([0-9a-f]{64})'/", $first, $accessMatch));
        self::assertSame(1, preg_match("/'refresh_secret_key' => '([0-9a-f]{64})'/", $first, $refreshMatch));
        if (!isset($accessMatch[1]) || !isset($refreshMatch[1])) {
            self::fail('JWT 密钥提取失败');
        }
        self::assertNotSame($accessMatch[1], $refreshMatch[1]);

        self::assertFalse(JwtConfigWriter::write($template, $target));
        self::assertSame($first, file_get_contents($target));
    }

    public function testCliOptionsParseLongOptionsOnly(): void
    {
        $options = CliOptions::parse(['--dsn=pgsql://u:p@h:5432/db', '--check-only']);
        self::assertSame('pgsql://u:p@h:5432/db', CliOptions::readText($options, 'dsn'));
        self::assertTrue(CliOptions::hasFlag($options, 'check-only'));

        $this->expectException(SetupException::class);
        CliOptions::parse(['-x']);
    }
}
