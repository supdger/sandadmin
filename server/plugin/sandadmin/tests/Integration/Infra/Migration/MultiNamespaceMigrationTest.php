<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Migration\Exception\MigrationConsistencyException;
use Sandadmin\Infra\Migration\ManualRecoveryPoint;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationDownPolicy;
use Sandadmin\Infra\Migration\MigrationRunner;
use Sandadmin\Infra\Migration\MigrationSchema;
use Sandadmin\Infra\Migration\MigrationTarget;

/**
 * 施工包 N02 同库多命名空间真实双库（PostgreSQL 15/17 与 MySQL 8.4）集成验证：
 * 按 P0-01 验收序列演练：宿主初始化 → 安装插件 A → 安装插件 B → 升级宿主 → 升级 A
 * → 卸载 B 保留数据 → 再次升级宿主 → 重装 B；任何阶段均不得跨命名空间误执行。
 */
final class MultiNamespaceMigrationTest extends TestCase
{
    private static ?string $url = null;
    private static ?MigrationDialect $dialect = null;

    private ?Connection $conn = null;
    private string|false $appEnvBackup = false;
    /** @var list<string> */
    private array $tempDirs = [];

    public static function setUpBeforeClass(): void
    {
        $url = getenv('SAND_MIGRATION_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            return;
        }
        $params = DatabaseUrlParser::parse($url);
        self::$url = $url;
        self::$dialect = ($params['driver'] ?? '') === 'pdo_mysql'
            ? MigrationDialect::Mysql
            : MigrationDialect::Postgres;
    }

    protected function setUp(): void
    {
        if (self::$url === null || !self::$dialect instanceof MigrationDialect) {
            self::fail('需要 SAND_MIGRATION_TEST_DB_URL 指向预分配隔离 PostgreSQL 或 MySQL 8.4 测试库');
        }
        $this->appEnvBackup = getenv('APP_ENV');
        putenv('APP_ENV=test');
        $this->conn = DriverManager::getConnection(DatabaseUrlParser::parse(self::$url));
        $this->resetTestObjects();
    }

    protected function tearDown(): void
    {
        putenv($this->appEnvBackup === false ? 'APP_ENV' : 'APP_ENV=' . $this->appEnvBackup);
        $conn = $this->conn;
        if ($conn instanceof Connection) {
            try {
                $this->resetTestObjects();
            } finally {
                $conn->close();
                $this->conn = null;
            }
        }
        foreach ($this->tempDirs as $dir) {
            self::removeDir($dir);
        }
        $this->tempDirs = [];
    }

    public function testSameDatabaseHostAndMultiplePluginsLifecycleIsolation(): void
    {
        $conn = $this->conn;
        $dialect = self::$dialect;
        self::assertInstanceOf(Connection::class, $conn);
        self::assertInstanceOf(MigrationDialect::class, $dialect);

        $targetProbe = MigrationDownPolicy::probeTarget($conn, $dialect);
        $identity = $targetProbe['server_id'] . '/' . $targetProbe['database'];
        $schemaName = $targetProbe['schema'];

        $hostDir = $this->buildFixtureDir($conn, $dialect, 'host', [
            '0001' => [
                'name' => '0001_create_host_a.sql',
                'up' => $this->createTableSql($dialect, 'sand_system_n02_a'),
                'down' => null,
            ],
            '0002' => [
                'name' => '0002_create_host_b.sql',
                'up' => $this->createTableSql($dialect, 'sand_system_n02_b'),
                'down' => 'DROP TABLE sand_system_n02_b;',
            ],
            '0003' => [
                'name' => '0003_create_host_c.sql',
                'up' => $this->createTableSql($dialect, 'sand_system_n02_c'),
                'down' => 'DROP TABLE sand_system_n02_c;',
            ],
        ]);
        $alphaDir = $this->buildFixtureDir($conn, $dialect, 'sand-alpha', [
            '0001' => [
                'name' => '0001_create_alpha_one.sql',
                'up' => $this->createTableSql($dialect, 'sand_alpha_one'),
                'down' => 'DROP TABLE sand_alpha_one;',
            ],
            '0002' => [
                'name' => '0002_create_alpha_two.sql',
                'up' => $this->createTableSql($dialect, 'sand_alpha_two'),
                'down' => 'DROP TABLE sand_alpha_two;',
            ],
        ]);
        $betaDir = $this->buildFixtureDir($conn, $dialect, 'sand-beta', [
            '0001' => [
                'name' => '0001_create_beta_one.sql',
                'up' => $this->createTableSql($dialect, 'sand_beta_one'),
                'down' => 'DROP TABLE sand_beta_one;',
            ],
        ]);

        // 1. 宿主初始化至 0001
        $hostTarget = MigrationTarget::forHost('default', $dialect, $identity, $hostDir, $schemaName);
        $hostRunner = MigrationRunner::forTarget(
            $conn,
            $hostTarget,
            MigrationCatalog::load(['host' => $hostDir]),
            new ManualRecoveryPoint('int-host-1'),
            'phpunit',
        );
        $r1 = $hostRunner->upgrade('0001');
        self::assertCount(1, $r1['executed']);

        // 2. 安装插件 A（仅到 0001）
        $alphaTarget = MigrationTarget::forPlugin('default', $dialect, $identity, 'sand-alpha', $alphaDir, $schemaName);
        $alphaRunner = MigrationRunner::forTarget(
            $conn,
            $alphaTarget,
            MigrationCatalog::load(['sand-alpha' => $alphaDir]),
            new ManualRecoveryPoint('int-alpha-1'),
            'phpunit',
        );
        $r2 = $alphaRunner->upgrade('0001');
        self::assertCount(1, $r2['executed']);

        // 3. 安装插件 B
        $betaTarget = MigrationTarget::forPlugin('default', $dialect, $identity, 'sand-beta', $betaDir, $schemaName);
        $betaRunner = MigrationRunner::forTarget(
            $conn,
            $betaTarget,
            MigrationCatalog::load(['sand-beta' => $betaDir]),
            new ManualRecoveryPoint('int-beta-1'),
            'phpunit',
        );
        $r3 = $betaRunner->upgrade('0001');
        self::assertCount(1, $r3['executed']);

        // 4. 升级宿主至 0002（不得顺便升级插件 A 的 0002）
        $r4 = $hostRunner->upgrade('0002');
        self::assertSame(['0002'], array_column($r4['executed'], 'version'));
        self::assertSame('host', $r4['executed'][0]['namespace']);

        // 5. 升级插件 A 至 0002
        $r5 = $alphaRunner->upgrade('0002');
        self::assertSame(['0002'], array_column($r5['executed'], 'version'));
        self::assertSame('sand-alpha', $r5['executed'][0]['namespace']);

        // 6. 模拟卸载 B 保留数据后再次升级宿主至 0003，status 明确识别未知命名空间
        $r6 = $hostRunner->upgrade('0003');
        self::assertSame(['0003'], array_column($r6['executed'], 'version'));
        $hostStatus = $hostRunner->status();
        self::assertContains('sand-beta', $hostStatus['unknown_namespaces']);

        // 7. 重装 B（已有账本与物理表，幂等核验无待执行迁移）
        $r7 = $betaRunner->upgrade();
        self::assertSame([], $r7['executed']);

        // 8. 禁止跨命名空间操作
        $this->expectException(MigrationConsistencyException::class);
        $alphaRunner->upgrade(null, 'host');
    }

    private function createTableSql(MigrationDialect $dialect, string $table): string
    {
        if ($dialect === MigrationDialect::Postgres) {
            return "-- 迁移版本（release_version）：1.0.0\nCREATE TABLE {$table} (id integer PRIMARY KEY);";
        }

        return "-- 迁移版本（release_version）：1.0.0\nCREATE TABLE {$table} (id int unsigned NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    }

    /**
     * 通过在隔离测试库实际试跑一次来导出精确的方言结构清单，再清空表用于正式测试。
     *
     * @param array<string, array{name: string, up: string, down: string|null}> $specs
     */
    private function buildFixtureDir(Connection $conn, MigrationDialect $dialect, string $namespace, array $specs): string
    {
        $dir = sys_get_temp_dir() . '/sand_n02_int_' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $this->tempDirs[] = $dir;

        $filesMeta = [];
        $downTerminal = [];
        $versions = ['0000' => ['complete' => true, 'objects' => []]];
        $managedKeys = [];
        $prev = '0000';
        $scope = $namespace === 'host'
            ? \Sandadmin\Infra\Migration\MigrationOwnershipScope::forHost()
            : \Sandadmin\Infra\Migration\MigrationOwnershipScope::forPlugin($namespace);

        foreach ($specs as $version => $spec) {
            file_put_contents($dir . '/' . $spec['name'], $spec['up']);
            $downEntry = null;
            if ($spec['down'] !== null) {
                $downName = substr($spec['name'], 0, -4) . '.down.sql';
                file_put_contents($dir . '/' . $downName, $spec['down']);
                $downEntry = [
                    'name' => $downName,
                    'sha256' => hash('sha256', $spec['down']),
                    'steps' => MigrationSchema::stepsForSql($spec['down'], $version, 'down', $dialect, $namespace),
                ];
                $downTerminal[$version] = $prev;
            }
            $filesMeta[$version] = [
                'up' => [
                    'name' => $spec['name'],
                    'sha256' => hash('sha256', $spec['up']),
                    'steps' => MigrationSchema::stepsForSql($spec['up'], $version, 'up', $dialect, $namespace),
                ],
                'down' => $downEntry,
            ];

            $conn->executeStatement($spec['up']);
            $probed = MigrationSchema::probeObjects($conn, $dialect);
            foreach (array_keys($probed) as $key) {
                if ($scope->allowsObjectKey($key) && !in_array($key, $managedKeys, true)) {
                    $managedKeys[] = $key;
                }
            }
            $versions[$version] = [
                'complete' => true,
                'objects' => MigrationSchema::filterRelevantObjects($probed, $managedKeys, $scope),
            ];
            $prev = $version;
        }

        $this->resetTestObjects();

        $doc = [
            'format_version' => 1,
            'dialect' => $dialect->value,
            'namespaces' => [
                $namespace => [
                    'managed_objects' => $managedKeys,
                    'down_terminal' => $downTerminal,
                    'files' => $filesMeta,
                    'versions' => $versions,
                ],
            ],
        ];
        file_put_contents($dir . '/schema-contract.json', MigrationSchema::encodeCanonical($doc));

        return $dir;
    }

    private function resetTestObjects(): void
    {
        if (!$this->conn instanceof Connection) {
            return;
        }
        if (self::$dialect === MigrationDialect::Mysql) {
            $tables = $this->conn->fetchFirstColumn(
                'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()'
            );
            $this->conn->executeStatement('SET FOREIGN_KEY_CHECKS = 0');
            foreach ($tables as $table) {
                if (is_string($table) && preg_match('/^[A-Za-z0-9_]+$/', $table) === 1) {
                    $this->conn->executeStatement('DROP TABLE IF EXISTS `' . $table . '`');
                }
            }
            $this->conn->executeStatement('SET FOREIGN_KEY_CHECKS = 1');

            return;
        }
        $this->conn->executeStatement('DROP SCHEMA public CASCADE');
        $this->conn->executeStatement('CREATE SCHEMA public');
    }

    private static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                self::removeDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
