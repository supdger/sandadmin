<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/**
 * 单机非生产部署的进程内租约命令。它不访问网络或数据库，只在未显式配置
 * fixed/lease、非生产且声明单实例时由启动守卫装配；生产语义仍固定 fail-closed。
 */
final class StandaloneNodeCommand extends IdNodeCommand
{
    public function __construct()
    {
    }

    public function acquire(int $nodeId): LeaseWindow
    {
        $wall = (int) floor(microtime(true) * 1000);
        // 单机许可没有外部租约截止；锚点与挂载时钟同用墙钟，避免 Linux 挂起后
        // 单调钟不计休眠时间而把本机 worker 永久熔断。
        $mono = $wall;
        $target = new IdNodeTarget('mysql', 'standalone', 'local', 'local', '127.0.0.1', 1);

        return new LeaseWindow(
            $nodeId,
            bin2hex(random_bytes(16)),
            random_bytes(32),
            1,
            max(SnowflakeGenerator::EPOCH_MS, $wall),
            SnowflakeGenerator::LIMIT_MS - 1,
            PHP_INT_MAX,
            PHP_INT_MAX,
            'standalone',
            $target,
            $wall,
            $mono,
        );
    }

    public function acquireAvailable(): ?LeaseWindow
    {
        throw new SnowflakeConfigException('standalone id generator uses the fixed process slot only');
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
        throw new SnowflakeConfigException('standalone id generator must never enter production admission');
    }
}
