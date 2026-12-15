<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/** 审计链头账本；与事件批次同事务更新，用来检出尾部截断。 */
final readonly class AuditChainHead
{
    public function __construct(
        public string $chainKey,
        public int $sequence,
        public string $hash,
    ) {
        AuditText::requirePresent($this->chainKey, '审计链键', 64);
        if ($this->sequence < 0) {
            throw new \InvalidArgumentException('链头序号不能为负数');
        }
        AuditChainHasher::normalizeHash($this->hash);
        if ($this->sequence === 0 && $this->hash !== AuditChainHasher::GENESIS_HASH) {
            throw new \InvalidArgumentException('空链链头必须是创世哈希');
        }
    }

    public static function genesis(string $chainKey): self
    {
        return new self($chainKey, 0, AuditChainHasher::GENESIS_HASH);
    }
}
