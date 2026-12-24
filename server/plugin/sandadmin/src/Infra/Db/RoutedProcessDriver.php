<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\API\ExceptionConverter;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\ServerVersionProvider;
use Sandadmin\Infra\Db\Observation\ObservingConnection;
use Sandadmin\Infra\Db\Observation\SqlObserverInterface;
use Sandadmin\Infra\Log\RequestScope;

/** 主从路由连接的 DBAL 驱动接缝：按连接参数绑定的进程物理账本返回代理连接。 */
final class RoutedProcessDriver implements Driver
{
    public function __construct(
        private readonly Driver $platformDriver,
        private readonly ?SqlObserverInterface $observer = null,
    ) {
    }

    /** @param array<string, mixed> $params */
    public function connect(
        #[\SensitiveParameter]
        array $params,
    ): DriverConnection {
        $database = $params['process_database'] ?? null;
        if (!$database instanceof ProcessDatabase) {
            throw new \InvalidArgumentException('主从路由连接缺少进程物理连接账本');
        }
        $database->pdo();
        $connection = new ProcessPdoConnection($database);
        $connectionName = $params['connection_name'] ?? null;
        if ($this->observer instanceof SqlObserverInterface && is_string($connectionName) && $connectionName !== '') {
            return new ObservingConnection($connection, $this->observer, $connectionName, new RequestScope());
        }

        return $connection;
    }

    public function getDatabasePlatform(ServerVersionProvider $versionProvider): AbstractPlatform
    {
        return $this->platformDriver->getDatabasePlatform($versionProvider);
    }

    public function getExceptionConverter(): ExceptionConverter
    {
        return $this->platformDriver->getExceptionConverter();
    }
}
