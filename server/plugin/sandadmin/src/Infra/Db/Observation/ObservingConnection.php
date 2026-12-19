<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Observation;

use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Sandadmin\Infra\Log\RequestScope;

/** 覆盖 DBAL 直接 query/exec 与预编译语句入口；事务方法不计为业务 SQL。 */
final class ObservingConnection extends AbstractConnectionMiddleware
{
    public function __construct(
        \Doctrine\DBAL\Driver\Connection $connection,
        private readonly SqlObserverInterface $observer,
        private readonly string $connectionName,
        private readonly RequestScope $scope,
    ) {
        parent::__construct($connection);
    }

    public function prepare(string $sql): Statement
    {
        return new ObservingStatement(parent::prepare($sql), $sql, $this->observer, $this->connectionName, $this->scope);
    }

    public function query(string $sql): Result
    {
        $started = hrtime(true);
        try {
            $result = parent::query($sql);
            $this->record($sql, $started, SqlOutcome::Success);

            return $result;
        } catch (\Throwable $error) {
            $this->record($sql, $started, SqlOutcome::Error);
            throw $error;
        }
    }

    public function exec(string $sql): int|string
    {
        $started = hrtime(true);
        try {
            $result = parent::exec($sql);
            $this->record($sql, $started, SqlOutcome::Success);

            return $result;
        } catch (\Throwable $error) {
            $this->record($sql, $started, SqlOutcome::Error);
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
