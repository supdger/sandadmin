<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Domain\Audit;

use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Audit\AuditChainHasher;
use Sandadmin\Domain\Audit\AuditChainHead;
use Sandadmin\Domain\Audit\AuditChainRecord;
use Sandadmin\Domain\Audit\AuditChainVerifier;
use Sandadmin\Domain\Audit\AuditChainViolationException;
use Sandadmin\Domain\Audit\AuditCanonicalJson;
use Sandadmin\Tests\Support\AuditFixture;

final class AuditChainVerifierTest extends TestCase
{
    public function testValidChainPasses(): void
    {
        [$records, $head] = self::chain(3);

        (new AuditChainVerifier())->verifyRecords($records, $head);
        self::assertSame(3, $head->sequence);
    }

    public function testCanonicalHashMatchesPinnedVector(): void
    {
        $event = AuditFixture::event('100000000000000001');
        $payload = AuditCanonicalJson::encode($event->canonicalPayload());

        self::assertSame(
            '{"action":"update_setting","actor":{"id":"7","name":"操作人甲","type":"user"},"changes":{"log_retention":{"after":365,"before":183}},"error_code":null,"event_time":"2026-12-07T12:00:00.000000Z","id":"100000000000000001","ip":"127.0.0.1","kind":"high_risk_operation","metadata":[],"org_id":1,"resource":{"id":"security","label":"安全设置","type":"setting"},"schema":1,"succeeded":true,"summary":"更新了安全设置","trace_id":"trace-fixture-1"}',
            $payload,
        );
        self::assertSame(
            'a079d81760eb08b7e58438593d0506fb9d77ec3148de631aab2c00781dfefb9b',
            (new AuditChainHasher())->hashPayload($payload, AuditChainHasher::GENESIS_HASH, 1),
        );
    }

    public function testTamperedPayloadIsDetected(): void
    {
        [$records, $head] = self::chain(2);
        $first = $records[0];
        $records[0] = new AuditChainRecord(
            $first->sequence,
            $first->previousHash,
            $first->entryHash,
            str_replace('更新了安全设置', '被篡改的摘要', $first->payloadJson),
        );

        $this->expectException(AuditChainViolationException::class);
        (new AuditChainVerifier())->verifyRecords($records, $head);
    }

    public function testTamperedHashIsDetected(): void
    {
        [$records, $head] = self::chain(2);
        $first = $records[0];
        $records[0] = new AuditChainRecord(
            $first->sequence,
            $first->previousHash,
            str_repeat('a', 64),
            $first->payloadJson,
        );

        $this->expectException(AuditChainViolationException::class);
        (new AuditChainVerifier())->verifyRecords($records, $head);
    }

    public function testMiddleTruncationIsDetected(): void
    {
        [$records, $head] = self::chain(3);
        unset($records[1]);
        $records = array_values($records);

        $this->expectException(AuditChainViolationException::class);
        $this->expectExceptionMessage('截断');
        (new AuditChainVerifier())->verifyRecords($records, $head);
    }

    public function testTailTruncationIsDetectedByChainHead(): void
    {
        [$records, $head] = self::chain(3);
        array_pop($records);

        $this->expectException(AuditChainViolationException::class);
        $this->expectExceptionMessage('尾部截断');
        (new AuditChainVerifier())->verifyRecords($records, $head);
    }

    public function testForeignChainHeadIsDetected(): void
    {
        [$records, $head] = self::chain(1);
        unset($head);
        $foreign = new AuditChainHead('org:1', 1, AuditChainHasher::GENESIS_HASH);

        $this->expectException(AuditChainViolationException::class);
        (new AuditChainVerifier())->verifyRecords($records, $foreign);
    }

    /** @return array{0: list<AuditChainRecord>, 1: AuditChainHead} */
    private static function chain(int $count): array
    {
        $hasher = new AuditChainHasher();
        $records = [];
        $previous = AuditChainHasher::GENESIS_HASH;
        for ($index = 1; $index <= $count; $index++) {
            $event = AuditFixture::event((string) (100000000000000000 + $index));
            $payload = AuditCanonicalJson::encode($event->canonicalPayload());
            $hash = $hasher->hashPayload($payload, $previous, $index);
            $records[] = new AuditChainRecord($index, $previous, $hash, $payload);
            $previous = $hash;
        }

        return [$records, new AuditChainHead('org:1', $count, $previous)];
    }
}
