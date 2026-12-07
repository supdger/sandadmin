<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Observation;

use Sandadmin\Infra\Log\RequestScope;

/**
 * PDO 遗留接缝的观测实现。prepared statement 由 ATTR_STATEMENT_CLASS 换成
 * ObservingPdoStatement；DBAL 内部语句会被显式抑制，避免与驱动中间件重复记录。
 */
final class ObservingPdo extends \PDO
{
    /**
     * @param array<int|string, mixed> $options
     */
    public function __construct(
        string $dsn,
        ?string $username,
        ?string $password,
        array $options,
        private readonly SqlObserverInterface $observer,
        private readonly string $connectionName,
        private readonly RequestScope $scope,
    ) {
        $options[\PDO::ATTR_STATEMENT_CLASS] = [
            ObservingPdoStatement::class,
            [$this->observer, $this->connectionName, $this->scope],
        ];
        parent::__construct($dsn, $username, $password, $options);
    }

    /** 连接探活/字符集初始化不是业务 SQL；显式走未观测通道，避免污染请求观测。 */
    public function queryUnobserved(string $query): \PDOStatement|false
    {
        return parent::query($query);
    }

    /** 连接探活/字符集初始化不是业务 SQL；显式走未观测通道，避免污染请求观测。 */
    public function execUnobserved(string $statement): int|false
    {
        return parent::exec($statement);
    }

    /** @return \PDOStatement|false */
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
    {
        $started = hrtime(true);
        try {
            $result = parent::query($query, $fetchMode, ...$fetchModeArgs);
            $this->record($query, $started, $result instanceof \PDOStatement ? SqlOutcome::Success : SqlOutcome::Error);

            return $result;
        } catch (\Throwable $error) {
            $this->record($query, $started, SqlOutcome::Error);
            throw $error;
        }
    }

    public function exec(string $statement): int|false
    {
        $started = hrtime(true);
        try {
            $result = parent::exec($statement);
            $this->record($statement, $started, $result === false ? SqlOutcome::Error : SqlOutcome::Success);

            return $result;
        } catch (\Throwable $error) {
            $this->record($statement, $started, SqlOutcome::Error);
            throw $error;
        }
    }

    private function record(string $sql, int $started, SqlOutcome $outcome): void
    {
        $this->observer->record(SqlEventFactory::create(
            $this->connectionName,
            $sql,
            $started,
            $outcome,
            $this->scope,
        ));
    }
}
