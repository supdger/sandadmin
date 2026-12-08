<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/** 可信检查点读写端口；实现应使用独立于链头账本的存储或授权边界。 */
interface AuditChainCheckpointStoreInterface
{
    public function checkpoint(string $chainKey): ?AuditChainCheckpoint;

    /** 保存校验完成后的新位置；并发保存时只允许单调前进。 */
    public function saveCheckpoint(AuditChainCheckpoint $checkpoint): void;
}
