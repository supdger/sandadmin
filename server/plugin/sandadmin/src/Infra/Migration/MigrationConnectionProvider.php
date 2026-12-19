<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

use Doctrine\DBAL\Connection;

/**
 * 迁移连接提供者：测试可注入受控实现，生产 CLI 固定使用 DBAL 实现。
 */
interface MigrationConnectionProvider
{
    public function connect(string $dsn): Connection;
}
