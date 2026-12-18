<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use PDO;
use PDOStatement;
use Sandadmin\Infra\Db\Observation\SqlEventFactory;
use Sandadmin\Infra\Db\Observation\SqlObserverInterface;
use Sandadmin\Infra\Db\Observation\SqlOutcome;
use Sandadmin\Infra\Log\RequestScope;

/** 旧 PDO 直连入口的慢查询计时壳；连接行为仍由 DatabaseTransport 统一建立。 */
final class SlowQueryPdo extends PDO
{
    private readonly RequestScope $scope;

    /**
     * @param array<int|string, mixed> $options
     */
    public function __construct(
        string $dsn,
        ?string $username,
        ?string $password,
        ?array $options,
        private readonly string $driverName,
        private readonly ?DatabaseSessionGeneration $generation = null,
        private readonly ?SqlObserverInterface $observer = null,
        private readonly string $connectionName = 'default',
    ) {
        $this->scope = new RequestScope();
        parent::__construct($dsn, $username, $password, $options);
        $this->setAttribute(
            PDO::ATTR_STATEMENT_CLASS,
            [SlowPdoStatement::class, [$this->driverName, $this->generation, $this->observer, $this->connectionName, $this->scope]],
        );
    }

    /** 连接探活与 DBAL 内部查询走未观测通道，避免与 ObservingDriver 重复计数。 */
    public function queryUnobserved(string $query): PDOStatement|false
    {
        return parent::query($query);
    }

    /** 连接初始化与 DBAL 内部 exec 走未观测通道，避免重复计数。 */
    public function execUnobserved(string $statement): int|false
    {
        return parent::exec($statement);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $started = hrtime(true);
        try {
            $result = $fetchMode === null
                ? parent::query($query)
                : parent::query($query, $fetchMode, ...$fetchModeArgs);
            $ok = $result !== false;
            SlowQuery::note('pdo_query', $this->driverName, $query, (hrtime(true) - $started) / 1_000_000, $ok ? 'ok' : 'error');
            $this->recordObserver($query, $started, $ok ? SqlOutcome::Success : SqlOutcome::Error);

            return $result;
        } catch (\PDOException $exception) {
            SlowQuery::note('pdo_query', $this->driverName, $query, (hrtime(true) - $started) / 1_000_000, 'error');
            $this->recordObserver($query, $started, SqlOutcome::Error);

            throw $exception;
        }
    }

    public function exec(string $statement): int|false
    {
        $started = hrtime(true);
        try {
            $result = parent::exec($statement);
            $ok = $result !== false;
            SlowQuery::note('pdo_exec', $this->driverName, $statement, (hrtime(true) - $started) / 1_000_000, $ok ? 'ok' : 'error');
            $this->recordObserver($statement, $started, $ok ? SqlOutcome::Success : SqlOutcome::Error);

            return $result;
        } catch (\PDOException $exception) {
            SlowQuery::note('pdo_exec', $this->driverName, $statement, (hrtime(true) - $started) / 1_000_000, 'error');
            $this->recordObserver($statement, $started, SqlOutcome::Error);

            throw $exception;
        }
    }

    private function recordObserver(string $sql, int $started, SqlOutcome $outcome): void
    {
        if (!$this->observer instanceof SqlObserverInterface) {
            return;
        }
        $this->observer->record(SqlEventFactory::create(
            $this->connectionName,
            $sql,
            $started,
            $outcome,
            $this->scope,
        ));
    }
}
