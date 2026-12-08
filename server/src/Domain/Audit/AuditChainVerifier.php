<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/**
 * 链式完整性校验器。records 必须是从创世开始的完整链；校验会检出
 * payload 或哈希被改、链中间缺行、尾部截断未同步链头、链头被换到别的分叉。
 */
final readonly class AuditChainVerifier
{
    public function __construct(private AuditChainHasher $hasher = new AuditChainHasher())
    {
    }

    public function verify(AuditChainReaderInterface $reader, string $chainKey): void
    {
        $this->verifyRecords($reader->chainRecords($chainKey), $reader->chainHead($chainKey));
    }

    /** @param list<AuditChainRecord> $records */
    public function verifyRecords(array $records, AuditChainHead $head): void
    {
        usort($records, static fn (AuditChainRecord $left, AuditChainRecord $right): int => $left->sequence <=> $right->sequence);
        $expectedSequence = 1;
        $previousHash = AuditChainHasher::GENESIS_HASH;
        foreach ($records as $record) {
            if ($record->sequence !== $expectedSequence) {
                throw new AuditChainViolationException('审计链序号不连续，存在截断或缺行');
            }
            if ($record->previousHash !== $previousHash) {
                throw new AuditChainViolationException('审计链前序哈希断裂');
            }
            $this->assertCanonicalPayload($record->payloadJson);
            $expectedHash = $this->hasher->hashPayload($record->payloadJson, $previousHash, $record->sequence);
            if (!hash_equals($expectedHash, $record->entryHash)) {
                throw new AuditChainViolationException('审计记录哈希不匹配，存在篡改');
            }
            $previousHash = $record->entryHash;
            $expectedSequence++;
        }
        if ($head->sequence !== $expectedSequence - 1) {
            throw new AuditChainViolationException('审计链头序号与记录数不一致，存在尾部截断');
        }
        if (!hash_equals($head->hash, $previousHash)) {
            throw new AuditChainViolationException('审计链头哈希与末条记录不一致');
        }
    }

    private function assertCanonicalPayload(string $payloadJson): void
    {
        $payload = json_decode($payloadJson, true);
        if (!is_array($payload)) {
            throw new AuditChainViolationException('审计 payload 不是 JSON 对象');
        }
        if (!hash_equals(AuditCanonicalJson::encode($payload), $payloadJson)) {
            throw new AuditChainViolationException('审计 payload 不是 canonical JSON');
        }
    }
}
