<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\App\Command;

use PDO;
use PHPUnit\Framework\TestCase;
use plugin\sandadmin\app\command\SandInstallCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * sand:install --reconfigure 同库换账号的命令级契约：
 * 同库已安装只原子重写配置并停在迁移前；异库已安装拒绝；连接失败原配置不动。
 * 数据库连接、初始化锁与安装态探测用注入替身，不依赖真实数据库；
 * envFile 与 runtime 用环境变量重定向到临时目录，不碰真实 server/.env。
 */
final class SandInstallReconfigureTest extends TestCase
{
    private const ENV_NAMES = ['SANDADMIN_ENV_FILE', 'SANDADMIN_RUNTIME_DIR', 'SAND_INSTALL_DB_PASSWORD', 'SAND_INSTALL_ADMIN_PASSWORD'];

    private string $dir = '';

    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sand-install-cmd-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/runtime', 0700, true);
        foreach (self::ENV_NAMES as $name) {
            $this->envBackup[$name] = getenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $name => $value) {
            if ($value === false) {
                putenv($name);
                unset($_ENV[$name]);
            } else {
                putenv($name . '=' . $value);
            }
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    public function testSameDatabaseReconfigureWritesConfigAndStopsBeforeMigration(): void
    {
        $envFile = $this->writeInstalledEnv('sandadmin', 'oldaccount');
        file_put_contents($this->dir . '/runtime/install.lock', "locked-sentinel\n");
        file_put_contents($this->dir . '/runtime/setup.token', "token-sentinel\n");

        $tester = $this->tester(true, static fn (array $values): PDO => new PDO('sqlite::memory:'));
        $code = $tester->execute($this->input('sandadmin', 'newaccount'), ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $code, $tester->getDisplay());
        self::assertStringContainsString('配置已更新', $tester->getDisplay());
        self::assertStringNotContainsString('执行数据库迁移', $tester->getDisplay());

        $rewrittenRaw = file_get_contents($envFile);
        $rewritten = is_string($rewrittenRaw) ? $rewrittenRaw : '';
        self::assertStringContainsString('DB_USER="newaccount"', $rewritten);
        self::assertStringContainsString('DB_NAME="sandadmin"', $rewritten);
        self::assertStringContainsString('SAND_CRYPTO_KEY="' . self::cryptoKey(), $rewritten, '原密钥必须保留');
        self::assertStringContainsString('DB_CURSOR_HMAC_KEY="' . self::hmacKey(), $rewritten, '原游标密钥必须保留');
        self::assertStringContainsString('SANDADMIN_EXTRA_DEPLOY="keepme"', $rewritten, '其他部署项必须保留');

        self::assertSame("locked-sentinel\n", file_get_contents($this->dir . '/runtime/install.lock'));
        self::assertSame("token-sentinel\n", file_get_contents($this->dir . '/runtime/setup.token'));
    }

    public function testDifferentDatabaseReconfigureIsRejectedAndEnvUntouched(): void
    {
        $envFile = $this->writeInstalledEnv('sandadmin', 'oldaccount');
        $before = file_get_contents($envFile);

        $tester = $this->tester(true, static fn (array $values): PDO => new PDO('sqlite::memory:'));
        $input = $this->input('otherdb', 'newaccount');
        $code = $tester->execute($input, ['interactive' => false]);

        self::assertSame(Command::FAILURE, $code, $tester->getDisplay());
        self::assertStringContainsString('禁止重装', $tester->getDisplay());
        self::assertStringNotContainsString('配置已更新', $tester->getDisplay());
        self::assertSame($before, file_get_contents($envFile), '异库拒绝时原 .env 不得改动');
    }

    public function testConnectionFailureKeepsOriginalEnv(): void
    {
        $envFile = $this->writeInstalledEnv('sandadmin', 'oldaccount');
        $before = file_get_contents($envFile);

        $connector = static function (array $values): PDO {
            throw new \RuntimeException('connection refused');
        };
        $tester = $this->tester(true, $connector);
        $code = $tester->execute($this->input('sandadmin', 'newaccount'), ['interactive' => false]);

        self::assertSame(Command::FAILURE, $code, $tester->getDisplay());
        self::assertStringContainsString('数据库连接失败', $tester->getDisplay());
        self::assertSame($before, file_get_contents($envFile), '连接失败时原 .env 不得改动');
    }

    public function testMissingAdminPasswordOnEmptyTargetKeepsOriginalEnv(): void
    {
        $envFile = $this->writeInstalledEnv('sandadmin', 'oldaccount');
        $before = file_get_contents($envFile);
        putenv('SAND_INSTALL_ADMIN_PASSWORD');

        $tester = $this->tester(false, static fn (array $values): PDO => new PDO('sqlite::memory:'));
        $code = $tester->execute($this->input('emptydb', 'newaccount'), ['interactive' => false]);

        self::assertSame(Command::FAILURE, $code, $tester->getDisplay());
        self::assertStringContainsString('初始管理员密码不可用', $tester->getDisplay());
        self::assertSame($before, file_get_contents($envFile), '管理员密码缺失时原 .env 不得改动');
    }

    public function testConflictingDatabaseUrlIsRejectedBeforeConnecting(): void
    {
        $envFile = $this->writeInstalledEnv('sandadmin', 'oldaccount');
        file_put_contents($envFile, "DB_URL=pgsql://oldaccount:old-password@db-primary:5432/sandadmin\n", FILE_APPEND);
        $before = file_get_contents($envFile);

        $tester = $this->tester(false, static function (array $values): PDO {
            self::fail('配置冲突时不得连接数据库');
        });
        $code = $tester->execute([], ['interactive' => false]);

        self::assertSame(Command::FAILURE, $code, $tester->getDisplay());
        self::assertStringContainsString('数据库配置冲突', $tester->getDisplay());
        self::assertSame($before, file_get_contents($envFile));
    }

    /**
     * @param \Closure(array<string, string>): PDO $connector
     */
    private function tester(bool $installed, \Closure $connector): CommandTester
    {
        putenv('SANDADMIN_ENV_FILE=' . $this->envFile());
        putenv('SANDADMIN_RUNTIME_DIR=' . $this->dir . '/runtime');
        putenv('SAND_INSTALL_DB_PASSWORD=test-password');
        $command = new SandInstallCommand(
            $connector,
            static fn (PDO $pdo): bool => true,
            static fn (PDO $pdo): bool => $installed,
        );

        return new CommandTester($command);
    }

    /** @return array<string, mixed> */
    private function input(string $dbName, string $dbUser): array
    {
        return [
            '--reconfigure' => true,
            '--db-type' => 'pgsql',
            '--db-host' => '127.0.0.1',
            '--db-port' => '5432',
            '--db-name' => $dbName,
            '--db-user' => $dbUser,
        ];
    }

    private function envFile(): string
    {
        return $this->dir . '/server.env';
    }

    private function writeInstalledEnv(string $dbName, string $dbUser): string
    {
        $lines = [
            'APP_ENV=local',
            'APP_DEBUG=false',
            'DB_TYPE=pgsql',
            'DB_HOST=127.0.0.1',
            'DB_PORT=5432',
            'DB_NAME=' . $dbName,
            'DB_USER=' . $dbUser,
            'DB_PASSWORD=old-password',
            'DB_CURSOR_HMAC_KEY=' . self::hmacKey(),
            'SAND_CRYPTO_KEY=' . self::cryptoKey(),
            'SAND_SITE_ORIGIN=http://127.0.0.1:8791',
            'SANDADMIN_SERVER_PORT=8791',
            'SANDADMIN_INSTANCES=1',
            'SAND_IDGEN_ALLOCATION_MODE=standalone',
            'SANDADMIN_EXTRA_DEPLOY="keepme"',
        ];
        file_put_contents($this->envFile(), implode("\n", $lines) . "\n");

        return $this->envFile();
    }

    private static function cryptoKey(): string
    {
        return 'v1=' . base64_encode(str_repeat('c', 32));
    }

    private static function hmacKey(): string
    {
        return base64_encode(str_repeat('h', 32));
    }
}
