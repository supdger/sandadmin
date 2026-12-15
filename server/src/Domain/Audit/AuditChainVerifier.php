<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/**
 * 链式完整性校验器。先读取链头作为固定高水位，再按游标重放到该水位；
 * 校验覆盖 payload、哈希链与查询/展示副本列。可信检查点独立保存，
 * 用来检出整链替换、链头回退或检查点位置被改写后的伪造续链。
 */
final readonly class AuditChainVerifier
{
    public function __construct(private AuditChainHasher $hasher = new AuditChainHasher())
    {
    }

    public function verify(
        AuditChainReaderInterface $reader,
        string $chainKey,
        AuditCheckpointStoreInterface $checkpointStore,
        int $cursorBatchSize = 500,
    ): AuditChainHead {
        if ($cursorBatchSize < 1 || $cursorBatchSize > 1000) {
            throw new \InvalidArgumentException('审计链游标批量必须是 1-1000 的整数');
        }
        $checkpoint = $checkpointStore->checkpoint($chainKey);
        if ($reader instanceof AuditConsistentReaderInterface) {
            /** @var AuditChainHead $consistentHead */
            $consistentHead = $reader->consistentRead(
                fn (): AuditChainHead => $this->verifySnapshot($reader, $chainKey, $checkpoint, $cursorBatchSize),
            );
        } else {
            $consistentHead = $this->verifySnapshot($reader, $chainKey, $checkpoint, $cursorBatchSize);
        }
        if ($consistentHead->sequence > 0) {
            $checkpointStore->saveCheckpoint(new AuditChainCheckpoint($chainKey, $consistentHead->sequence, $consistentHead->hash));
        }

        return $consistentHead;
    }

    private function verifySnapshot(
        AuditChainReaderInterface $reader,
        string $chainKey,
        ?AuditChainCheckpoint $checkpoint,
        int $cursorBatchSize,
    ): AuditChainHead {
        $head = $reader->chainHead($chainKey);
        if ($checkpoint instanceof AuditChainCheckpoint && $checkpoint->sequence > $head->sequence) {
            throw new AuditChainViolationException('审计链头低于可信检查点，存在回滚或尾部截断');
        }

        $expectedSequence = 1;
        $previousHash = AuditChainHasher::GENESIS_HASH;
        $checkpointMatched = $checkpoint === null;
        while ($expectedSequence <= $head->sequence) {
            $throughSequence = min($head->sequence, $expectedSequence + $cursorBatchSize - 1);
            $records = $reader->chainRecords($chainKey, $expectedSequence - 1, $throughSequence, $cursorBatchSize);
            if ($records === []) {
                throw new AuditChainViolationException('审计链序号不连续，存在截断或缺行');
            }
            foreach ($records as $record) {
                if ($record->sequence > $head->sequence) {
                    throw new AuditChainViolationException('审计链读取越过固定高水位，快照口径被破坏');
                }
                $this->verifyRecord($record, $expectedSequence, $previousHash);
                if ($checkpoint instanceof AuditChainCheckpoint && $record->sequence === $checkpoint->sequence) {
                    if (!hash_equals($checkpoint->hash, $record->entryHash)) {
                        throw new AuditChainViolationException('审计链在可信检查点位置不一致，存在整链替换');
                    }
                    $checkpointMatched = true;
                }
                $previousHash = $record->entryHash;
                $expectedSequence++;
                if ($expectedSequence > $head->sequence) {
                    break;
                }
            }
        }
        if ($head->sequence !== $expectedSequence - 1) {
            throw new AuditChainViolationException('审计链头序号与记录数不一致，存在尾部截断');
        }
        if (!hash_equals($head->hash, $previousHash)) {
            throw new AuditChainViolationException('审计链头哈希与末条记录不一致');
        }
        if (!$checkpointMatched) {
            throw new AuditChainViolationException('审计链缺少可信检查点位置，存在截断或替换');
        }
        if ($reader->chainRecords($chainKey, $head->sequence, null, 1) !== []) {
            throw new AuditChainViolationException('审计链存在高于当前链头序号的事件，链头可能异常回退');
        }
        return $head;
    }

    /** @param list<AuditChainRecord> $records 小批量或测试用完整记录；生产校验走 verify() 游标路径 */
    public function verifyRecords(array $records, AuditChainHead $head): void
    {
        usort($records, static fn (AuditChainRecord $left, AuditChainRecord $right): int => $left->sequence <=> $right->sequence);
        $expectedSequence = 1;
        $previousHash = AuditChainHasher::GENESIS_HASH;
        foreach ($records as $record) {
            $this->verifyRecord($record, $expectedSequence, $previousHash);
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

    private function verifyRecord(AuditChainRecord $record, int $expectedSequence, string $previousHash): void
    {
        if ($record->sequence !== $expectedSequence) {
            throw new AuditChainViolationException('审计链序号不连续，存在截断或缺行');
        }
        if ($record->previousHash !== $previousHash) {
            throw new AuditChainViolationException('审计链前序哈希断裂');
        }
        $payload = $this->assertCanonicalPayload($record->payloadJson);
        $expectedHash = $this->hasher->hashPayload($record->payloadJson, $previousHash, $record->sequence);
        if (!hash_equals($expectedHash, $record->entryHash)) {
            throw new AuditChainViolationException('审计记录哈希不匹配，存在篡改');
        }
        $this->assertDisplayCopyMatches($payload, $record->displayCopy);
    }

    /** @return array<string, mixed> */
    private function assertCanonicalPayload(string $payloadJson): array
    {
        $payload = json_decode($payloadJson, true);
        if (!is_array($payload)) {
            throw new AuditChainViolationException('审计 payload 不是 JSON 对象');
        }
        $object = [];
        foreach ($payload as $key => $value) {
            if (!is_string($key)) {
                throw new AuditChainViolationException('审计 payload 不是 JSON 对象');
            }
            $object[$key] = $value;
        }
        if (!hash_equals(AuditCanonicalJson::encode($object), $payloadJson)) {
            throw new AuditChainViolationException('审计 payload 不是 canonical JSON');
        }

        return $object;
    }

    /**
     * 查询/展示列是 payload 的冗余副本；任一副本被单独改掉都必须检出。
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $displayCopy
     */
    private function assertDisplayCopyMatches(array $payload, array $displayCopy): void
    {
        $payloadCopy = $payload;
        unset($payloadCopy['schema']);
        if (!array_key_exists('ip', $payloadCopy) || !array_key_exists('ip', $displayCopy)) {
            throw new AuditChainViolationException('审计查询副本与 payload 不一致，存在副本列篡改');
        }
        if (!$this->sameIp($payloadCopy['ip'], $displayCopy['ip'])) {
            throw new AuditChainViolationException('审计查询副本与 payload 不一致，存在副本列篡改');
        }
        unset($payloadCopy['ip'], $displayCopy['ip']);
        if (!hash_equals(AuditCanonicalJson::encode($payloadCopy), AuditCanonicalJson::encode($displayCopy))) {
            throw new AuditChainViolationException('审计查询副本与 payload 不一致，存在副本列篡改');
        }
    }

    /** PostgreSQL inet 会把合法 IPv6 压成规范缩写；同一地址按二进制语义比较，掩码文本不接受。 */
    private function sameIp(mixed $payloadIp, mixed $copyIp): bool
    {
        if ($payloadIp === null || $copyIp === null) {
            return $payloadIp === $copyIp;
        }
        if (!is_string($payloadIp) || !is_string($copyIp) || str_contains($payloadIp, '/') || str_contains($copyIp, '/')) {
            return false;
        }
        if ($payloadIp === $copyIp) {
            return true;
        }
        $payloadBytes = inet_pton($payloadIp);
        $copyBytes = inet_pton($copyIp);

        return is_string($payloadBytes) && is_string($copyBytes) && hash_equals($payloadBytes, $copyBytes);
    }
}
