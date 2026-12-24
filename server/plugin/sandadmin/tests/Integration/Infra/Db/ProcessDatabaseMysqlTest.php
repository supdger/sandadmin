<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Db;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Sandadmin\Http\Middleware\RuntimeGuardMiddleware;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Sandadmin\Infra\Db\Connection\ConnectionConfigResolver;
use Sandadmin\Infra\Db\Connection\ConnectionDefinitionLoader;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\Connection\ConnectionUsage;
use Sandadmin\Infra\Db\ConnectionBudget;
use Sandadmin\Infra\Db\DatabaseConfig;
use Sandadmin\Infra\Db\DatabaseSession;
use Sandadmin\Infra\Db\Exception\TransactionResidueException;
use Sandadmin\Infra\Observability\MetricsRegistry;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Db\ProcessNativePdo;
use Sandadmin\Infra\Runtime\ProcessRecycle;
use Sandadmin\Infra\Runtime\WorkerDrain;
use Sandadmin\Module\Setup\SetupCoordinator;
use Sandadmin\Tests\Integration\Support\RollbackFailureProbePdo;
use Sandadmin\Tests\Support\ManualTicker;
use Webman\Http\Request;
use Webman\Http\Response;

/** 进程连接账本的真实 MySQL 行为：MySQL 使用 MySQL 驱动，不复用 PostgreSQL 方言接缝。 */
#[Group('mysql')]
final class ProcessDatabaseMysqlTest extends TestCase
{
    protected function setUp(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || !str_starts_with(strtolower($url), 'mysql://')) {
            self::markTestSkipped('需要 SAND_TEST_DB_URL 指向 MySQL');
        }
    }

    public function testMysqlConnectionIsSharedByPdoAndMysqlDbalDriver(): void
    {
        $database = self::database();
        $database->beginUse();
        $pdo = $database->pdo();
        $dbal = $database->dbal();

        self::assertSame('mysql', $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));
        self::assertInstanceOf(AbstractMySQLPlatform::class, $dbal->getDatabasePlatform());
        self::assertSame(1, self::one($dbal->fetchOne('SELECT 1')));
        $native = $dbal->getNativeConnection();
        self::assertInstanceOf(ProcessNativePdo::class, $native);
        self::assertNotSame($pdo, $native, 'DBAL 原生门面不得泄出底层 PDO 本体');
        self::assertSame($native, $dbal->getNativeConnection(), '同一代物理会话必须复用同一个原生门面');
        self::assertSame(self::connectionId($pdo), self::connectionId($native), '原生门面必须落在当前同一服务端会话');

        $database->beginUse();
        self::assertSame($pdo, $database->pdo(), '健康连接在下一执行单元仍应复用');
        self::assertSame(self::connectionId($pdo), self::connectionId($database->pdo()));
    }

    public function testProcessDatabaseDbalUsesMysqlPlatform(): void
    {
        $dbal = (new ProcessDatabase(self::config()))->dbal();

        self::assertInstanceOf(AbstractMySQLPlatform::class, $dbal->getDatabasePlatform());
        self::assertSame(1, self::one($dbal->fetchOne('SELECT 1')));
    }

    public function testTerminatedConnectionIsRebuiltOnNextUse(): void
    {
        $database = self::database();
        $database->beginUse();
        $oldPdo = $database->pdo();
        $oldId = self::connectionId($oldPdo);
        $oldDbal = $database->dbal();

        $control = self::rawPdo();
        $control->exec('KILL ' . $oldId);
        usleep(200000);

        $database->beginUse();
        $rebuiltPdo = $database->pdo();
        self::assertNotSame($oldPdo, $rebuiltPdo);
        self::assertNotSame($oldId, self::connectionId($rebuiltPdo));
        self::assertSame(1, self::one($database->dbal()->fetchOne('SELECT 1')));
        self::assertSame($oldDbal, $database->dbal(), 'DBAL 代理包装应跨物理重连保持稳定');
        $settings = $rebuiltPdo->query('SELECT @@session.time_zone AS time_zone, @@session.max_execution_time AS max_execution_time');
        self::assertNotFalse($settings);
        $session = $settings->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($session);
        self::assertSame('+00:00', self::rowString($session, 'time_zone'), '重连后必须重新核验会话时区');
        self::assertSame(5000, self::rowInt($session, 'max_execution_time'), '重连后必须重新核验执行时限');
    }

    public function testReplicaConnectionFailureFallsBackToPrimary(): void
    {
        $metrics = new MetricsRegistry();
        $registry = ConnectionRegistry::fromDatabaseConfig(self::registryConfig(), null, $metrics);
        $routedValue = $registry->host()->fetchOne('SELECT 1');
        self::assertTrue($routedValue === 1 || $routedValue === '1', '默认逻辑连接的普通读必须在副本故障后回主完成');
        self::assertStringContainsString('sandadmin_db_replica_fallback_total', $metrics->render());
        $calls = 0;
        $result = $registry->runHostRead(static function (\Doctrine\DBAL\Connection $connection) use (&$calls): int {
            $calls++;
            $value = $connection->fetchOne('SELECT 1');

            return is_numeric($value) ? (int) $value : 0;
        });

        self::assertSame(1, $result);
        self::assertSame(2, $calls, '副本连接失败后必须回主库重放一次安全读');
    }

    public function testConnectionBudgetRejectsSecondPhysicalConnectionAndRecoversAfterRelease(): void
    {
        $metrics = new MetricsRegistry();
        $config = self::registryConfig(false);
        $registry = new ConnectionRegistry(
            ConnectionDefinitionLoader::definitions($config),
            new ConnectionConfigResolver($config),
            null,
            $metrics,
            new ConnectionBudget(1, $metrics),
        );
        $write = $registry->hostDatabase('default', ConnectionUsage::RuntimeWrite);
        $write->pdo();
        $read = $registry->hostDatabase('default', ConnectionUsage::RuntimeRead);
        try {
            $read->pdo();
            self::fail('同一进程第二个真实物理连接超过预算时必须拒绝');
        } catch (ConnectionAccessException) {
            self::assertStringContainsString('sandadmin_db_budget_rejected_total', $metrics->render());
        }
        $write->close();
        self::assertSame(1, self::one($read->dbal()->fetchOne('SELECT 1')), '释放主库物理连接后读副本必须能占用空出的预算槽');
        $read->close();
    }

    public function testCrossInstanceSetupLockIsExclusiveAndReleasedByDisconnect(): void
    {
        $holder = self::rawPdo();
        $competitor = self::rawPdo();
        self::assertTrue(SetupCoordinator::tryAcquire($holder));
        self::assertFalse(SetupCoordinator::tryAcquire($competitor), '第二个独立实例在同一数据库上必须抢锁失败');

        SetupCoordinator::release($holder);
        self::assertTrue(SetupCoordinator::tryAcquire($competitor), '主动释放后另一实例必须能接管初始化');
        SetupCoordinator::release($competitor);

        self::assertTrue(SetupCoordinator::tryAcquire($holder));
        $holder = null; // 会话断开时 MySQL 必须自动释放 GET_LOCK。
        usleep(100000);
        self::assertTrue(SetupCoordinator::tryAcquire($competitor), '持锁实例断开后另一实例必须能恢复接管');
        SetupCoordinator::release($competitor);
    }

    public function testTransactionCleanupFailureIsMeasuredAndConnectionIsIsolated(): void
    {
        $metrics = new MetricsRegistry();
        $database = new ProcessDatabase(self::config(), DatabaseSession::PURPOSE_RUNTIME, null, 'default', $metrics);
        $database->beginUse();
        $connection = $database->dbal();
        $connectionId = self::connectionId($database->pdo());

        try {
            $connection->transactional(static function () use ($connectionId): void {
                if ($connectionId > 0) {
                    $control = self::rawPdo();
                    $control->exec('KILL ' . $connectionId);
                    self::waitConnectionGone($control, $connectionId);
                    throw new \RuntimeException('force cleanup after backend termination');
                }
            });
            self::fail('事务内异常必须向外抛出');
        } catch (\RuntimeException $error) {
            self::assertSame('force cleanup after backend termination', $error->getMessage());
        }

        self::assertTrue($database->isBroken(), '回滚清理失败后物理连接必须隔离，禁止继续复用');
        self::assertStringContainsString('sandadmin_db_transaction_cleanup_failures_total', $metrics->render());
        $database->beginUse();
        self::assertSame(1, self::one($database->dbal()->fetchOne('SELECT 1')), '隔离后下一执行单元必须能重建新物理连接');
    }

    public function testRollbackFailureReleasesServerSessionWithHeldStatementAndResult(): void
    {
        $control = self::rawPdo();
        $table = 'sand_connection_release_probe';
        $control->exec('DROP TABLE IF EXISTS ' . $table);
        $control->exec('CREATE TABLE ' . $table . ' (id bigint primary key)');
        $database = self::rollbackFailureDatabase();
        try {
            $database->beginUse();
            $connection = $database->dbal();
            $connectionId = self::connectionId($database->pdo());
            $heldStatement = $connection->prepare('SELECT 1');
            $heldResult = $heldStatement->executeQuery();
            self::assertSame(1, self::one($heldResult->fetchOne()));
            $heldNative = $connection->getNativeConnection();
            self::assertInstanceOf(\PDO::class, $heldNative);
            $heldNativeStatement = $heldNative->prepare('SELECT 1');
            self::assertNotFalse($heldNativeStatement);
            self::assertTrue($heldNativeStatement->execute());

            try {
                $connection->transactional(static function () use ($connection, $control, $table, $connectionId): void {
                    $connection->executeStatement('INSERT INTO ' . $table . ' (id) VALUES (1)');
                    self::assertGreaterThan(0, self::lockCount($control, $connectionId), '回滚失败注入前必须先看到真实事务锁');
                    if ($connectionId > 0) {
                        RollbackFailureProbePdo::failNextRollback();
                        throw new \RuntimeException('force injected rollback failure');
                    }
                });
                self::fail('事务内异常必须向外抛出');
            } catch (\RuntimeException $error) {
                self::assertSame('force injected rollback failure', $error->getMessage());
            }

            self::assertTrue($database->isBroken(), '注入回滚失败后物理连接必须隔离');
            self::waitConnectionAndLocksGone($control, $connectionId);
            try {
                $heldStatement->executeQuery();
                self::fail('外部保留的 Statement 在物理会话释放后必须失效');
            } catch (\Doctrine\DBAL\Exception) {
            }
            try {
                $heldResult->fetchOne();
                self::fail('外部保留的 Result 在物理会话释放后必须失效');
            } catch (\Doctrine\DBAL\Exception) {
            }
            try {
                $heldNative->query('SELECT 1');
                self::fail('外部保留的原生连接门面在物理会话释放后必须失效');
            } catch (\PDOException) {
            }
            try {
                $heldNativeStatement->execute();
                self::fail('外部保留的原生 Statement 在物理会话释放后必须失效');
            } catch (\PDOException) {
            }

            $database->beginUse();
            self::assertNotSame($connectionId, self::connectionId($database->pdo()), '下一执行单元必须换用新的服务端会话');
            self::assertSame(1, self::one($database->dbal()->fetchOne('SELECT 1')));
        } finally {
            $control->exec('DROP TABLE IF EXISTS ' . $table);
        }
    }

    public function testRuntimeGuardRejectsRequestThatLeavesTransactionOpen(): void
    {
        $database = self::database();
        $drain = new WorkerDrain(new ManualTicker(), 30, null, static function (): void {
        });
        $middleware = new RuntimeGuardMiddleware(
            new RequestContextStore(),
            new ProcessRecycle(0, 0),
            $drain,
            $database,
        );
        $request = new Request("GET / HTTP/1.1\r\nHost: example.test\r\n\r\n");

        try {
            $middleware->process($request, static function () use ($database): Response {
                $database->pdo()->beginTransaction();

                return new Response(200, [], 'ok');
            });
            self::fail('请求结束残留事务必须让请求失败');
        } catch (TransactionResidueException) {
            self::assertFalse($database->pdo()->inTransaction());
        }
        self::assertSame(0, $drain->inFlightRequests());
    }


    public function testRuntimeSessionSettingsAreVerifiedOnConnect(): void
    {
        $database = self::database();
        $statement = $database->pdo()->query(
            'SELECT @@session.time_zone AS time_zone, @@session.sql_mode AS sql_mode, '
            . '@@session.transaction_isolation AS transaction_isolation, @@session.max_execution_time AS max_execution_time, '
            . '@@session.innodb_lock_wait_timeout AS innodb_lock_wait_timeout, @@session.lock_wait_timeout AS lock_wait_timeout, '
            . '@@session.character_set_connection AS character_set_connection'
        );
        self::assertNotFalse($statement);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame('+00:00', self::rowString($row, 'time_zone'));
        self::assertStringContainsString('ONLY_FULL_GROUP_BY', strtoupper(self::rowString($row, 'sql_mode')));
        self::assertStringContainsString('STRICT_ALL_TABLES', strtoupper(self::rowString($row, 'sql_mode')));
        self::assertSame('READ-COMMITTED', strtoupper(self::rowString($row, 'transaction_isolation')));
        self::assertSame(5000, self::rowInt($row, 'max_execution_time'));
        self::assertSame(5, self::rowInt($row, 'innodb_lock_wait_timeout'));
        self::assertSame(5, self::rowInt($row, 'lock_wait_timeout'));
        self::assertSame('utf8mb4', strtolower(self::rowString($row, 'character_set_connection')));
        $database->close();
    }

    public function testClosingPhysicalSessionStalesPreparedStatements(): void
    {
        $database = self::database();
        $driverStatement = $database->dbal()->prepare('SELECT 1')->getWrappedStatement();
        $database->close();

        $this->expectException(\Doctrine\DBAL\Driver\Exception::class);
        $driverStatement->execute();
    }

    public function testClosingPhysicalSessionStalesDirectPdoPreparedStatements(): void
    {
        $database = self::database();
        $statement = $database->pdo()->prepare('SELECT 1');
        self::assertNotFalse($statement);
        $database->close();

        $this->expectException(\PDOException::class);
        $statement->execute();
    }

    public function testDbalAndDirectSlowQueriesAreEachRecordedExactlyOnce(): void
    {
        $database = self::database();
        $logFile = tempnam(sys_get_temp_dir(), 'sand-slow-');
        self::assertIsString($logFile);
        $previous = ini_set('error_log', $logFile);
        try {
            $database->dbal()->prepare('SELECT SLEEP(1.1)')->executeQuery();
            $database->pdo()->prepare('SELECT SLEEP(1.1)')->execute();
        } finally {
            if (is_string($previous)) {
                ini_set('error_log', $previous);
            }
        }
        $lines = file($logFile, FILE_IGNORE_NEW_LINES) ?: [];
        unlink($logFile);
        $dbalEvents = array_filter($lines, static fn (string $line): bool => str_contains($line, '"entry":"dbal_prepared_execute"'));
        $directEvents = array_filter($lines, static fn (string $line): bool => str_contains($line, '"entry":"pdo_prepared_execute"'));
        self::assertCount(1, $dbalEvents, 'DBAL 慢查询必须只记录一次');
        self::assertCount(1, $directEvents, 'PDO 直连慢查询必须只记录一次');
    }

    /** @param array<array-key, mixed> $row */
    private static function rowString(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (is_string($value)) {
            return $value;
        }
        if (is_scalar($value)) {
            return (string)$value;
        }

        return '';
    }

    /** @param array<array-key, mixed> $row */
    private static function rowInt(array $row, string $key): int
    {
        $value = $row[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int)$value;
        }

        return 0;
    }

    private static function one(mixed $value): int
    {
        self::assertTrue($value === 1 || $value === '1');

        return 1;
    }

    private static function connectionId(\PDO $pdo): int
    {
        $statement = $pdo->query('SELECT CONNECTION_ID()');
        self::assertNotFalse($statement);
        $id = $statement->fetchColumn();
        self::assertNotFalse($id);

        return (int) $id;
    }

    private static function waitConnectionGone(\PDO $control, int $connectionId): void
    {
        $statement = $control->prepare('SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = :id');
        self::assertNotFalse($statement);
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $statement->execute(['id' => $connectionId]);
            $count = $statement->fetchColumn();
            if (is_numeric($count) && (int) $count === 0) {
                return;
            }
            usleep(100000);
        }
        self::fail('数据库连接终止没有生效，无法验证回滚清理失败');
    }

    private static function lockCount(\PDO $control, int $connectionId): int
    {
        $statement = $control->prepare(
            'SELECT COUNT(*) FROM performance_schema.data_locks dl '
            . 'JOIN performance_schema.threads t ON dl.THREAD_ID = t.THREAD_ID '
            . 'WHERE t.PROCESSLIST_ID = :id'
        );
        self::assertNotFalse($statement);
        $statement->execute(['id' => $connectionId]);
        $count = $statement->fetchColumn();

        return is_numeric($count) ? (int) $count : 0;
    }

    private static function waitConnectionAndLocksGone(\PDO $control, int $connectionId): void
    {
        $sessionStatement = $control->prepare('SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = :id');
        self::assertNotFalse($sessionStatement);
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $sessionStatement->execute(['id' => $connectionId]);
            $sessions = $sessionStatement->fetchColumn();
            $locks = self::lockCount($control, $connectionId);
            if (is_numeric($sessions) && (int) $sessions === 0 && $locks === 0) {
                return;
            }
            usleep(100000);
        }
        self::fail('外部语句与结果仍持有时，旧服务端会话或事务锁没有彻底释放');
    }

    private static function rollbackFailureDatabase(): ProcessDatabase
    {
        return new ProcessDatabase(
            self::config(),
            DatabaseSession::PURPOSE_RUNTIME,
            connector: static function (array $databaseConfig): \PDO {
                $config = DatabaseConfig::normalize($databaseConfig);

                return new RollbackFailureProbePdo(
                    DatabaseConfig::buildPdoDsn($config),
                    $config['user'],
                    $config['password'],
                    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
                );
            },
        );
    }

    private static function database(): ProcessDatabase
    {
        return new ProcessDatabase(self::config());
    }

    /** @return array<array-key, mixed> */
    private static function registryConfig(bool $invalidReplica = true): array
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $write = ['url' => $url, 'connect_timeout' => 2, 'app_env' => 'test'];
        $read = ['url' => $invalidReplica ? self::invalidUrl($url) : $url, 'connect_timeout' => 2, 'app_env' => 'test'];
        $writeNormalized = DatabaseConfig::normalize($write);
        $readNormalized = DatabaseConfig::normalize($read);
        $writeTarget = 'mysql://' . $writeNormalized['host'] . ':' . $writeNormalized['port'] . '/' . $writeNormalized['dbname'];
        $readTarget = 'mysql://' . $readNormalized['host'] . ':' . $readNormalized['port'] . '/' . $readNormalized['dbname'];

        return [
            'connections' => [
                'default' => [
                    'write' => $write,
                    'read' => $read,
                ],
            ],
            'connection_definitions' => [
                [
                    'name' => 'default',
                    'owner' => 'host',
                    'driver' => 'pdo_mysql',
                    'usage' => 'runtime_write',
                    'runtime_config_key' => 'database.connections.default.write',
                    'migration_target_key' => $writeTarget,
                    'connections_per_process' => 1,
                ],
                [
                    'name' => 'default',
                    'owner' => 'host',
                    'driver' => 'pdo_mysql',
                    'usage' => 'runtime_read',
                    'runtime_config_key' => 'database.connections.default.read',
                    'migration_target_key' => $readTarget,
                    'connections_per_process' => 1,
                ],
            ],
        ];
    }

    private static function invalidUrl(string $url): string
    {
        $parts = parse_url($url);
        self::assertIsArray($parts);
        $user = rawurlencode((string) ($parts['user'] ?? ''));
        $pass = rawurlencode((string) ($parts['pass'] ?? ''));
        $database = ltrim((string) ($parts['path'] ?? ''), '/');
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';

        return 'mysql://' . $user . ':' . $pass . '@' . (string) ($parts['host'] ?? '127.0.0.1') . ':1/' . $database . $query;
    }

    private static function rawPdo(): \PDO
    {
        $config = DatabaseConfig::normalize(self::config());

        return new \PDO(
            DatabaseConfig::buildPdoDsn($config),
            $config['user'],
            $config['password'],
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }

    /** @return array{url: string, connect_timeout: int} */
    private static function config(): array
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);

        return ['url' => $url, 'connect_timeout' => 2, 'app_env' => 'test'];
    }
}
