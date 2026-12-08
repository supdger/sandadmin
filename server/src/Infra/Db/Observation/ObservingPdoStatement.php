<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Observation;

use Sandadmin\Infra\Log\RequestScope;

/** PDO 预编译语句观测：只计时实际 execute；DBAL 管线路径可逐句抑制，保证单次执行只记一次。 */
final class ObservingPdoStatement extends \PDOStatement
{
    private bool $observationSuppressed = false;

    protected function __construct(
        private readonly SqlObserverInterface $observer,
        private readonly string $connectionName,
        private readonly RequestScope $scope,
    ) {
    }

    public function suppressObservation(): void
    {
        $this->observationSuppressed = true;
    }

    /** @param array<array-key, mixed>|null $params */
    public function execute(?array $params = null): bool
    {
        if ($this->observationSuppressed) {
            return parent::execute($params);
        }
        $sql = (string) $this->queryString;
        $started = hrtime(true);
        try {
            $result = parent::execute($params);
            $this->observer->record(SqlEventFactory::create(
                $this->connectionName,
                $sql,
                $started,
                $result ? SqlOutcome::Success : SqlOutcome::Error,
                $this->scope,
            ));

            return $result;
        } catch (\Throwable $error) {
            $this->observer->record(SqlEventFactory::create(
                $this->connectionName,
                $sql,
                $started,
                SqlOutcome::Error,
                $this->scope,
            ));
            throw $error;
        }
    }
}
