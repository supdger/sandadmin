<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

use Doctrine\DBAL\Connection;

/** 运行期命名连接注册表：调用方只按逻辑名称、归属与用途取连接，未登记即失败。 */
interface ConnectionRegistryInterface
{
    public function host(string $name = 'default', ConnectionUsage $usage = ConnectionUsage::RuntimeWrite): Connection;

    public function forPlugin(
        PluginConnectionIdentity $plugin,
        string $name,
        ConnectionUsage $usage = ConnectionUsage::RuntimeWrite,
    ): Connection;
}
