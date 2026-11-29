<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Doctrine\DBAL\Driver\AbstractPostgreSQLDriver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;

/** DBAL PostgreSQL 驱动接缝：connect 不新建第二条物理连接，只确保进程连接存在并返回它的代理。 */
final class ProcessPgsqlDriver extends AbstractPostgreSQLDriver
{
    public function __construct(private readonly ProcessDatabase $database)
    {
    }

    /** @param array<string, mixed> $params */
    public function connect(array $params): DriverConnection
    {
        // DBAL 在开始事务前调用驱动 connect；在这里完成物理建连/重建，
        // 避免连接失败先把 DBAL 自己的事务嵌套计数推高。
        $this->database->pdo();

        return new ProcessPdoConnection($this->database);
    }
}
