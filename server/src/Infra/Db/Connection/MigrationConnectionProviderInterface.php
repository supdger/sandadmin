<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

use Doctrine\DBAL\Connection;

/**
 * CLI 迁移专用连接入口（B2 草案）：只有迁移 CLI 的装配可以持有本接口。
 * 迁移连接使用独立凭据与生命周期，不复用 HTTP/任务执行单元的物理会话；
 * 名称必须显式来自 --connection，未知或未声明迁移目标的名称直接失败。
 */
interface MigrationConnectionProviderInterface
{
    public function forMigration(string $name): Connection;
}
