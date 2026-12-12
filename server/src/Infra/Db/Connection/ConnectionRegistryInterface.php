<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

use Doctrine\DBAL\Connection;

/**
 * 运行期命名连接注册表（B2 草案）：调用方只按逻辑名称与用途取 DBAL 连接。
 * 实现必须在每个 worker 进程内按 registryKey 分别缓存 ProcessDatabase，保留 #139 的
 * 懒连接、探活重建与收尾事务断言；不得把传入配置不同的请求退回单一容器连接。
 * 未知名称、重名、用途未登记、插件跨归属访问都必须抛出明确异常，禁止静默回落默认连接。
 */
interface ConnectionRegistryInterface
{
    /**
     * 取宿主连接；default 是宿主默认别名，不代表驱动名。
     * Migration 用途不得经本入口取得，迁移会话只走 MigrationConnectionProviderInterface。
     */
    public function host(string $name = 'default', ConnectionUsage $usage = ConnectionUsage::RuntimeWrite): Connection;

    /**
     * 取插件连接。实现由启动装配绑定调用方插件身份并核对 $plugin，
     * 插件读取其他插件或宿主专有连接时必须拒绝。
     */
    public function forPlugin(
        string $plugin,
        string $name,
        ConnectionUsage $usage = ConnectionUsage::RuntimeWrite,
    ): Connection;
}
