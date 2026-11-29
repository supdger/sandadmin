<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Doctrine\DBAL\Driver\AbstractPostgreSQLDriver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;

/** DBAL PostgreSQL 驱动接缝：connect 不新建物理连接，只返回代理到进程连接账本的对象。 */
final class ProcessPgsqlDriver extends AbstractPostgreSQLDriver
{
    public function __construct(private readonly ProcessDatabase $database)
    {
    }

    /** @param array<string, mixed> $params */
    public function connect(array $params): DriverConnection
    {
        return new ProcessPdoConnection($this->database);
    }
}
