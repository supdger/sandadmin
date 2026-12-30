<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Setup;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseFailure;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Module\Setup\LockedSessionProvider;
use Sandadmin\Module\Setup\SetupCoordinator;
use Sandadmin\Module\Setup\SetupEnvironment;
use Sandadmin\Module\Setup\SetupException;
use Sandadmin\Module\Setup\SetupLayout;
use Sandadmin\Module\Setup\SetupService;
use Sandadmin\Tests\Support\MigrationDatabaseReset;

/**
 * 持锁会话被服务端终止、另一实例随即接手：旧安装者必须中止，
 * 不能再写库，也不能落完成标记。迁移与建管理员用注入替身，不写业务表。
 */
final class SetupLockLossTest extends TestCase
{
    private const ENV_KEYS = ['DB_HOST', 'DB_URL', 'SAND_CRYPTO_KEY'];

    private string $url = '';

    /** @var list<string> */
    private array $roots = [];

    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        $url = getenv('SAND_MIGRATION_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::fail('需要 SAND_MIGRATION_TEST_DB_URL 指向预分配隔离测试库');
        }
        $this->url = $url;
        foreach (self::ENV_KEYS as $key) {
            $this->envBackup[$key] = getenv($key);
            putenv($key);
            unset($_ENV[$key]);
        }
        MigrationDatabaseReset::run($url);
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
        foreach ($this->roots as $root) {
            foreach (['/runtime/*', '/runtime/.*', '/.env*'] as $pattern) {
                foreach (glob($root . $pattern) ?: [] as $file) {
                    if (is_file($file)) {
                        unlink($file);
                    }
                }
            }
            @rmdir($root . '/runtime');
            @rmdir($root);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function disconnectPoints(): iterable
    {
        yield '迁移期间' => ['migration'];
        yield '建管理员返回前' => ['admin'];
    }

    #[DataProvider('disconnectPoints')]
    public function testOldInstallerAbortsAfterAnotherInstanceTakesOver(string $point): void
    {
        $adminCalls = 0;
        $takeOver = function (PDO $session): void {
            $this->terminate($session);
            // 旧会话已死，接手实例完整装一遍。
            $next = $this->root();
            $this->service($next, static fn (): int => 0, static fn (): array => self::admin(8))->install($this->body());
            self::assertFileExists($next . '/runtime/install.lock');

            // 旧安装者手里的会话不能被换成新连接继续写。
            $writeError = null;
            try {
                (new LockedSessionProvider($session))->connect($this->url)->executeStatement('CREATE TEMPORARY TABLE stale_write (id INT)');
            } catch (\Throwable $error) {
                $writeError = $error;
            }
            self::assertNotNull($writeError, '失锁会话仍可写库');
            self::assertTrue(
                DatabaseFailure::isConnectionFailure($writeError),
                '失锁后的写失败必须是连接类失败，实际：' . $writeError::class . ' ' . $writeError->getMessage(),
            );
        };
        $root = $this->root();
        $service = $this->service(
            $root,
            static function (array $env, string $serverRoot, PDO $session) use ($point, $takeOver): int {
                if ($point === 'migration') {
                    $takeOver($session);
                }

                return 0;
            },
            static function (array $env, string $username, string $password, string $phone, string $nickname, PDO $session) use ($point, $takeOver, &$adminCalls): array {
                $adminCalls++;
                if ($point === 'admin') {
                    $takeOver($session);
                }

                return self::admin(7);
            },
        );

        try {
            $service->install($this->body());
            self::fail('失锁后旧安装者必须中止');
        } catch (SetupException $error) {
            self::assertSame(503, $error->status);
        }
        self::assertFileDoesNotExist($root . '/runtime/install.lock');
        self::assertSame($point === 'admin' ? 1 : 0, $adminCalls);
    }

    private function terminate(PDO $session): void
    {
        $isMysql = $session->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $statement = $session->query($isMysql ? 'SELECT CONNECTION_ID()' : 'SELECT pg_backend_pid()');
        self::assertNotFalse($statement);
        $id = (int) $statement->fetchColumn();
        $control = $this->control();
        $control->query($isMysql ? 'KILL ' . $id : 'SELECT pg_terminate_backend(' . $id . ')');
        // 服务端回收会话锁是异步的。
        for ($attempt = 0; $attempt < 50; $attempt++) {
            if (SetupCoordinator::tryAcquire($control)) {
                SetupCoordinator::release($control);

                return;
            }
            usleep(100000);
        }
        self::fail('终止会话后初始化锁未释放');
    }

    private function control(): PDO
    {
        return SetupEnvironment::connectDatabase(['DB_URL' => $this->url, 'APP_ENV' => 'local']);
    }

    private function root(): string
    {
        $root = sys_get_temp_dir() . '/sand-lock-loss-' . bin2hex(random_bytes(6));
        mkdir($root . '/runtime', 0700, true);

        return $this->roots[] = $root;
    }

    private function service(string $root, \Closure $migrate, \Closure $createAdmin): SetupService
    {
        return new SetupService($root, null, $migrate, static fn (): bool => true, $createAdmin, new SetupLayout($root));
    }

    /** @return array{created:bool,username:string,user_id:int,existing_username:null} */
    private static function admin(int $userId): array
    {
        return ['created' => true, 'username' => 'admin', 'user_id' => $userId, 'existing_username' => null];
    }

    /** @return array<string, string> */
    private function body(): array
    {
        $params = DatabaseUrlParser::parse($this->url);
        $isMysql = ($params['driver'] ?? '') === 'pdo_mysql';

        return [
            'site_origin' => 'https://admin.example.com',
            'db_type' => $isMysql ? 'mysql' : 'pgsql',
            'db_host' => (string) ($params['host'] ?? '127.0.0.1'),
            'db_port' => (string) ($params['port'] ?? ($isMysql ? 3306 : 5432)),
            'db_name' => (string) ($params['dbname'] ?? ''),
            'db_user' => (string) ($params['user'] ?? ''),
            'db_password' => (string) ($params['password'] ?? ''),
            'admin_username' => 'admin',
            'admin_phone' => '13900001111',
            'admin_nickname' => '系统管理员',
            'admin_password' => 'StrongAdmin9876',
        ];
    }
}
