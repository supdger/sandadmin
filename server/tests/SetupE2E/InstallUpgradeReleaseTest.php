<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\SetupE2E;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Setup\InstallCommand;
use Sandadmin\Infra\Setup\SetupException;
use Sandadmin\Infra\Setup\UpgradeCommand;

/**
 * 安装→防重入→升级→回滚真库演练。必须由 tools/release/test-setup-e2e.sh
 * 提供 SAND_TEST_SETUP_DSN 与 SAND_TEST_SETUP_REDIS_URL；本文件不进默认套件，
 * 因为默认套件不能假设本机 Docker 数据库已经启动。
 *
 * @phpstan-import-type Params from DriverManager
 */
final class InstallUpgradeReleaseTest extends TestCase
{
    private const SERVER_ROOT = __DIR__ . '/../..';
    private const MIGRATIONS = __DIR__ . '/../../database/migrations';

    private static ?string $url = null;
    private static ?string $redisUrl = null;
    private static ?string $scratchDb = null;
    private static ?Connection $adminConn = null;
    private static ?MigrationDialect $dialect = null;

    private string $workspace = '';

    public static function setUpBeforeClass(): void
    {
        $url = getenv('SAND_TEST_SETUP_DSN');
        $redis = getenv('SAND_TEST_SETUP_REDIS_URL');
        if (!is_string($url) || $url === '' || !is_string($redis) || $redis === '') {
            self::fail('需要 SAND_TEST_SETUP_DSN 与 SAND_TEST_SETUP_REDIS_URL');
        }
        $params = DatabaseUrlParser::parse($url);
        $dbname = $params['dbname'] ?? '';
        if ($dbname === '' || preg_match('/^[a-z0-9_]+$/', $dbname) !== 1) {
            self::fail('SAND_TEST_SETUP_DSN 库名非法');
        }
        self::$url = $url;
        self::$redisUrl = $redis;
        self::$dialect = ($params['driver'] ?? '') === 'pdo_mysql' ? MigrationDialect::Mysql : MigrationDialect::Postgres;
        self::$scratchDb = $dbname . '_setup';
        self::$adminConn = DriverManager::getConnection(self::adminParams());
        self::createScratch();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$adminConn === null || self::$scratchDb === null) {
            return;
        }
        $drop = 'DROP DATABASE IF EXISTS ' . self::$scratchDb;
        if (self::$dialect === MigrationDialect::Postgres) {
            $drop .= ' WITH (FORCE)';
        }
        self::$adminConn->executeStatement($drop);
        self::$adminConn->close();
        self::$adminConn = null;
    }

    protected function setUp(): void
    {
        $workspace = sys_get_temp_dir() . '/sand-setup-e2e-' . bin2hex(random_bytes(6));
        if (!mkdir($workspace, 0700, true)) {
            self::fail('无法创建临时工作目录');
        }
        $this->workspace = $workspace;
    }

    protected function tearDown(): void
    {
        if ($this->workspace !== '' && is_dir($this->workspace)) {
            $this->removeTree($this->workspace);
        }
    }

    public function testInstallReinstallUpgradeAndRollback(): void
    {
        $this->resetScratch();
        $connection = $this->connectScratch();
        try {
            $envFile = $this->workspace . '/.env';
            $lockFile = $this->workspace . '/install.lock';
            $installOptions = [
                'dsn' => self::scratchUrl(),
                'redis' => self::redis(),
                'admin-username' => 'admin',
                'admin-phone' => '13900000000',
                'admin-password' => 'Abcdef12345!',
                'env-file' => $envFile,
                'jwt-file' => $this->workspace . '/jwt-app.php',
                'lock-file' => $lockFile,
                'version' => '1.0.0',
            ];
            [$code, $output] = $this->capture(static fn (): int => InstallCommand::run($installOptions, self::SERVER_ROOT));
            self::assertSame(0, $code, $output);
            self::assertStringContainsString('OK 安装完成', $output);
            self::assertStringContainsString('首次登录必须绑定 TOTP 双因素', $output);
            self::assertStringContainsString('JWT access/refresh 会话密钥已生成', $output);
            self::assertFileExists($envFile);
            self::assertFileExists($lockFile);
            self::assertSame('0600', sprintf('0%o', fileperms($envFile) & 0777));

            $env = file_get_contents($envFile);
            self::assertIsString($env);
            self::assertMatchesRegularExpression('/^SAND_SESSION_KEY=[0-9a-f]{64}$/m', $env);
            self::assertMatchesRegularExpression('/^SAND_CRYPTO_KEY=v1=[A-Za-z0-9+\/]+=*$/m', $env);
            self::assertStringNotContainsString('SAND_CRYPTO_KEY=change-me', $env);
            $jwt = file_get_contents($this->workspace . '/jwt-app.php');
            self::assertIsString($jwt);
            self::assertStringNotContainsString('__JWT_ACCESS_SECRET_KEY__', $jwt);
            self::assertStringNotContainsString('__JWT_REFRESH_SECRET_KEY__', $jwt);
            self::assertSame('0600', sprintf('0%o', fileperms($this->workspace . '/jwt-app.php') & 0777));
            self::assertSame(1, preg_match("/'access_secret_key' => '([0-9a-f]{64})'/", $jwt, $accessMatch));
            self::assertSame(1, preg_match("/'refresh_secret_key' => '([0-9a-f]{64})'/", $jwt, $refreshMatch));
            if (!isset($accessMatch[1]) || !isset($refreshMatch[1])) {
                self::fail('JWT 密钥提取失败');
            }
            self::assertNotSame($accessMatch[1], $refreshMatch[1]);
            self::assertSame('completed', $connection->fetchOne('SELECT setup_state FROM sand_system_installation WHERE id = 1'));
            self::assertSame('1.0.0', $connection->fetchOne('SELECT host_version FROM sand_system_installation WHERE id = 1'));
            if (str_starts_with(self::$url ?? '', 'pgsql')) {
                foreach (['public.pgsql_type(character varying)', 'public.table_msg(character varying)', 'public.table_msg(character varying,character varying)'] as $signature) {
                    $helperExists = $connection->fetchOne('SELECT to_regprocedure(:signature) IS NOT NULL', ['signature' => $signature]);
                    self::assertTrue(self::truthy($helperExists), 'think-orm 辅助函数缺失：' . $signature);
                }
                $typeExists = $connection->fetchOne("SELECT to_regtype('public.tablestruct') IS NOT NULL");
                self::assertTrue(self::truthy($typeExists), 'think-orm tablestruct 类型缺失');
            }
            $admin = $connection->fetchAssociative(
                'SELECT username, password_hash, password_policy_tier, is_super, is_admin FROM sand_system_user WHERE username = :username',
                ['username' => 'admin'],
            );
            self::assertIsArray($admin);
            self::assertSame('admin', $admin['password_policy_tier']);
            $passwordHash = $admin['password_hash'] ?? null;
            self::assertIsString($passwordHash);
            self::assertTrue(password_verify('Abcdef12345!', $passwordHash));
            self::assertTrue(self::truthy($admin['is_super']));
            self::assertTrue(self::truthy($admin['is_admin']));

            try {
                $this->capture(static fn (): int => InstallCommand::run($installOptions, self::SERVER_ROOT));
                self::fail('重复安装必须被拒绝');
            } catch (SetupException $error) {
                self::assertStringContainsString('拒绝重复覆盖', $error->getMessage());
            }
            $checkOptions = $installOptions;
            $checkOptions['check-only'] = true;
            [$code, $output] = $this->capture(static fn (): int => InstallCommand::run($checkOptions, self::SERVER_ROOT));
            self::assertSame(0, $code, $output);
            self::assertStringContainsString('已安装', $output);

            $fixtureMigrations = $this->writeUpgradeMigrations();
            $upgradeOptions = [
                'dsn' => self::scratchUrl(),
                'version' => '1.0.1',
                'backup-dir' => $this->workspace . '/upgrade',
                'migrations' => $fixtureMigrations,
            ];
            $checkUpgrade = $upgradeOptions;
            $checkUpgrade['check-only'] = true;
            [$code, $output] = $this->capture(static fn (): int => UpgradeCommand::run($checkUpgrade, self::SERVER_ROOT));
            self::assertSame(0, $code, $output);
            self::assertStringContainsString('待执行迁移：1', $output);
            self::assertSame([], glob($this->workspace . '/upgrade/*.json') ?: []);

            [$code, $output] = $this->capture(static fn (): int => UpgradeCommand::run($upgradeOptions, self::SERVER_ROOT));
            self::assertSame(0, $code, $output);
            self::assertStringContainsString('PASS 逻辑备份完成', $output);
            self::assertStringContainsString('OK 升级完成', $output);
            self::assertSame('1.0.1', $connection->fetchOne('SELECT host_version FROM sand_system_installation WHERE id = 1'));
            self::assertTrue($this->tableExists($connection, 'sand_tool_upgrade_probe'));
            self::assertSame(1, $this->migrationCount($connection, '0008'));
            $connection->insert('sand_tool_upgrade_probe', ['note' => 'post-upgrade']);

            $manifests = glob($this->workspace . '/upgrade/rollback-*.json') ?: [];
            self::assertCount(1, $manifests);
            $manifest = json_decode((string) file_get_contents($manifests[0]), true);
            self::assertIsArray($manifest);
            self::assertSame('upgraded', $manifest['state'] ?? null);
            self::assertSame('1.0.1', $manifest['target_version'] ?? null);
            $backup = $manifest['backup'] ?? null;
            self::assertIsArray($backup);
            $backupFile = $backup['file'] ?? null;
            self::assertIsString($backupFile);
            self::assertFileExists($backupFile);

            [$code, $output] = $this->capture(
                static fn (): int => UpgradeCommand::main([
                    'upgrade.php',
                    '--rollback=' . $manifests[0],
                    '--dsn=' . self::scratchUrl(),
                ], self::SERVER_ROOT),
            );
            self::assertSame(0, $code, $output);
            self::assertStringContainsString('不执行生产 down 迁移', $output);
            self::assertStringContainsString('OK 回滚完成', $output);
            self::assertSame('1.0.0', $connection->fetchOne('SELECT host_version FROM sand_system_installation WHERE id = 1'));
            self::assertTrue($this->tableExists($connection, 'sand_tool_upgrade_probe'));
            self::assertSame(1, $this->migrationCount($connection, '0008'));
            $probeRows = $connection->fetchOne('SELECT COUNT(*) FROM sand_tool_upgrade_probe');
            self::assertTrue($probeRows === 0 || $probeRows === '0');
            $this->assertIdentityAheadOfData($connection);

            $this->resetScratch();
            $containerOptions = $installOptions;
            $containerOptions['no-env-file'] = true;
            $containerOptions['lock-file'] = $this->workspace . '/container-install.lock';
            $containerOptions['env-file'] = $this->workspace . '/container.env';
            $containerOptions['jwt-file'] = $this->workspace . '/container-jwt-app.php';
            [$code, $output] = $this->capture(static fn (): int => InstallCommand::run($containerOptions, self::SERVER_ROOT));
            self::assertSame(0, $code, $output);
            self::assertStringContainsString('未写 .env', $output);
            self::assertFileDoesNotExist($this->workspace . '/container.env');
            self::assertSame('completed', $connection->fetchOne('SELECT setup_state FROM sand_system_installation WHERE id = 1'));
        } finally {
            $connection->close();
        }
    }

    /**
     * @param callable(): int $action
     * @return array{0:int,1:string}
     */
    private function capture(callable $action): array
    {
        ob_start();
        try {
            $code = $action();
            $output = ob_get_clean();
        } catch (\Throwable $error) {
            ob_end_clean();
            throw $error;
        }

        return [$code, is_string($output) ? $output : ''];
    }

    private function connectScratch(): Connection
    {
        $params = DatabaseUrlParser::parse(self::url());
        $params['dbname'] = self::scratchName();

        return DriverManager::getConnection($params);
    }

    private function resetScratch(): void
    {
        self::assertNotNull(self::$adminConn);
        if (self::dialect() === MigrationDialect::Mysql) {
            self::$adminConn->executeStatement('DROP DATABASE IF EXISTS ' . self::scratchName());
            self::$adminConn->executeStatement('CREATE DATABASE ' . self::scratchName());
            return;
        }
        $connection = $this->connectScratch();
        try {
            $connection->executeStatement('DROP SCHEMA public CASCADE');
            $connection->executeStatement('CREATE SCHEMA public');
        } finally {
            $connection->close();
        }
    }

    private static function createScratch(): void
    {
        self::assertNotNull(self::$adminConn);
        $sql = self::dialect() === MigrationDialect::Mysql
            ? 'SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = :db'
            : 'SELECT COUNT(*) FROM pg_database WHERE datname = :db';
        $exists = self::$adminConn->fetchOne($sql, ['db' => self::scratchName()]);
        if ($exists === 0 || $exists === '0') {
            self::$adminConn->executeStatement('CREATE DATABASE ' . self::scratchName());
        }
    }

    /** @return Params */
    private static function adminParams(): array
    {
        $params = DatabaseUrlParser::parse(self::$url ?? '');
        if (($params['driver'] ?? '') === 'pdo_pgsql') {
            $params['dbname'] = 'postgres';
        }

        return $params;
    }

    private function writeUpgradeMigrations(): string
    {
        $target = $this->workspace . '/migrations';
        $mysqlTarget = $target . '/mysql';
        mkdir($mysqlTarget, 0700, true);
        foreach (glob(self::MIGRATIONS . '/*.sql') ?: [] as $file) {
            copy($file, $target . '/' . basename($file));
        }
        foreach (glob(self::MIGRATIONS . '/mysql/*.sql') ?: [] as $file) {
            copy($file, $mysqlTarget . '/' . basename($file));
        }
        file_put_contents(
            $target . '/0008_add_upgrade_probe.sql',
            "-- 迁移版本（release_version）：1.0.1；兼容标记：additive\n"
            . "CREATE TABLE sand_tool_upgrade_probe (\n"
            . "    id bigint GENERATED BY DEFAULT AS IDENTITY,\n"
            . "    note varchar(64) NOT NULL,\n"
            . "    create_time timestamptz(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,\n"
            . "    CONSTRAINT pk_sand_tool_upgrade_probe PRIMARY KEY (id)\n"
            . ");\n",
        );
        file_put_contents($target . '/0008_add_upgrade_probe.down.sql', "DROP TABLE sand_tool_upgrade_probe;\n");
        file_put_contents(
            $mysqlTarget . '/0008_add_upgrade_probe.sql',
            "-- 迁移版本（release_version）：1.0.1；兼容标记：additive\n"
            . "CREATE TABLE sand_tool_upgrade_probe (\n"
            . "    id bigint NOT NULL AUTO_INCREMENT,\n"
            . "    note varchar(64) NOT NULL,\n"
            . "    create_time datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,\n"
            . "    CONSTRAINT pk_sand_tool_upgrade_probe PRIMARY KEY (id)\n"
            . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;\n",
        );
        file_put_contents($mysqlTarget . '/0008_add_upgrade_probe.down.sql', "DROP TABLE sand_tool_upgrade_probe;\n");

        return $target;
    }

    private function tableExists(Connection $connection, string $table): bool
    {
        if (self::dialect() === MigrationDialect::Mysql) {
            $value = $connection->fetchOne(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :table',
                ['table' => $table],
            );
        } else {
            $value = $connection->fetchOne('SELECT to_regclass(:table)', ['table' => $table]);
        }

        if (self::dialect() === MigrationDialect::Mysql) {
            if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
                self::fail('表存在性计数非法');
            }

            return (int) $value === 1;
        }

        return is_string($value);
    }

    private function assertIdentityAheadOfData(Connection $connection): void
    {
        $max = $connection->fetchOne('SELECT MAX(id) FROM sand_system_user');
        if (!is_int($max) && !(is_string($max) && ctype_digit($max))) {
            self::fail('用户主键最大值读取失败');
        }
        if (self::dialect() === MigrationDialect::Postgres) {
            $value = $connection->fetchOne(
                "SELECT last_value FROM pg_sequences WHERE schemaname = 'public' AND sequencename = 'sand_system_user_id_seq'",
            );
        } else {
            $value = $connection->fetchOne(
                "SELECT AUTO_INCREMENT FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'sand_system_user'",
            );
        }
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            self::fail('自增序列读取失败');
        }
        self::assertGreaterThanOrEqual((int) $max, (int) $value);
    }

    private function migrationCount(Connection $connection, string $version): int
    {
        $value = $connection->fetchOne(
            "SELECT COUNT(*) FROM sand_system_schema_migration WHERE version = :version AND status = 'applied'",
            ['version' => $version],
        );
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            self::fail('迁移账本计数非法');
        }

        return (int) $value;
    }

    private static function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1';
    }

    private static function scratchUrl(): string
    {
        $parts = parse_url(self::url());
        self::assertIsArray($parts);
        $parts['path'] = '/' . self::scratchName();
        $auth = (string) ($parts['user'] ?? '');
        if (isset($parts['pass'])) {
            $auth .= ':' . (string) $parts['pass'];
        }

        $scheme = $parts['scheme'] ?? null;
        $host = $parts['host'] ?? null;
        if (!is_string($scheme) || !is_string($host)) {
            self::fail('SAND_TEST_SETUP_DSN 缺少 scheme 或 host');
        }

        return $scheme . '://' . $auth . '@' . $host . ':' . (int) ($parts['port'] ?? 0) . $parts['path'];
    }

    private static function url(): string
    {
        self::assertNotNull(self::$url);

        return self::$url;
    }

    private static function redis(): string
    {
        self::assertNotNull(self::$redisUrl);

        return self::$redisUrl;
    }

    private static function scratchName(): string
    {
        self::assertNotNull(self::$scratchDb);

        return self::$scratchDb;
    }

    private static function dialect(): MigrationDialect
    {
        self::assertNotNull(self::$dialect);

        return self::$dialect;
    }

    private function removeTree(string $dir): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo) {
                continue;
            }
            if ($file->isDir()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($dir);
    }
}
