<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/** 上一次完整校验成功后独立保存的可信链位置；只能单调前进。 */
final readonly class AuditChainCheckpoint
{
    public function __construct(
        public string $chainKey,
        public int $sequence,
        public string $hash,
    ) {
        AuditText::requirePresent($this->chainKey, '审计链键', 64);
        if ($this->sequence < 1) {
            throw new \InvalidArgumentException('可信检查点序号必须从 1 开始');
        }
        AuditChainHasher::normalizeHash($this->hash);
    }
}
