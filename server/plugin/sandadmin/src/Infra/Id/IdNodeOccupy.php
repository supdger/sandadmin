<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/** 一次节点占用或续租条件写；expectedUntilMs 是条件中的原持久上界，数据库到期点由仓储按最终锁后样本计算。 */
final readonly class IdNodeOccupy
{
    public function __construct(
        public int $nodeId,
        public string $deploymentKey,
        public string $allocationMode,
        public string $ownerId,
        public string $token,
        public ?int $expectedUntilMs,
        public int $newUntilMs,
    ) {
    }
}
