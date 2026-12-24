<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PDO;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\Connection\ConnectionAccessException;
use Sandadmin\Infra\Db\ConnectionBudget;
use Sandadmin\Infra\Db\DatabaseSession;
use Sandadmin\Infra\Db\Exception\TransactionResidueException;
use Sandadmin\Infra\Db\PdoError;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Db\ReplicaRouter;
use Sandadmin\Infra\Db\TransactionGuard;
use Sandadmin\Infra\Observability\MetricsRegistry;

final class DatabaseGovernanceTest extends TestCase
{
    public function testProcessDatabaseReconnectsAfterConnectionLossAndIncrementsGeneration(): void
    {
        $metrics = new MetricsRegistry();
        $connectCount = 0;
        $connector = static function () use (&$connectCount): PDO {
            $connectCount++;

            return new PDO('sqlite::memory:');
        };

        $database = new ProcessDatabase(
            self::validConfig(),
            DatabaseSession::PURPOSE_RUNTIME,
            null,
            'default',
            $metrics,
            $connector,
        );

        $first = $database->pdo();
        self::assertSame(1, $connectCount);
        self::assertSame(1, $database->generation());
        self::assertTrue($database->isConnected());

        // 模拟连接断开故障，记录异常后标记待重建。
        $brokenError = new \PDOException('SQLSTATE[08006] server closed the connection unexpectedly');
        $brokenError->errorInfo = ['08006', 7, 'server closed the connection unexpectedly'];
        $database->noteException($brokenError);
        self::assertTrue($database->isBroken());
        self::assertFalse($database->isConnected());

        // 下一次请求 beginUse() 触发重建连接，物理代次递增。
        $database->beginUse();
        $second = $database->pdo();
        self::assertNotSame($first, $second);
        self::assertSame(2, $connectCount);
        self::assertGreaterThan(1, $database->generation());
        self::assertFalse($database->isBroken());

        $rendered = $metrics->render();
        self::assertStringContainsString('sandadmin_db_reconnects_total{connection="default",driver="pdo_pgsql"} 1', $rendered);
        self::assertStringContainsString('sandadmin_db_reconnect_duration_seconds_count{connection="default",driver="pdo_pgsql"} 1', $rendered);
    }

    public function testProcessDatabaseMarksBrokenOnReadOnlyFailoverAndIgnoresConstraintError(): void
    {
        $connectCount = 0;
        $database = new ProcessDatabase(
            self::validConfig(),
            DatabaseSession::PURPOSE_RUNTIME,
            null,
            'default',
            null,
            static function () use (&$connectCount): PDO {
                $connectCount++;

                return new PDO('sqlite::memory:');
            },
        );
        $database->pdo();

        // 唯一约束错误不触发断连重建。
        $constraintError = new \PDOException('SQLSTATE[23505] duplicate key value');
        $constraintError->errorInfo = ['23505', 7, 'duplicate key value'];
        $database->noteException($constraintError);
        self::assertFalse($database->isBroken());

        // PG 主备切换降级只读（25006）触发待重建。
        $pgReadOnly = new \PDOException('SQLSTATE[25006] cannot execute INSERT in a read-only transaction');
        $pgReadOnly->errorInfo = ['25006', 7, 'cannot execute INSERT in a read-only transaction'];
        self::assertTrue(PdoError::isReadOnlyFailover($pgReadOnly));
        $database->noteException($pgReadOnly);
        self::assertTrue($database->isBroken());

        $database->beginUse();
        $database->pdo();
        self::assertSame(2, $connectCount);

        // MySQL 只读错误码 1290 / 1836 同样识别。
        $mysqlReadOnly = new \PDOException('SQLSTATE[HY000] The MySQL server is running with the --read-only option');
        $mysqlReadOnly->errorInfo = ['HY000', 1290, 'read-only'];
        self::assertTrue(PdoError::isReadOnlyFailover($mysqlReadOnly));
    }

    public function testMigrationConnectionForbidsAutomaticReconnectAfterBreak(): void
    {
        $database = new ProcessDatabase(
            self::validConfig(),
            DatabaseSession::PURPOSE_MIGRATION,
            null,
            'migration',
            null,
            static fn (): PDO => new PDO('sqlite::memory:'),
        );
        $database->pdo();

        $lost = new \PDOException('SQLSTATE[08006] connection reset');
        $lost->errorInfo = ['08006', 7, 'connection reset'];
        $database->noteException($lost);
        $database->beginUse();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('迁移物理连接已中断，禁止自动重连');
        $database->pdo();
    }

    public function testReplicaPurposeDoesNotRequireWritablePrimary(): void
    {
        $receivedWritable = null;
        $database = new ProcessDatabase(
            self::validConfig(),
            DatabaseSession::PURPOSE_REPLICA,
            null,
            'default_read',
            null,
            static function (
                array $config,
                string $purpose,
                mixed $generation,
                mixed $observer,
                string $name,
                bool $requireWritable,
            ) use (&$receivedWritable): PDO {
                $receivedWritable = $requireWritable;

                return new PDO('sqlite::memory:');
            },
        );
        $database->pdo();

        self::assertFalse($database->requiresWritable());
        self::assertFalse($receivedWritable);
    }

    public function testProcessDatabaseAssertNoTransactionRollsBackResidue(): void
    {
        $database = new ProcessDatabase(
            self::validConfig(),
            DatabaseSession::PURPOSE_RUNTIME,
            null,
            'default',
            null,
            static fn (): PDO => new PDO('sqlite::memory:'),
        );
        $pdo = $database->pdo();
        $pdo->beginTransaction();

        try {
            $database->assertNoTransaction();
            self::fail('存在未提交事务时必须抛出 TransactionResidueException');
        } catch (TransactionResidueException) {
            self::assertFalse($pdo->inTransaction());
        }
    }

    public function testReplicaRouterHandlesStickyPrimaryAndFailoverRecovery(): void
    {
        $primary = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $replica = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $metrics = new MetricsRegistry();
        $now = 100.0;

        $router = new ReplicaRouter(
            static fn (): Connection => $primary,
            static fn (): Connection => $replica,
            5.0,
            $metrics,
            static function () use (&$now): float {
                return $now;
            },
        );

        // 正常读走从库，强一致读走主库。
        self::assertSame($replica, $router->read());
        self::assertSame($primary, $router->read(true));

        // 写操作后同请求读粘滞到主库，清理后恢复。
        self::assertSame($primary, $router->write());
        self::assertTrue($router->isStickyPrimary());
        self::assertSame($primary, $router->read());
        $router->resetRequest();
        self::assertSame($replica, $router->read());

        // 从库故障时自动回退主库重放安全读，并进入 5 秒冷却窗口。
        $targets = [];
        $outcome = $router->runRead(static function (Connection $connection) use ($replica, &$targets): string {
            $targets[] = $connection === $replica ? 'replica' : 'primary';
            if ($connection === $replica) {
                $error = new \PDOException('SQLSTATE[08006] connection refused');
                $error->errorInfo = ['08006', 7, 'connection refused'];
                throw $error;
            }

            return 'ok-from-primary';
        });

        self::assertSame('ok-from-primary', $outcome);
        self::assertSame(['replica', 'primary'], $targets);
        self::assertSame(1, $router->fallbackCount());
        self::assertFalse($router->isReplicaHealthy());
        self::assertSame($primary, $router->read());

        // 冷却期满后自动恢复走从库。
        $now = 105.1;
        self::assertTrue($router->isReplicaHealthy());
        self::assertSame($replica, $router->read());
        self::assertStringContainsString('sandadmin_db_replica_fallback_total', $metrics->render());
    }

    public function testReplicaRouterDoesNotRetryNonIdempotentWriteOrBusinessError(): void
    {
        $primary = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $replica = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $router = new ReplicaRouter(
            static fn (): Connection => $primary,
            static fn (): Connection => $replica,
        );

        // 业务异常不回主重放。
        $readCalls = 0;
        $readError = '';
        try {
            $router->runRead(static function () use (&$readCalls): string {
                $readCalls++;
                throw new \InvalidArgumentException('business validation failed');
            });
        } catch (\InvalidArgumentException $error) {
            $readError = $error->getMessage();
        }
        self::assertSame('business validation failed', $readError);
        self::assertSame(1, $readCalls);
        self::assertSame(0, $router->fallbackCount());

        // 写连接故障严禁静默重试。
        $writeCalls = 0;
        $writeError = '';
        try {
            $router->runWrite(static function () use (&$writeCalls): string {
                $writeCalls++;
                $error = new \PDOException('SQLSTATE[08006] connection reset');
                $error->errorInfo = ['08006', 7, 'connection reset'];
                throw $error;
            });
        } catch (\PDOException $error) {
            $writeError = $error->getMessage();
        }
        self::assertStringContainsString('connection reset', $writeError);
        self::assertSame(1, $writeCalls);
    }

    public function testConnectionBudgetEvaluatesCapacityAndGuardsRuntimeSlots(): void
    {
        $budgetFile = dirname(__DIR__, 4) . '/config/connection-budget.generated.json';
        $passReport = ConnectionBudget::evaluateFile($budgetFile, 16, 100);
        self::assertTrue($passReport['ok']);
        self::assertSame(64, $passReport['required']);
        self::assertSame(70, $passReport['limit']);
        self::assertSame(17, $passReport['max_processes']);

        $failReport = ConnectionBudget::evaluateFile($budgetFile, 20, 100);
        self::assertFalse($failReport['ok']);
        self::assertSame(80, $failReport['required']);

        $metrics = new MetricsRegistry();
        $budget = new ConnectionBudget(2, $metrics);
        $budget->acquire();
        $budget->acquire();
        self::assertSame(2, $budget->active());

        try {
            $budget->acquire();
            self::fail('预算耗尽必须立即拒绝');
        } catch (ConnectionAccessException) {
            self::assertStringContainsString('sandadmin_db_budget_rejected_total', $metrics->render());
        }

        $budget->release();
        $budget->release();
        self::assertSame(0, $budget->active());

        // run() 异常时自动归还槽位。
        $insideActive = 0;
        try {
            $budget->run(static function () use ($budget, &$insideActive): string {
                $insideActive = $budget->active();
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException) {
        }
        self::assertSame(1, $insideActive);
        self::assertSame(0, $budget->active());
    }

    public function testTransactionGuardCommitsRollsBackAndRecordsSlowTransaction(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT)');

        $metrics = new MetricsRegistry();
        $ticks = [10.0, 12.5, 20.0, 20.1];
        $guard = new TransactionGuard(2.0, $metrics, static function () use (&$ticks): float {
            return array_shift($ticks) ?? 30.0;
        });

        $inserted = $guard->run($connection, static function (Connection $db): int {
            $db->executeStatement("INSERT INTO items (id, name) VALUES (1, 'alpha')");

            return 1;
        });
        self::assertSame(1, $inserted);
        $afterCommit = $connection->fetchOne('SELECT COUNT(*) FROM items');
        self::assertTrue(is_numeric($afterCommit) && (int) $afterCommit === 1);
        TransactionGuard::assertClean($connection);
        self::assertStringContainsString('sandadmin_db_slow_transactions_total', $metrics->render());

        // 异常路径全量回滚。
        $rollbackError = '';
        try {
            $guard->run($connection, static function (Connection $db): int {
                $db->executeStatement("INSERT INTO items (id, name) VALUES (2, 'beta')");
                throw new \RuntimeException('rollback me');
            });
        } catch (\RuntimeException $error) {
            $rollbackError = $error->getMessage();
        }
        self::assertSame('rollback me', $rollbackError);
        $afterRollback = $connection->fetchOne('SELECT COUNT(*) FROM items');
        self::assertTrue(is_numeric($afterRollback) && (int) $afterRollback === 1);
        TransactionGuard::assertClean($connection);
    }

    public function testConnectionBudgetIsEnforcedAcrossPhysicalConnectionLifecycle(): void
    {
        $budget = new ConnectionBudget(1);
        $connector = static fn (): PDO => new PDO('sqlite::memory:');
        $first = new ProcessDatabase(self::validConfig(), DatabaseSession::PURPOSE_RUNTIME, null, 'first', null, $connector, null, $budget);
        $second = new ProcessDatabase(self::validConfig(), DatabaseSession::PURPOSE_RUNTIME, null, 'second', null, $connector, null, $budget);

        $first->pdo();
        self::assertSame(1, $budget->active());
        try {
            $second->pdo();
            self::fail('第二个物理连接超出进程预算时必须拒绝');
        } catch (ConnectionAccessException) {
            // 拒绝不得占用槽位；下面关闭首个连接后用第二个连接验证可恢复。
        }

        $first->close();
        self::assertSame(0, $budget->active());
        $second->pdo();
        self::assertSame(1, $budget->active());
    }

    public function testProcessDatabaseTransactionalRunsThroughGuard(): void
    {
        $metrics = new MetricsRegistry();
        $database = new ProcessDatabase(
            self::validConfig(),
            DatabaseSession::PURPOSE_RUNTIME,
            null,
            'default',
            $metrics,
            static fn (): PDO => new PDO('sqlite::memory:'),
        );
        $connection = $database->dbal();
        $connection->executeStatement('CREATE TABLE guarded_items (id INTEGER PRIMARY KEY)');

        try {
            $connection->transactional(static function (Connection $db): void {
                if ($db->executeStatement('INSERT INTO guarded_items (id) VALUES (1)') !== 0) {
                    throw new \RuntimeException('rollback through guard');
                }
            });
            self::fail('事务内异常必须向外抛出');
        } catch (\RuntimeException $error) {
            self::assertSame('rollback through guard', $error->getMessage());
        }

        $remaining = $connection->fetchOne('SELECT COUNT(*) FROM guarded_items');
        self::assertTrue($remaining === 0 || $remaining === '0');
        self::assertStringContainsString('outcome="rolled_back"', $metrics->render());
    }

    public function testCleanupIsolationStaysBrokenUntilNextPhysicalReconnect(): void
    {
        $connectCount = 0;
        $database = new ProcessDatabase(
            self::validConfig(),
            DatabaseSession::PURPOSE_RUNTIME,
            null,
            'default',
            null,
            static function () use (&$connectCount): PDO {
                $connectCount++;

                return new PDO('sqlite::memory:');
            },
        );
        $database->pdo();

        $database->isolateAfterCleanupFailure();
        self::assertTrue($database->isBroken(), '事务清理失败隔离标记不得被丢弃物理会话时擦掉');

        $database->beginUse();
        $database->pdo();
        self::assertSame(2, $connectCount);
        self::assertFalse($database->isBroken(), '下一执行单元完成物理重建后才允许清除隔离标记');
    }

    public function testTransactionCleanupFailureIsMeasuredAndIsolatesConnection(): void
    {
        $base = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection = new RollbackFailureConnection($base->getParams(), $base->getDriver());
        $metrics = new MetricsRegistry();
        $isolated = false;
        $guard = new TransactionGuard(
            2.0,
            $metrics,
            null,
            static function () use (&$isolated): void {
                $isolated = true;
            },
        );

        try {
            $guard->run($connection, static function () use ($connection): void {
                if ($connection->getTransactionNestingLevel() > 0) {
                    throw new \RuntimeException('business failure');
                }
            });
            self::fail('业务异常不能因为回滚失败而吞掉');
        } catch (\RuntimeException $error) {
            self::assertSame('business failure', $error->getMessage());
        }

        self::assertTrue($isolated, '回滚清理失败必须隔离连接');
        self::assertStringContainsString('sandadmin_db_transaction_cleanup_failures_total', $metrics->render());
    }

    /** @return array<string, mixed> */
    private static function validConfig(): array
    {
        return [
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => 5432,
            'database' => 'sandadmin',
            'username' => 'sandadmin',
            'password' => 'secret',
            'app_env' => 'local',
        ];
    }
}

/** 只在回滚路径失败的连接替身，用来验证清理失败会计量并隔离连接。 */
final class RollbackFailureConnection extends Connection
{
    public function rollBack(): void
    {
        throw new \RuntimeException('rollback backend failed');
    }
}
