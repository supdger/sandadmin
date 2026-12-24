<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Db;

use Illuminate\Database\Connection as IlluminateConnection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Sandadmin\Infra\Db\Connection\ConnectionConfigResolver;
use Sandadmin\Infra\Db\Connection\ConnectionDefinitionLoader;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\Connection\ConnectionUsage;
use Sandadmin\Infra\Db\ConnectionBudget;
use Sandadmin\Infra\Db\DatabaseConfig;
use Sandadmin\Infra\Db\DatabaseSession;
use Sandadmin\Infra\Db\Exception\TransactionResidueException;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Db\ProcessNativePdo;
use Sandadmin\Http\Middleware\RuntimeGuardMiddleware;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Infra\Runtime\ProcessRecycle;
use Sandadmin\Infra\Observability\MetricsRegistry;
use Sandadmin\Infra\Runtime\WorkerDrain;
use Sandadmin\Module\Setup\SetupCoordinator;
use Sandadmin\Tests\Integration\Support\RollbackFailureProbePdo;
use Sandadmin\Tests\Support\ManualTicker;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\Context;
use think\db\connector\Pgsql;

/**
 * 进程连接账本的真实 PostgreSQL 行为：同周期复用、断线后下一周期重建、
 * 收尾发现残留事务即回滚并失败。只在 SAND_TEST_DB_URL 指向隔离库时运行。
 */
#[Group('pgsql')]
final class ProcessDatabasePgTest extends TestCase
{
    protected function setUp(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || !str_starts_with(strtolower($url), 'pgsql://')) {
            self::markTestSkipped('需要 SAND_TEST_DB_URL 指向 PostgreSQL');
        }
    }

    public function testSameProcessConnectionIsSharedByPdoAndDbal(): void
    {
        $database = self::database();
        $database->beginUse();
        $pdo = $database->pdo();
        $dbal = $database->dbal();

        self::assertSame(1, self::one($dbal->fetchOne('SELECT 1')));
        $native = $dbal->getNativeConnection();
        self::assertInstanceOf(ProcessNativePdo::class, $native);
        self::assertNotSame($pdo, $native, 'DBAL 原生门面不得泄出底层 PDO 本体');
        self::assertSame($native, $dbal->getNativeConnection(), '同一代物理会话必须复用同一个原生门面');
        self::assertSame(self::backendPid($pdo), self::backendPid($native), '原生门面必须落在当前同一服务端会话');

        $database->beginUse();
        self::assertSame($pdo, $database->pdo(), '健康连接在下一执行单元仍应复用');
        self::assertSame(self::backendPid($pdo), self::backendPid($database->pdo()));
    }

    public function testTerminatedConnectionIsRebuiltOnNextUse(): void
    {
        $database = self::database();
        $database->beginUse();
        $oldPdo = $database->pdo();
        $oldPid = self::backendPid($oldPdo);
        $oldDbal = $database->dbal();

        $control = self::rawPdo();
        $terminated = $control->query(sprintf('SELECT pg_terminate_backend(%d)', $oldPid));
        self::assertNotFalse($terminated);
        usleep(200000);

        $database->beginUse();
        $rebuiltPdo = $database->pdo();
        self::assertNotSame($oldPdo, $rebuiltPdo);
        self::assertNotSame($oldPid, self::backendPid($rebuiltPdo));
        self::assertSame(1, self::one($database->dbal()->fetchOne('SELECT 1')));
        self::assertSame($oldDbal, $database->dbal(), 'DBAL 代理包装应跨物理重连保持稳定');
        $settings = $rebuiltPdo->query("SELECT current_setting('TimeZone') AS time_zone, current_setting('statement_timeout')::interval = interval '5 seconds' AS statement_timeout_ok");
        self::assertNotFalse($settings);
        $session = $settings->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($session);
        self::assertContains($session['time_zone'] ?? null, ['UTC', 'Etc/UTC'], '重连后必须重新核验会话时区');
        self::assertContains($session['statement_timeout_ok'] ?? null, [true, 't', '1', 1], '重连后必须重新核验 statement_timeout');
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
        $holder = null; // 会话断开时 PostgreSQL 必须自动释放 advisory lock。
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
        $backendPid = self::backendPid($database->pdo());

        try {
            $connection->transactional(static function () use ($backendPid): void {
                if ($backendPid > 0) {
                    $control = self::rawPdo();
                    $control->query(sprintf('SELECT pg_terminate_backend(%d)', $backendPid));
                    self::waitBackendGone($control, $backendPid);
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
            $backendPid = self::backendPid($database->pdo());
            $heldStatement = $connection->prepare('SELECT 1');
            $heldResult = $heldStatement->executeQuery();
            self::assertSame(1, self::one($heldResult->fetchOne()));
            $heldNative = $connection->getNativeConnection();
            self::assertInstanceOf(\PDO::class, $heldNative);
            $heldNativeStatement = $heldNative->prepare('SELECT 1');
            self::assertNotFalse($heldNativeStatement);
            self::assertTrue($heldNativeStatement->execute());

            try {
                $connection->transactional(static function () use ($connection, $control, $table, $backendPid): void {
                    $connection->executeStatement('INSERT INTO ' . $table . ' (id) VALUES (1)');
                    self::assertGreaterThan(0, self::lockCount($control, $backendPid), '回滚失败注入前必须先看到真实事务锁');
                    if ($backendPid > 0) {
                        RollbackFailureProbePdo::failNextRollback();
                        throw new \RuntimeException('force injected rollback failure');
                    }
                });
                self::fail('事务内异常必须向外抛出');
            } catch (\RuntimeException $error) {
                self::assertSame('force injected rollback failure', $error->getMessage());
            }

            self::assertTrue($database->isBroken(), '注入回滚失败后物理连接必须隔离');
            self::waitBackendAndLocksGone($control, $backendPid);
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
            self::assertNotSame($backendPid, self::backendPid($database->pdo()), '下一执行单元必须换用新的服务端会话');
            self::assertSame(1, self::one($database->dbal()->fetchOne('SELECT 1')));
        } finally {
            $control->exec('DROP TABLE IF EXISTS ' . $table);
        }
    }

    public function testTransactionResidueIsRolledBackAndReported(): void
    {
        $database = self::database();
        $database->beginUse();
        $pdo = $database->pdo();
        $pdo->beginTransaction();

        try {
            $database->assertNoTransaction();
            self::fail('残留事务必须抛出断言异常');
        } catch (TransactionResidueException) {
            self::assertFalse($pdo->inTransaction());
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

    public function testRuntimeGuardRejectsThinkOrmTransactionResidueBeforeConnectionReturnsToPool(): void
    {
        $thinkConnection = self::thinkConnection();
        $contextKey = 'think-orm.connections.pgsql';
        $thinkPdo = null;
        $drain = new WorkerDrain(new ManualTicker(), 30, null, static function (): void {
        });
        $middleware = new RuntimeGuardMiddleware(
            new RequestContextStore(),
            new ProcessRecycle(0, 0),
            $drain,
            self::database(),
        );
        $request = new Request("GET / HTTP/1.1\r\nHost: example.test\r\n\r\n");

        try {
            $middleware->process($request, static function () use ($thinkConnection, $contextKey, &$thinkPdo): Response {
                Context::set($contextKey, $thinkConnection);
                $thinkConnection->startTrans();
                $thinkConnection->startTrans();
                $pdo = $thinkConnection->getPdo();
                $thinkPdo = $pdo instanceof \PDO ? $pdo : null;

                return new Response(200, [], 'ok');
            });
            self::fail('ThinkORM 残留事务必须让请求失败');
        } catch (TransactionResidueException) {
            self::assertInstanceOf(\PDO::class, $thinkPdo);
            self::assertFalse($thinkPdo->inTransaction(), '嵌套事务也必须整棵回滚');
        } finally {
            Context::set($contextKey, null);
            $thinkConnection->close();
        }
    }

    public function testDoctrineTransactionResidueIsRolledBackAndConnectionReusable(): void
    {
        $database = self::database();
        $database->beginUse();
        $dbal = $database->dbal();
        $dbal->beginTransaction();
        $dbal->beginTransaction();

        try {
            $database->assertNoTransaction();
            self::fail('DBAL 残留事务必须抛出断言异常');
        } catch (TransactionResidueException) {
            self::assertFalse($database->pdo()->inTransaction());
            self::assertFalse($dbal->isTransactionActive());
        }

        $dbal->beginTransaction();
        $dbal->commit();
        self::assertFalse($dbal->isTransactionActive());
    }

    public function testRuntimeGuardRejectsIlluminateTransactionResidueBeforeConnectionReturnsToPool(): void
    {
        $contextKey = 'database.connections.pgsql';
        $illuminatePdo = self::rawPdo();
        $config = self::config();
        $illuminate = new IlluminateConnection($illuminatePdo, $config['database'], '', []);
        $drain = new WorkerDrain(new ManualTicker(), 30, null, static function (): void {
        });
        $middleware = new RuntimeGuardMiddleware(
            new RequestContextStore(),
            new ProcessRecycle(0, 0),
            $drain,
            self::database(),
        );
        $request = new Request("GET / HTTP/1.1\r\nHost: example.test\r\n\r\n");

        try {
            $middleware->process($request, static function () use ($illuminate, $contextKey): Response {
                Context::set($contextKey, $illuminate);
                $illuminate->beginTransaction();
                $illuminate->beginTransaction();

                return new Response(200, [], 'ok');
            });
            self::fail('Illuminate 残留事务必须让请求失败');
        } catch (TransactionResidueException) {
            self::assertFalse($illuminatePdo->inTransaction());
            self::assertSame(0, $illuminate->transactionLevel());
        } finally {
            Context::set($contextKey, null);
            $illuminate->disconnect();
        }
    }


    public function testRuntimeSessionSettingsAreVerifiedOnConnect(): void
    {
        $database = self::database();
        $pdo = $database->pdo();
        $statement = $pdo->query(
            "SELECT current_setting('client_encoding') AS client_encoding, current_setting('TimeZone') AS time_zone, "
            . "current_setting('transaction_isolation') AS transaction_isolation, "
            . "current_setting('statement_timeout')::interval = interval '5 seconds' AS statement_timeout_ok, "
            . "current_setting('lock_timeout')::interval = interval '5 seconds' AS lock_timeout_ok, "
            . "current_setting('idle_in_transaction_session_timeout')::interval = interval '10 seconds' AS idle_timeout_ok"
        );
        self::assertNotFalse($statement);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame('UTF8', strtoupper(self::rowString($row, 'client_encoding')));
        self::assertContains(self::rowString($row, 'time_zone'), ['UTC', 'Etc/UTC']);
        self::assertSame('read committed', strtolower(self::rowString($row, 'transaction_isolation')));
        self::assertContains($row['statement_timeout_ok'] ?? null, [true, 't', '1', 1]);
        self::assertContains($row['lock_timeout_ok'] ?? null, [true, 't', '1', 1]);
        self::assertContains($row['idle_timeout_ok'] ?? null, [true, 't', '1', 1]);
        $database->close();
    }

    public function testMigrationPurposeUsesLongStatementTimeout(): void
    {
        $database = new ProcessDatabase(self::config(), DatabaseSession::PURPOSE_MIGRATION);
        $statement = $database->pdo()->query("SELECT current_setting('statement_timeout')::interval = interval '300 seconds'");
        self::assertNotFalse($statement);
        self::assertContains($statement->fetchColumn(), [true, 't', '1', 1]);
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
            $database->dbal()->prepare('SELECT pg_sleep(1.1)')->executeQuery();
            $database->pdo()->prepare('SELECT pg_sleep(1.1)')->execute();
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

    private static function one(mixed $value): int
    {
        self::assertTrue($value === 1 || $value === '1');

        return 1;
    }

    private static function backendPid(\PDO $pdo): int
    {
        $statement = $pdo->query('SELECT pg_backend_pid()');
        self::assertNotFalse($statement);
        $pid = $statement->fetchColumn();
        self::assertNotFalse($pid);

        return (int) $pid;
    }

    private static function waitBackendGone(\PDO $control, int $backendPid): void
    {
        $statement = $control->prepare('SELECT COUNT(*) FROM pg_stat_activity WHERE pid = :pid');
        self::assertNotFalse($statement);
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $statement->execute(['pid' => $backendPid]);
            $count = $statement->fetchColumn();
            if (is_numeric($count) && (int) $count === 0) {
                return;
            }
            usleep(100000);
        }
        self::fail('数据库后端进程终止没有生效，无法验证回滚清理失败');
    }

    private static function lockCount(\PDO $control, int $backendPid): int
    {
        $statement = $control->prepare('SELECT COUNT(*) FROM pg_locks WHERE pid = :pid');
        self::assertNotFalse($statement);
        $statement->execute(['pid' => $backendPid]);
        $count = $statement->fetchColumn();

        return is_numeric($count) ? (int) $count : 0;
    }

    private static function waitBackendAndLocksGone(\PDO $control, int $backendPid): void
    {
        $sessionStatement = $control->prepare('SELECT COUNT(*) FROM pg_stat_activity WHERE pid = :pid');
        $lockStatement = $control->prepare('SELECT COUNT(*) FROM pg_locks WHERE pid = :pid');
        self::assertNotFalse($sessionStatement);
        self::assertNotFalse($lockStatement);
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $sessionStatement->execute(['pid' => $backendPid]);
            $lockStatement->execute(['pid' => $backendPid]);
            $sessions = $sessionStatement->fetchColumn();
            $locks = $lockStatement->fetchColumn();
            if (is_numeric($sessions) && (int) $sessions === 0 && is_numeric($locks) && (int) $locks === 0) {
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

    private static function thinkConnection(): Pgsql
    {
        $config = self::config();

        return new Pgsql([
            'type' => 'pgsql',
            'hostname' => $config['host'],
            'hostport' => (string) $config['port'],
            'database' => $config['database'],
            'username' => $config['username'],
            'password' => $config['password'],
            'charset' => 'utf8',
            'prefix' => '',
            'params' => [\PDO::ATTR_TIMEOUT => 2],
            'break_reconnect' => true,
            'trigger_sql' => false,
        ]);
    }

    private static function database(): ProcessDatabase
    {
        return new ProcessDatabase(self::config());
    }

    /** @return array<array-key, mixed> */
    private static function registryConfig(bool $invalidReplica = true): array
    {
        $write = self::config();
        $read = $write;
        if ($invalidReplica) {
            $read['port'] = 1;
        }
        $writeTarget = 'pgsql://' . $write['host'] . ':' . $write['port'] . '/' . $write['database'];
        $readTarget = 'pgsql://' . $read['host'] . ':' . $read['port'] . '/' . $read['database'];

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
                    'driver' => 'pdo_pgsql',
                    'usage' => 'runtime_write',
                    'runtime_config_key' => 'database.connections.default.write',
                    'migration_target_key' => $writeTarget,
                    'connections_per_process' => 1,
                ],
                [
                    'name' => 'default',
                    'owner' => 'host',
                    'driver' => 'pdo_pgsql',
                    'usage' => 'runtime_read',
                    'runtime_config_key' => 'database.connections.default.read',
                    'migration_target_key' => $readTarget,
                    'connections_per_process' => 1,
                ],
            ],
        ];
    }

    private static function rawPdo(): \PDO
    {
        $config = self::config();

        return new \PDO(
            sprintf(
                'pgsql:host=%s;port=%d;dbname=%s;connect_timeout=2',
                $config['host'],
                $config['port'],
                $config['database'],
            ),
            $config['username'],
            $config['password'],
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }

    /** @return array{host: string, port: int, database: string, username: string, password: string, connect_timeout: int} */
    private static function config(): array
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $parts = parse_url($url);
        self::assertIsArray($parts);
        self::assertSame('pgsql', $parts['scheme'] ?? null);
        $database = ltrim((string) ($parts['path'] ?? ''), '/');
        self::assertNotSame('', $database);

        return [
            'host' => (string) ($parts['host'] ?? '127.0.0.1'),
            'port' => (int) ($parts['port'] ?? 5432),
            'database' => $database,
            'username' => (string) ($parts['user'] ?? ''),
            'password' => (string) ($parts['pass'] ?? ''),
            'connect_timeout' => 2,
            'app_env' => 'test',
        ];
    }
}
