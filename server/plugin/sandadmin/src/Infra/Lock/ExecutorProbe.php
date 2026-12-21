<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

/**
 * 旧执行器失联探测证据快照。
 * 接管判定严禁仅凭心跳过期，必须联合核验旧会话、进程、迁移锁与发布记录四项信号；
 * 任一信号为 null 表示未能核实，判定器按 fail-closed 转人工恢复。
 */
final class ExecutorProbe
{
    public function __construct(
        public readonly string $ownerId,
        public readonly int $fenceToken,
        public readonly bool $leaseExpired,
        public readonly int $heartbeatAgeMs,
        public readonly ?bool $processAlive,
        public readonly ?bool $sessionActive,
        public readonly ?bool $migrationHeld,
        public readonly ?bool $releaseInFlight,
    ) {
        if ($ownerId === '') {
            throw new \InvalidArgumentException('ownerId 不能为空');
        }
        if ($fenceToken <= 0) {
            throw new \InvalidArgumentException('fenceToken 必须为正整数');
        }
        if ($heartbeatAgeMs < 0) {
            throw new \InvalidArgumentException('heartbeatAgeMs 不能为负数');
        }
    }
}
