<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use PDOException;
use PDOStatement;

/** PDO 直连预编译语句的慢查询计时壳；SQL 原文与参数只用于进程内执行，不写入事件。 */
final class SlowQueryPdoStatement extends PDOStatement
{
    private string $entry = 'pdo_prepared_execute';

    protected function __construct(
        private readonly string $driverName,
    ) {
    }

    public function useEntry(string $entry): void
    {
        $this->entry = $entry;
    }

    /** @param array<string, scalar|null>|null $params */
    public function execute(?array $params = null): bool
    {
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
