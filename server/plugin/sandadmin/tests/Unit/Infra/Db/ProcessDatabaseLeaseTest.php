<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db;

use Doctrine\DBAL\Exception as DbalException;
use PDO;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\ConnectionBudget;
use Sandadmin\Infra\Db\DatabaseSession;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Db\ProcessNativePdo;
use Sandadmin\Infra\Observability\MetricsRegistry;

/** 语句或结果仍被外部持有时回滚失败：旧对象必须失效，新执行单元换新会话，预算按真实释放时点归还。 */
final class ProcessDatabaseLeaseTest extends TestCase
{
    public function testPreparedStatementInvalidatedAfterCleanupFailure(): void
    {
        $budget = new ConnectionBudget(1);
        $database = $this->database($budget);
        $database->pdo();
        self::assertSame(1, $budget->active());
        $dbal = $database->dbal();
        $statement = $dbal->prepare('SELECT 1');
        $result = $statement->executeQuery();
        self::assertNotFalse($result->fetchAssociative());

        $database->pdo()->beginTransaction();
        $database->close();

        try {
            $statement->executeQuery();
            self::fail('作废后的预编译语句不允许再执行');
        } catch (DbalException) {
        }
        try {
            $result->fetchAssociative();
            self::fail('作废后的结果集不允许再读取');
        } catch (DbalException) {
        }
        self::assertSame(0, $budget->active(), '丢弃物理会话必须同步归还预算槽位');

        $database->beginUse();
        $firstSession = $this->sessions[0] ?? null;
        $reopened = $database->pdo();
        self::assertSame(1, $budget->active(), '重连必须重新占槽而不是泄漏或重复释放');
        self::assertInstanceOf(LeaseProbePdo::class, $reopened);
        self::assertNotSame($firstSession, $reopened, '下一执行单元必须换新物理会话');
        $fresh = $database->dbal()->executeQuery('SELECT 1');
        self::assertSame(1, self::numericOne($fresh->fetchOne()));
    }

    public function testQueryResultInvalidatedAfterCleanupFailure(): void
    {
        $budget = new ConnectionBudget(1);
        $database = $this->database($budget);
        $database->pdo();
        $result = $database->dbal()->executeQuery('SELECT 1');
        self::assertSame(1, self::numericOne($result->fetchOne()));

        $database->pdo()->beginTransaction();
        $database->close();

        try {
            $result->fetchOne();
            self::fail('作废后的直查结果不允许再读取');
        } catch (DbalException) {
        }
        self::assertSame(0, $budget->active());
    }

    public function testHealthySessionKeepsLeasesUsable(): void
    {
        $budget = new ConnectionBudget(1);
        $database = $this->database($budget);
        $database->pdo();
        $result = $database->dbal()->executeQuery('SELECT 1');
        self::assertSame(1, self::numericOne($result->fetchOne()));
        $database->close();
        self::assertSame(0, $budget->active(), '无残留事务的正常收尾同样只释放一次预算');
    }

    public function testNativeFacadeDoesNotPinPhysicalSession(): void
    {
        $budget = new ConnectionBudget(1);
        $database = $this->database($budget);
        $database->pdo();
        $native = $database->dbal()->getNativeConnection();
        self::assertInstanceOf(ProcessNativePdo::class, $native);
        self::assertSame($native, $database->dbal()->getNativeConnection(), '同一代会话必须复用同一个原生门面');
        self::assertNotSame($this->sessions[0] ?? null, $native, '原生门面不得就是底层 PDO 本体');
        $prepared = $native->prepare('SELECT 1');
        self::assertNotFalse($prepared);
        self::assertTrue($prepared->execute());
        self::assertSame(1, self::numericOne($prepared->fetchColumn()));
        $queried = $native->query('SELECT 1');
        self::assertNotFalse($queried);
        self::assertSame(1, self::numericOne($queried->fetchColumn()));

        $database->pdo()->beginTransaction();
        $database->close();

        try {
            $native->query('SELECT 1');
            self::fail('作废后的原生门面不允许再查询');
        } catch (\PDOException) {
        }
        try {
            $prepared->execute();
            self::fail('作废后的原生预编译语句不允许再执行');
        } catch (\PDOException) {
        }
        try {
            $queried->fetchColumn();
            self::fail('作废后的原生查询结果不允许再读取');
        } catch (\PDOException) {
        }
        self::assertSame(0, $budget->active(), '外部持有原生门面与语句也不得阻止预算释放');

        $database->beginUse();
        $reopenedNative = $database->dbal()->getNativeConnection();
        self::assertInstanceOf(ProcessNativePdo::class, $reopenedNative);
        self::assertNotSame($native, $reopenedNative, '重连后必须换新一代原生门面');
        $fresh = $reopenedNative->query('SELECT 1');
        self::assertNotFalse($fresh);
        self::assertSame(1, self::numericOne($fresh->fetchColumn()));
    }

    public function testLeasedStatementIteratorDoesNotPinPhysicalSessionAndInvalidates(): void
    {
        $budget = new ConnectionBudget(1);
        $database = $this->database($budget);
        $database->pdo();
        $sessionRef = \WeakReference::create($this->sessions[0]);
        $this->sessions = [];

        $native = $database->dbal()->getNativeConnection();
        self::assertInstanceOf(ProcessNativePdo::class, $native);

        $complete = $native->query('SELECT 1 AS n UNION ALL SELECT 2 AS n');
        self::assertNotFalse($complete);
        $complete->setFetchMode(PDO::FETCH_ASSOC);
        $rows = [];
        foreach ($complete as $index => $row) {
            self::assertIsInt($index);
            $rows[$index] = $row;
        }
        self::assertSame([
            0 => ['n' => 1],
            1 => ['n' => 2],
        ], $rows);

        $midStream = $native->query('SELECT 10 AS n UNION ALL SELECT 20 AS n');
        self::assertNotFalse($midStream);
        $midStream->setFetchMode(PDO::FETCH_ASSOC);
        $midIterator = $midStream->getIterator();
        $midIterator->rewind();
        self::assertTrue($midIterator->valid());
        self::assertSame(0, $midIterator->key());
        self::assertSame(['n' => 10], $midIterator->current());

        $pending = $native->query('SELECT 30 AS n');
        self::assertNotFalse($pending);
        $pendingIterator = $pending->getIterator();

        $database->pdo()->beginTransaction();
        $database->close();

        self::assertSame(0, $budget->active(), '外部持有语句迭代器也不得阻止预算释放');
        self::assertNull($sessionRef->get(), '外部持有语句迭代器不得继续钉住底层物理 PDO 连接');

        try {
            $midIterator->next();
            self::fail('会话作废后继续推进迭代器必须失败');
        } catch (\PDOException) {
        }
        try {
            $pendingIterator->rewind();
            self::fail('会话作废后启动已获取的迭代器必须失败');
        } catch (\PDOException) {
        }
        try {
            $pending->getIterator();
            self::fail('会话作废后再次获取迭代器必须失败');
        } catch (\PDOException) {
        }
    }

    /** @var list<PDO> */
    private array $sessions = [];

    private static function numericOne(mixed $value): int
    {
        self::assertTrue(is_numeric($value), '探针查询必须返回数值');

        return (int) $value;
    }

    private function database(ConnectionBudget $budget): ProcessDatabase
    {
        $this->sessions = [];

        return new ProcessDatabase(
            ['driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'app', 'username' => 'app'],
            DatabaseSession::PURPOSE_RUNTIME,
            metrics: new MetricsRegistry(),
            connector: function (): PDO {
                return $this->sessions[] = new LeaseProbePdo();
            },
            budget: $budget,
        );
    }
}

/** 探针会话：sqlite 内存库承担真实语句执行，回滚固定失败以制造受污染会话。 */
final class LeaseProbePdo extends PDO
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
