<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use PDOException;
use PDOStatement;

/** PDO 直连预编译语句的慢查询计时壳；SQL 原文与参数只用于进程内执行，不写入事件。 */
final class SlowPdoStatement extends PDOStatement
{
    private string $entry = 'pdo_prepared_execute';

    private readonly ?int $preparedGeneration;

    protected function __construct(
        private readonly string $driverName,
        private readonly ?DatabaseSessionGeneration $generationSource = null,
    ) {
        $this->preparedGeneration = $generationSource?->generation();
    }

    public function useEntry(string $entry): void
    {
        $this->entry = $entry;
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
    }
}
