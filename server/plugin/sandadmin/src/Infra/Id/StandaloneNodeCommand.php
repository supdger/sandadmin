<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/**
 * 单机最小部署发号命令：不访问外部见证或注册库，仅用于显式配置
 * SAND_IDGEN_ALLOCATION_MODE=standalone、非生产且单实例（SANDADMIN_INSTANCES=1）的
 * 独立发布包最小安装场景。每个 worker 按 SnowflakeNodePlan 分配唯一槽位，
 * 绝不进入生产多节点准入。
 */
final class StandaloneNodeCommand extends IdNodeCommand
{
    public function __construct()
    {
    }

    public function acquire(int $nodeId): LeaseWindow
    {
        $wall = (int) floor(microtime(true) * 1000);
        // 单机最小许可没有外部租约截止；锚点与挂载时钟同用墙钟，避免系统休眠后
        // 单调钟不计休眠时长导致单机 worker 误熔断。
        $mono = $wall;
        $target = new IdNodeTarget('mysql', 'standalone', 'local', 'standalone', '127.0.0.1', 1);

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
        throw new SnowflakeConfigException('单机最小发号模式仅允许按进程槽位分配节点');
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
        throw new SnowflakeConfigException('单机最小发号模式禁止用于生产准入，请配置 fixed/lease 与独立见证');
    }
}
