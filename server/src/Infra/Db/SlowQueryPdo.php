<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use PDO;
use PDOStatement;

/** 旧 PDO 直连入口的慢查询计时壳；连接行为仍由 DatabaseTransport 统一建立。 */
final class SlowQueryPdo extends PDO
{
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
    ) {
        parent::__construct($dsn, $username, $password, $options);
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [SlowPdoStatement::class, [$this->driverName, $this->generation]]);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $started = hrtime(true);
        try {
            $result = $fetchMode === null
                ? parent::query($query)
                : parent::query($query, $fetchMode, ...$fetchModeArgs);
            SlowQuery::note('pdo_query', $this->driverName, $query, (hrtime(true) - $started) / 1_000_000, $result === false ? 'error' : 'ok');

            return $result;
        } catch (\PDOException $exception) {
            SlowQuery::note('pdo_query', $this->driverName, $query, (hrtime(true) - $started) / 1_000_000, 'error');

            throw $exception;
        }
    }

    public function exec(string $statement): int|false
    {
        $started = hrtime(true);
        try {
            $result = parent::exec($statement);
            SlowQuery::note('pdo_exec', $this->driverName, $statement, (hrtime(true) - $started) / 1_000_000, $result === false ? 'error' : 'ok');

            return $result;
        } catch (\PDOException $exception) {
            SlowQuery::note('pdo_exec', $this->driverName, $statement, (hrtime(true) - $started) / 1_000_000, 'error');

            throw $exception;
        }
    }
}
