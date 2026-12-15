<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/**
 * 一条已落盘审计链记录。payloadJson 必须是写入时的 canonical JSON 原文；
 * displayCopy 是查询/展示副本列按 canonical payload 口径规范化后的值，
 * 校验器用它检出“只改副本列、不改 payload”的静默篡改。
 */
final readonly class AuditChainRecord
{
    /** @param array<string, mixed> $displayCopy */
    public function __construct(
        public int $sequence,
        public string $previousHash,
        public string $entryHash,
        public string $payloadJson,
        public array $displayCopy,
    ) {
        if ($this->sequence < 1) {
            throw new \InvalidArgumentException('链序号必须从 1 开始');
        }
        AuditChainHasher::normalizeHash($this->previousHash);
        AuditChainHasher::normalizeHash($this->entryHash);
        AuditText::requirePresent($this->payloadJson, '审计 payload', 1024 * 1024);
        AuditCanonicalJson::assertEncodable($this->displayCopy);
    }
}
