<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Migration;

use PHPUnit\Framework\TestCase;

/**
 * 独立迁移入口（bin/migrate.php）的外置 .env 加载契约：
 * DB_* 与 DB_MIGRATION_* 分项必须从安装布局的 envFile 进进程环境，
 * config/database.php 的校验与连接登记才能看到它们。全程子进程执行，
 * 不依赖真实数据库——用配置校验错误信息区分值是否被加载。
 */
final class MigrateEntryEnvTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sand-migrate-entry-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    public function testEntryLoadsMigrationDatabaseValuesFromEnvFile(): void
    {
        // DB_TYPE=pgsql 与 DB_MIGRATION_URL 的 mysql 方言冲突只在 URL 被加载后才会触发；
        // 若入口不读 .env，这段配置校验错误根本不会出现。
        $envFile = $this->writeEnv([
            'APP_ENV' => 'production',
            'DB_TYPE' => 'pgsql',
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '5432',
            'DB_NAME' => 'sandadmin',
            'DB_USER' => 'sandadmin',
            'DB_PASSWORD' => 'x',
            'DB_MIGRATION_URL' => 'mysql://u:p@127.0.0.1:3306/otherdb',
        ]);

        [$code, $stderr] = $this->runEntry($envFile, ['status', '--connection=default']);

        self::assertSame(1, $code);
        self::assertStringContainsString('DB_MIGRATION_URL', $stderr);
        self::assertStringNotContainsString('缺少必需的环境变量', $stderr);
    }

    public function testEntryWithoutMigrationValuesNeverReachesUrlValidation(): void
    {
        $envFile = $this->writeEnv([
            'APP_ENV' => 'production',
            'DB_TYPE' => 'pgsql',
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '5432',
            'DB_NAME' => 'sandadmin',
            'DB_USER' => 'sandadmin',
            'DB_PASSWORD' => 'x',
        ]);

        [, $stderr] = $this->runEntry($envFile, ['status', '--connection=default']);

        self::assertStringNotContainsString('DB_MIGRATION_URL', $stderr);
    }

    public function testExportedEnvironmentWinsOverEnvFile(): void
    {
        // 文件里的 DB_TYPE=pgsql 若覆盖导出的 mysql，就会报方言冲突。
        $envFile = $this->writeEnv([
            'APP_ENV' => 'production',
            'DB_TYPE' => 'pgsql',
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '3306',
            'DB_NAME' => 'sandadmin',
            'DB_USER' => 'sandadmin',
            'DB_PASSWORD' => 'x',
            'DB_MIGRATION_URL' => 'mysql://u:p@127.0.0.1:3306/otherdb',
        ]);

        [, $stderr] = $this->runEntry($envFile, ['status', '--connection=default'], ['DB_TYPE' => 'mysql']);

        self::assertStringNotContainsString('DB_MIGRATION_URL 必须与 DB_TYPE', $stderr);
    }

    public function testEntryScriptLoadsEnvBeforeRunningCommand(): void
    {
        $source = file_get_contents(dirname(__DIR__, 4) . '/bin/migrate.php');
        self::assertIsString($source);
        $dotenvPosition = strpos($source, 'Dotenv::createUnsafeImmutable');
        $mainPosition = strpos($source, 'MigrationCommand::main');
        self::assertNotFalse($dotenvPosition);
        self::assertNotFalse($mainPosition);
        self::assertLessThan($mainPosition, $dotenvPosition, '.env 必须在迁移命令执行前加载');
        self::assertStringContainsString('SetupLayout::fromServerRoot', $source);
        self::assertStringContainsString('gssencmode.php', $source);
    }

    /** @param array<string, string> $values */
    private function writeEnv(array $values): string
    {
        $lines = [];
        foreach ($values as $key => $value) {
            $lines[] = $key . '=' . $value;
        }
        $file = $this->dir . '/test-' . bin2hex(random_bytes(4)) . '.env';
        file_put_contents($file, implode("\n", $lines) . "\n");

        return $file;
    }

    /**
     * 以干净环境跑真实入口子进程；SANDADMIN_ENV_FILE 指向临时 envFile，
     * 与宿主机是否存着真实 server/.env 无关。
     *
     * @param list<string> $args
     * @param array<string, string> $exported
     * @return array{int, string}
     */
    private function runEntry(string $envFile, array $args, array $exported = []): array
    {
        $bin = dirname(__DIR__, 4) . '/bin/migrate.php';
        $pipes = [];
        $process = proc_open(
            array_merge([PHP_BINARY, $bin], $args),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['PATH' => '/usr/bin:/bin', 'SANDADMIN_ENV_FILE' => $envFile] + $exported,
        );
        self::assertNotFalse($process);
        fclose($pipes[0]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        return [$code, is_string($stderr) ? $stderr : ''];
    }
}
