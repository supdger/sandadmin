<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

use Doctrine\DBAL\Connection;

/** CLI 迁移专用连接入口：迁移会话不复用 HTTP/任务执行单元的物理连接。 */
interface MigrationConnectionProviderInterface
{
    public function forMigration(string $name): Connection;
}
