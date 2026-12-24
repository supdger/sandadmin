<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseSession;
use Sandadmin\Infra\Db\Exception\TransactionResidueException;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Observability\MetricsRegistry;

/** 回滚抛非连接型异常时，受污染会话必须销毁并计数，不能留给下一执行单元。 */
final class ProcessDatabaseCleanupTest extends TestCase
{
    /** @return iterable<string, array{bool, string}> */
    public static function cleanupPaths(): iterable
    {
        foreach (['原生事务' => false, 'DBAL 事务' => true] as $label => $viaDbal) {
            yield $label . '收尾断言' => [$viaDbal, 'assertNoTransaction'];
            yield $label . '关闭' => [$viaDbal, 'close'];
        }
    }

    #[DataProvider('cleanupPaths')]
    public function testRollbackFailureDestroysSessionAndCountsOnce(bool $viaDbal, string $method): void
    {
        $sessions = [];
        $metrics = new MetricsRegistry();
        $database = self::database(DatabaseSession::PURPOSE_RUNTIME, $sessions, $metrics);
        $database->pdo();
        if ($viaDbal) {
            $database->dbal()->beginTransaction();
        } else {
            $database->pdo()->beginTransaction();
        }

        try {
            $database->{$method}();
            self::assertSame('close', $method, '收尾断言发现残留事务必须抛出');
        } catch (TransactionResidueException) {
            self::assertSame('assertNoTransaction', $method);
        }

        self::assertFalse($database->isConnected());
        self::assertSame(0, $database->dbal()->getTransactionNestingLevel());
        self::assertMatchesRegularExpression('/sandadmin_db_transaction_cleanup_failures_total\{[^}]*\} 1\b/', $metrics->render());
        $database->beginUse();
        self::assertNotSame($sessions[0], $database->pdo(), '下一执行单元必须换新物理会话');
    }

    public function testMigrationSessionIsNotReopenedAfterCleanupFailure(): void
    {
        $sessions = [];
        $database = self::database(DatabaseSession::PURPOSE_MIGRATION, $sessions, new MetricsRegistry());
        $database->pdo()->beginTransaction();
        $database->close();

        $this->expectException(\RuntimeException::class);
        $database->pdo();
    }

    /** @param list<PDO> $sessions */
    private static function database(string $purpose, array &$sessions, MetricsRegistry $metrics): ProcessDatabase
    {
        return new ProcessDatabase(
            ['driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'app', 'username' => 'app'],
            $purpose,
            metrics: $metrics,
            connector: static function () use (&$sessions): PDO {
                return $sessions[] = new RollbackFailingPdo();
            },
        );
    }
}

/** 回滚固定抛语法类错误（非连接型），事务保持打开。 */
final class RollbackFailingPdo extends PDO
{
    public function __construct()
    {
        parent::__construct('sqlite::memory:');
    }

    public function rollBack(): bool
    {
        $error = new \PDOException('rollback rejected');
        $error->errorInfo = ['42601', 7, 'rollback rejected'];

        throw $error;
    }
}
