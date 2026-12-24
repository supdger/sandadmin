<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Bootstrap;

use Psr\Container\ContainerInterface;
use Sandadmin\Application\Plugin\PluginExecutionCatalog;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use support\Container;
use Webman\Bootstrap;

/** 启动期冻结宿主数据库执行装配并校验执行面完整性；缺失或预绑证据一律拒启。 */
final class ExecutionAssemblyGuard implements Bootstrap
{
    public static function start(mixed $worker): void
    {
        $container = Container::instance();
        if (!$container instanceof ContainerInterface) {
            throw new \RuntimeException('宿主容器实例类型非法');
        }
        $registry = $container->get(ConnectionRegistry::class);
        if (!$registry instanceof ConnectionRegistry) {
            throw new \RuntimeException('连接注册表容器实例类型非法');
        }
        self::freezeAndVerify($registry);
    }

    public static function freezeAndVerify(ConnectionRegistry $registry): void
    {
        $registry->freezeHostExecutionAssembly();
        if (!$registry->hasPluginScope()) {
            throw new \RuntimeException('宿主插件执行域未在启动期完成冻结');
        }
        if (!$registry->executionCatalog() instanceof PluginExecutionCatalog) {
            throw new \RuntimeException('宿主插件执行登记表未在启动期完成冻结');
        }
    }
}
