<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/**
 * 单机开发构建的进程内租约命令。它不访问网络或数据库，只在源码开发构建、
 * 非生产且声明单实例时由启动守卫装配；生产发布包整文件剔除。
 */
final class DevNodeCommand extends IdNodeCommand
{
    public function __construct()
    {
    }

    public function acquire(int $nodeId): LeaseWindow
    {
        $wall = (int) floor(microtime(true) * 1000);
        // 本机开发许可没有外部租约截止；锚点与挂载时钟同用墙钟，避免 Linux 挂起后
        // 单调钟不计休眠时间而把开发 worker 永久熔断。
        $mono = $wall;
        $target = new IdNodeTarget('mysql', 'local-dev', 'local', 'local', '127.0.0.1', 1);

        return new LeaseWindow(
            $nodeId,
            bin2hex(random_bytes(16)),
            random_bytes(32),
            1,
            max(SnowflakeGenerator::EPOCH_MS, $wall),
            SnowflakeGenerator::LIMIT_MS - 1,
            PHP_INT_MAX,
            PHP_INT_MAX,
            'local-dev',
            $target,
            $wall,
            $mono,
        );
    }

    public function acquireAvailable(): ?LeaseWindow
    {
        throw new SnowflakeConfigException('local dev id generator uses the fixed process slot only');
    }

    public function renew(LeaseWindow $window): LeaseWindow
    {
        return $window;
    }

    public function release(LeaseWindow $window): void
    {
    }

    public function assertProductionAdmission(): void
    {
        throw new SnowflakeConfigException('local dev id generator must never enter production admission');
    }
}
