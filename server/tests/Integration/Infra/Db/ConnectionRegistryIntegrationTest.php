<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Db;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\Connection\ConnectionUsage;
use Sandadmin\Infra\Db\Exception\TransactionResidueException;
use Sandadmin\Infra\Db\Observation\SqlEvent;
use Sandadmin\Infra\Db\Observation\SqlObserverInterface;
use Sandadmin\Infra\Log\RequestScope;

/**
 * 命名注册表真实库行为：双连接交替、逐轮收尾、断线懒重建与请求号绑定。
 * 写/读两个逻辑连接使用相互独立的数据库账号连接同一隔离库；断言注册键、真实角色与观测事件隔离。
 */
final class ConnectionRegistryIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || (!str_starts_with(strtolower($url), 'pgsql://') && !str_starts_with(strtolower($url), 'mysql://'))) {
            self::markTestSkipped('需要 SAND_TEST_DB_URL 指向隔离 PostgreSQL 或 MySQL');
        }
        (new RequestScope())->clear();
    }

    protected function tearDown(): void
    {
        (new RequestScope())->clear();
    }

    public function testWriteReadAlternateAcrossRoundsWithoutRequestIdLeakage(): void
    {
        $observer = new IntegrationSqlObserver();
        $registry = self::registry($observer);
        $write = $registry->host('default', ConnectionUsage::RuntimeWrite);
        $read = $registry->host('default', ConnectionUsage::RuntimeRead);
        $writePdo = $write->getNativeConnection();
        $readPdo = $read->getNativeConnection();

        self::assertInstanceOf(\PDO::class, $writePdo);
        self::assertInstanceOf(\PDO::class, $readPdo);
        self::assertNotSame($writePdo, $readPdo, '不同用途注册键必须各自持有物理连接');
        self::assertNotSame(self::sessionRole($writePdo), self::sessionRole($readPdo), '读写槽必须使用独立数据库账号');
        self::assertStringContainsString('sand_conn_write', self::sessionRole($writePdo));
        self::assertStringContainsString('sand_conn_read', self::sessionRole($readPdo));
        $roleRegistry = self::registry(null);
        $roleWritePdo = $roleRegistry->host('default', ConnectionUsage::RuntimeWrite)->getNativeConnection();
        $roleReadPdo = $roleRegistry->host('default', ConnectionUsage::RuntimeRead)->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $roleWritePdo);
        self::assertInstanceOf(\PDO::class, $roleReadPdo);
        self::assertRoleIsolation($roleWritePdo, $roleReadPdo);

        for ($round = 1; $round <= 3; $round++) {
            $registry->beginUse();
            $writeRequest = 'req_write_round_' . $round;
            $readRequest = 'req_read_round_' . $round;
            (new RequestScope())->bind($writeRequest);
            self::assertSame(1, self::one($write->fetchOne('SELECT 1')));
            (new RequestScope())->bind($readRequest);
            self::assertSame(1, self::one($read->fetchOne('SELECT 1')));
            $registry->assertNoTransactions();
            self::assertSame($writePdo, $write->getNativeConnection(), '健康写连接多轮请求应复用');
            self::assertSame($readPdo, $read->getNativeConnection(), '健康读连接多轮请求应复用');
        }

        $requestEvents = array_values(array_filter($observer->events, static fn (SqlEvent $event): bool => $event->requestId !== null));
        self::assertCount(6, $requestEvents, '读写槽业务查询必须恰好各三轮被观测');
        for ($round = 1; $round <= 3; $round++) {
            self::assertSame('req_write_round_' . $round, $requestEvents[($round - 1) * 2]->requestId);
            self::assertSame('req_read_round_' . $round, $requestEvents[($round - 1) * 2 + 1]->requestId);
        }
        $encoded = json_encode($observer->events, JSON_UNESCAPED_SLASHES);
        self::assertIsString($encoded);
        self::assertStringNotContainsString('sand_conn_write_pw', $encoded);
        self::assertStringNotContainsString('sand_conn_read_pw', $encoded);
        self::assertStringNotContainsString('SELECT 1', $encoded, '观测事件不得携带原始 SQL');
    }

    public function testTransactionResidueOnBothConnectionsIsRolledBack(): void
    {
        $registry = self::registry(new IntegrationSqlObserver());
        $write = $registry->hostDatabase('default', ConnectionUsage::RuntimeWrite);
        $read = $registry->hostDatabase('default', ConnectionUsage::RuntimeRead);
        $write->pdo()->beginTransaction();
        $read->pdo()->beginTransaction();

        try {
            $registry->assertNoTransactions();
            self::fail('任一连接残留事务都必须让执行单元失败');
        } catch (TransactionResidueException) {
            self::assertFalse($write->pdo()->inTransaction());
            self::assertFalse($read->pdo()->inTransaction(), '第一个连接清理失败不得中断第二个连接回滚');
        }
    }

    public function testTerminatedNamedConnectionsAreRebuiltLazily(): void
    {
        $registry = self::registry(new IntegrationSqlObserver());
        $write = $registry->host('default', ConnectionUsage::RuntimeWrite);
        $read = $registry->host('default', ConnectionUsage::RuntimeRead);
        $oldWrite = $write->getNativeConnection();
        $oldRead = $read->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $oldWrite);
        self::assertInstanceOf(\PDO::class, $oldRead);

        self::terminate($oldWrite);
        self::terminate($oldRead);
        usleep(200000);

        $registry->beginUse();
        self::assertSame(1, self::one($write->fetchOne('SELECT 1')));
        self::assertSame(1, self::one($read->fetchOne('SELECT 1')));
        self::assertNotSame($oldWrite, $write->getNativeConnection());
        self::assertNotSame($oldRead, $read->getNativeConnection());
    }

    private static function registry(?IntegrationSqlObserver $observer): ConnectionRegistry
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $isMysql = str_starts_with(strtolower($url), 'mysql://');
        $driver = $isMysql ? 'pdo_mysql' : 'pdo_pgsql';
        $scheme = $isMysql ? 'mysql' : 'pgsql';
        $parts = parse_url($url);
        self::assertIsArray($parts);
        $scheme = $isMysql ? 'mysql' : 'pgsql';
        $target = sprintf(
            '%s://%s:%d/%s',
            $scheme,
            strtolower((string) ($parts['host'] ?? '')),
            (int) ($parts['port'] ?? ($isMysql ? 3306 : 5432)),
            trim((string) ($parts['path'] ?? ''), '/'),
        );
        [$writeUrl, $readUrl] = self::independentAccountUrls();

        return ConnectionRegistry::fromDatabaseConfig([
            'connections' => [
                'default' => [
                    'write' => ['url' => $writeUrl],
                    'read' => ['url' => $readUrl],
                ],
            ],
            'connection_definitions' => [
                self::definition('runtime_write', 'database.connections.default.write', $driver, $target),
                self::definition('runtime_read', 'database.connections.default.read', $driver, $target),
            ],
        ], $observer);
    }

    /** @return array<string, mixed> */
    private static function definition(string $usage, string $configKey, string $driver, string $target): array
    {
        return [
            'name' => 'default',
            'owner' => 'host',
            'owner_plugin' => null,
            'driver' => $driver,
            'usage' => $usage,
            'runtime_config_key' => $configKey,
            'migration_config_key' => null,
            'migration_target_key' => $target,
            'connections_per_process' => 1,
        ];
    }

    /** @return array{string,string} */
    private static function independentAccountUrls(): array
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $parts = parse_url($url);
        self::assertIsArray($parts);
        $host = (string) ($parts['host'] ?? '127.0.0.1');
        $port = (int) ($parts['port'] ?? (str_starts_with(strtolower($url), 'mysql://') ? 3306 : 5432));
        $database = trim((string) ($parts['path'] ?? ''), '/');
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_]+\z/', $database);
        $control = self::rawPdo($url);
        $isMysql = str_starts_with(strtolower($url), 'mysql://');
        if ($isMysql) {
            $control->exec("CREATE USER IF NOT EXISTS 'sand_conn_write'@'%' IDENTIFIED BY 'sand_conn_write_pw'");
            $control->exec("CREATE USER IF NOT EXISTS 'sand_conn_read'@'%' IDENTIFIED BY 'sand_conn_read_pw'");
            $control->exec('CREATE TABLE IF NOT EXISTS sand_tool_conn_probe (id bigint PRIMARY KEY, marker varchar(64) NOT NULL) ENGINE=InnoDB');
            $control->exec("GRANT SELECT, INSERT ON `{$database}`.`sand_tool_conn_probe` TO 'sand_conn_write'@'%'");
            $control->exec("GRANT SELECT ON `{$database}`.`sand_tool_conn_probe` TO 'sand_conn_read'@'%'");
        } else {
            $control->exec("DO \$\$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'sand_conn_write') THEN CREATE ROLE sand_conn_write LOGIN PASSWORD 'sand_conn_write_pw'; END IF; END \$\$");
            $control->exec("DO \$\$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'sand_conn_read') THEN CREATE ROLE sand_conn_read LOGIN PASSWORD 'sand_conn_read_pw'; END IF; END \$\$");
            $control->exec('CREATE TABLE IF NOT EXISTS sand_tool_conn_probe (id bigint PRIMARY KEY, marker varchar(64) NOT NULL)');
            $control->exec('GRANT CONNECT ON DATABASE "' . $database . '" TO sand_conn_write, sand_conn_read');
            $control->exec('GRANT USAGE ON SCHEMA public TO sand_conn_write, sand_conn_read');
            $control->exec('GRANT SELECT, INSERT ON sand_tool_conn_probe TO sand_conn_write');
            $control->exec('GRANT SELECT ON sand_tool_conn_probe TO sand_conn_read');
        }
        $scheme = $isMysql ? 'mysql' : 'pgsql';

        return [
            $scheme . '://sand_conn_write:' . rawurlencode('sand_conn_write_pw') . '@' . $host . ':' . $port . '/' . $database,
            $scheme . '://sand_conn_read:' . rawurlencode('sand_conn_read_pw') . '@' . $host . ':' . $port . '/' . $database,
        ];
    }

    private static function sessionRole(\PDO $pdo): string
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $sql = str_starts_with(strtolower($url), 'mysql://') ? 'SELECT CURRENT_USER()' : 'SELECT session_user';
        $statement = $pdo->query($sql);
        self::assertNotFalse($statement);

        return (string) $statement->fetchColumn();
    }

    private static function assertRoleIsolation(\PDO $writePdo, \PDO $readPdo): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $control = self::rawPdo($url);
        try {
            $writePdo->exec("INSERT INTO sand_tool_conn_probe (id, marker) VALUES ((SELECT COALESCE(MAX(id), 0) + 1 FROM sand_tool_conn_probe), 'write-ok')");
            try {
                $readPdo->exec("INSERT INTO sand_tool_conn_probe (id, marker) VALUES (2, 'read-must-fail')");
                self::fail('只读槽账号不得拥有写权限');
            } catch (\PDOException $error) {
                self::assertMatchesRegularExpression('/permission|denied|INSERT command/i', $error->getMessage());
            }
        } finally {
            $control->exec('DROP TABLE IF EXISTS sand_tool_conn_probe');
        }
    }

    private static function terminate(\PDO $pdo): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $control = self::rawPdo($url);
        if (str_starts_with(strtolower($url), 'mysql://')) {
            $statement = $pdo->query('SELECT CONNECTION_ID()');
            self::assertNotFalse($statement);
            $control->exec('KILL ' . (int) $statement->fetchColumn());

            return;
        }
        $statement = $pdo->query('SELECT pg_backend_pid()');
        self::assertNotFalse($statement);
        $control->query(sprintf('SELECT pg_terminate_backend(%d)', (int) $statement->fetchColumn()));
    }

    private static function rawPdo(string $url): \PDO
    {
        $params = \Sandadmin\Infra\Db\DatabaseConfig::normalize(['url' => $url]);
        $options = [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        ];
        if ($params['driver'] === 'pdo_mysql') {
            $options[\PDO::ATTR_EMULATE_PREPARES] = false;
        }

        return new \PDO(
            \Sandadmin\Infra\Db\DatabaseConfig::buildPdoDsn($params),
            $params['user'],
            $params['password'],
            $options,
        );
    }

    private static function one(mixed $value): int
    {
        self::assertTrue($value === 1 || $value === '1');

        return 1;
    }
}

/** @internal 集成测试事件记录器。 */
final class IntegrationSqlObserver implements SqlObserverInterface
{
    /** @var list<SqlEvent> */
    public array $events = [];

    public function record(SqlEvent $event): void
    {
        $this->events[] = $event;
    }
}
