<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Observation;

use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Sandadmin\Infra\Log\RequestScope;

/** 预编译语句只在实际 execute 计时；绑定值不进入事件。 */
final class ObservingStatement extends AbstractStatementMiddleware
{
    public function __construct(
        Statement $statement,
        private readonly string $sql,
        private readonly SqlObserverInterface $observer,
        private readonly string $connectionName,
        private readonly RequestScope $scope,
    ) {
        parent::__construct($statement);
    }

    public function execute(): Result
    {
        $started = hrtime(true);
        try {
            $result = parent::execute();
            $this->record($started, SqlOutcome::Success);

            return $result;
        } catch (\Throwable $error) {
            $this->record($started, SqlOutcome::Error);
            throw $error;
        }
    }

    private function record(int $started, SqlOutcome $outcome): void
    {
        $this->observer->record(SqlEventFactory::create(
            $this->connectionName,
            $this->sql,
            $started,
            $outcome,
            $this->scope,
        ));
    }
}
