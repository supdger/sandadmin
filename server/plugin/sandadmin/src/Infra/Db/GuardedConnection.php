<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Closure;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\DriverManager;
use Sandadmin\Infra\Observability\MetricsRegistry;

/**
 * 进程连接专用的 DBAL 包装：所有 transactional() 写事务统一经过事务护栏。
 *
 * @phpstan-import-type Params from DriverManager
 */
final class GuardedConnection extends Connection
{
    private readonly TransactionGuard $transactionGuard;

    /**
     * @phpstan-param Params $params
     */
    public function __construct(
        array $params,
        Driver $driver,
        ?Configuration $config = null,
        ?ProcessDatabase $database = null,
        ?MetricsRegistry $metrics = null,
    ) {
        parent::__construct($params, $driver, $config);
        if (!$database instanceof ProcessDatabase) {
            throw new \InvalidArgumentException('事务护栏必须绑定进程物理连接账本');
        }
        $this->transactionGuard = new TransactionGuard(
            TransactionGuard::DEFAULT_WARN_SECONDS,
            $metrics,
            null,
            static function () use ($database): void {
                $database->isolateAfterCleanupFailure();
            },
        );
    }

    /**
     * @template T
     * @param Closure(Connection): T $func
     * @return T
     */
    public function transactional(Closure $func): mixed
    {
        return $this->transactionGuard->run($this, $func);
    }
}
