<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db;

use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\Observation\ObservingConnection;
use Sandadmin\Infra\Db\Observation\ObservingPdo;
use Sandadmin\Infra\Db\Observation\SqlEvent;
use Sandadmin\Infra\Db\Observation\SqlObserverInterface;
use Sandadmin\Infra\Db\Observation\SqlOutcome;
use Sandadmin\Infra\Log\RequestScope;

/** SQL 观测接缝：直接执行、预编译执行、异常与请求号绑定都不依赖真实数据库。 */
final class SqlObservationTest extends TestCase
{
    protected function tearDown(): void
    {
        (new RequestScope())->clear();
    }

    public function testQueryExecAndPreparedExecuteAreMeasuredOnceWithRequestId(): void
    {
        $result = $this->createStub(Result::class);
        $inner = new FakeObservedConnection($result);
        $observer = new RecordingSqlObserver();
        $scope = new RequestScope();
        $connection = new ObservingConnection($inner, $observer, 'host:default:runtime_write', $scope);

        $scope->bind('req_alpha_0001');
        $connection->query("SELECT id FROM sand_system_user WHERE name = 'secret-alpha'");
        $connection->exec("UPDATE sand_system_user SET name = 'secret-beta' WHERE id = 42");
        $statement = $connection->prepare('SELECT id FROM sand_system_user WHERE name = ?');
        $statement->bindValue(1, 'secret-gamma', ParameterType::STRING);
        $statement->execute();

        self::assertSame(1, $inner->queryCount);
        self::assertSame(1, $inner->execCount);
        self::assertSame(1, $inner->executeCount);
        self::assertCount(3, $observer->events);
        foreach ($observer->events as $event) {
            self::assertSame('req_alpha_0001', $event->requestId);
            self::assertSame(SqlOutcome::Success, $event->outcome);
            self::assertSame('host:default:runtime_write', $event->connectionName);
            self::assertGreaterThanOrEqual(0.0, $event->durationMs);
        }

        $encoded = json_encode($observer->events);
        self::assertIsString($encoded);
        self::assertStringNotContainsString('secret-alpha', $encoded);
        self::assertStringNotContainsString('secret-beta', $encoded);
        self::assertStringNotContainsString('secret-gamma', $encoded);
        self::assertStringNotContainsString('sand_system_user', $encoded, '日志只写 SQL 指纹，不写原始 SQL');

        $scope->clear();
        $scope->bind('req_beta_0002');
        $statement->execute();
        self::assertSame('req_beta_0002', $observer->events[3]->requestId);
        self::assertSame('req_alpha_0001', $observer->events[2]->requestId, '旧请求号不得串到新执行单元');
    }

    public function testLegacyPdoSeamRecordsQueryExecAndPreparedExecuteOnce(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('pdo_sqlite 仅作为 PDO 观测替身，不是应用支持方言');
        }
        $observer = new RecordingSqlObserver();
        $scope = new RequestScope();
        $scope->bind('req_pdo_0001');
        $pdo = new ObservingPdo(
            'sqlite::memory:',
            null,
            null,
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
            $observer,
            'host:default:runtime_write',
            $scope,
        );

        $pdo->exec('CREATE TABLE observation_probe (id INTEGER PRIMARY KEY, name TEXT)');
        $statement = $pdo->prepare('INSERT INTO observation_probe (name) VALUES (?)');
        self::assertInstanceOf(\PDOStatement::class, $statement);
        $statement->bindValue(1, 'secret-pdo', \PDO::PARAM_STR);
        $statement->execute();
        $pdo->query('SELECT id, name FROM observation_probe');

        self::assertCount(3, $observer->events);
        foreach ($observer->events as $event) {
            self::assertSame('req_pdo_0001', $event->requestId);
            self::assertSame('host:default:runtime_write', $event->connectionName);
        }
        $encoded = json_encode($observer->events);
        self::assertIsString($encoded);
        self::assertStringNotContainsString('secret-pdo', $encoded);
        self::assertStringNotContainsString('observation_probe', $encoded);

        $suppressed = $pdo->prepare('INSERT INTO observation_probe (name) VALUES (?)');
        self::assertInstanceOf(\Sandadmin\Infra\Db\Observation\ObservingPdoStatement::class, $suppressed);
        $suppressed->suppressObservation();
        $suppressed->execute(['already-counted-by-dbal']);
        self::assertCount(3, $observer->events, 'DBAL 接管语句必须抑制 PDO 层重复记录');
    }

    public function testFailedExecuteRecordsErrorWithoutRawExceptionText(): void
    {
        $result = $this->createStub(Result::class);
        $inner = new FakeObservedConnection($result, new \RuntimeException('boom secret detail'));
        $observer = new RecordingSqlObserver();
        $scope = new RequestScope();
        $connection = new ObservingConnection($inner, $observer, 'host:default:runtime_write', $scope);
        $scope->bind('req_error_0001', 'task_001', 2);

        try {
            $connection->prepare('UPDATE sand_system_user SET name = ?')->execute();
            self::fail('底层异常必须原样抛出');
        } catch (\RuntimeException $error) {
            self::assertSame('boom secret detail', $error->getMessage());
        }

        self::assertCount(1, $observer->events);
        $event = $observer->events[0];
        self::assertSame(SqlOutcome::Error, $event->outcome);
        self::assertSame('req_error_0001', $event->requestId);
        self::assertSame('task_001', $event->taskId);
        self::assertSame(2, $event->attempt);
        $encoded = json_encode($event);
        self::assertIsString($encoded);
        self::assertStringNotContainsString('boom secret detail', $encoded);
    }
}

/** @internal 测试用记录器，只暴露事件值对象。 */
final class RecordingSqlObserver implements SqlObserverInterface
{
    /** @var list<SqlEvent> */
    public array $events = [];

    public function record(SqlEvent $event): void
    {
        $this->events[] = $event;
    }
}

/** @internal 手写驱动连接替身：DBAL 接口很窄，mock 动态行为不进被测实现。 */
final class FakeObservedConnection implements DriverConnection
{
    public int $queryCount = 0;

    public int $execCount = 0;

    public int $executeCount = 0;

    public function __construct(
        private readonly Result $result,
        private readonly ?\Throwable $executeError = null,
    ) {
    }

    public function prepare(string $sql): Statement
    {
        return new FakeObservedStatement($this->result, $this->executeError, $this);
    }

    public function query(string $sql): Result
    {
        $this->queryCount++;

        return $this->result;
    }

    public function quote(string $value): string
    {
        return str_replace("'", "''", $value);
    }

    public function exec(string $sql): int
    {
        $this->execCount++;

        return 1;
    }

    public function lastInsertId(): int
    {
        return 0;
    }

    public function beginTransaction(): void
    {
    }

    public function commit(): void
    {
    }

    public function rollBack(): void
    {
    }

    public function getNativeConnection(): object
    {
        return new \stdClass();
    }

    public function getServerVersion(): string
    {
        return '15.0';
    }
}

/** @internal 预编译语句替身；绑定值只留在替身内，观测事件不得读取。 */
final class FakeObservedStatement implements Statement
{
    /** @var array<int|string, mixed> */
    public array $bindings = [];

    public function __construct(
        private readonly Result $result,
        private readonly ?\Throwable $executeError,
        private readonly FakeObservedConnection $connection,
    ) {
    }

    public function bindValue(int|string $param, mixed $value, ParameterType $type): void
    {
        $this->bindings[$param] = $value;
    }

    public function execute(): Result
    {
        $this->connection->executeCount++;
        if ($this->executeError instanceof \Throwable) {
            throw $this->executeError;
        }

        return $this->result;
    }
}
