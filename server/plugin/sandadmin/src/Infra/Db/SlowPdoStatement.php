<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use PDOException;
use PDOStatement;
use Sandadmin\Infra\Db\Observation\SqlEventFactory;
use Sandadmin\Infra\Db\Observation\SqlObserverInterface;
use Sandadmin\Infra\Db\Observation\SqlOutcome;
use Sandadmin\Infra\Log\RequestScope;

/** PDO 直连预编译语句的慢查询计时壳；SQL 原文与参数只用于进程内执行，不写入事件。 */
final class SlowPdoStatement extends PDOStatement
{
    private string $entry = 'pdo_prepared_execute';

    private bool $observe = true;

    private readonly ?int $preparedGeneration;

    protected function __construct(
        private readonly string $driverName,
        private readonly ?DatabaseSessionGeneration $generationSource = null,
        private readonly ?SqlObserverInterface $observer = null,
        private readonly string $connectionName = 'default',
        private readonly ?RequestScope $scope = null,
    ) {
        $this->preparedGeneration = $generationSource?->generation();
    }

    public function useEntry(string $entry): void
    {
        $this->entry = $entry;
    }

    /** DBAL 驱动层自带观测时调用，避免 PDO 与 DBAL 双重计数。 */
    public function suppressObservation(): void
    {
        $this->observe = false;
    }

    /** @param array<string, scalar|null>|null $params */
    public function execute(?array $params = null): bool
    {
        $this->assertCurrentGeneration();
        $started = hrtime(true);
        try {
            $result = parent::execute($params);
            $this->note($started, $result ? 'ok' : 'error');

            return $result;
        } catch (PDOException $exception) {
            $this->note($started, 'error');

            throw $exception;
        }
    }

    private function assertCurrentGeneration(): void
    {
        if ($this->generationSource !== null
            && $this->preparedGeneration !== null
            && $this->preparedGeneration !== $this->generationSource->generation()
        ) {
            throw new PDOException('数据库物理会话已更替，预编译语句已作废');
        }
    }

    private function note(int $started, string $result): void
    {
        SlowQuery::note(
            $this->entry,
            $this->driverName,
            $this->queryString,
            (hrtime(true) - $started) / 1_000_000,
            $result,
        );
        if ($this->observe && $this->observer instanceof SqlObserverInterface) {
            $this->observer->record(SqlEventFactory::create(
                $this->connectionName,
                $this->queryString,
                $started,
                $result === 'ok' ? SqlOutcome::Success : SqlOutcome::Error,
                $this->scope ?? new RequestScope(),
            ));
        }
    }
}
