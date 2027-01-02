<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Doctrine\DBAL\Connection;

/** 按命名连接新建独立物理会话；禁止复用 executor 的共享会话。 */
interface MigrationConnectionFactory
{
    public function connect(string $connectionName): Connection;
}
