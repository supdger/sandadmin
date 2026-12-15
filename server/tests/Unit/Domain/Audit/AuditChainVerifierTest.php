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
use Sandadmin\Tests\Support\MemoryChainReader;
use Sandadmin\Tests\Support\MemoryCheckpointStore;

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
        $tamperedPayload = str_replace('更新了安全设置', '被篡改的摘要', $first->payloadJson);
        $records[0] = new AuditChainRecord(
            $first->sequence,
            $first->previousHash,
            $first->entryHash,
            $tamperedPayload,
            self::displayCopy($tamperedPayload),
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
            $first->displayCopy,
        );

        $this->expectException(AuditChainViolationException::class);
        (new AuditChainVerifier())->verifyRecords($records, $head);
    }

    public function testTamperedDisplayCopyIsDetectedEvenWhenPayloadHashStillMatches(): void
    {
        [$records, $head] = self::chain(1);
        $first = $records[0];
        $copy = $first->displayCopy;
        $copy['summary'] = '展示副本被篡改';
        $records[0] = new AuditChainRecord(
            $first->sequence,
            $first->previousHash,
            $first->entryHash,
            $first->payloadJson,
            $copy,
        );

        $this->expectException(AuditChainViolationException::class);
        $this->expectExceptionMessage('副本');
        (new AuditChainVerifier())->verifyRecords($records, $head);
    }

    public function testIpMaskIsRejectedEvenWhenPayloadAndCopyMatch(): void
    {
        [$records] = self::chain(1);
        $first = $records[0];
        $payload = json_decode($first->payloadJson, true);
        if (!is_array($payload)) {
            self::fail('测试 payload 必须是 JSON 对象');
        }
        $payload['ip'] = '127.0.0.1/32';
        $payloadJson = AuditCanonicalJson::encode($payload);
        $hash = (new AuditChainHasher())->hashPayload($payloadJson, AuditChainHasher::GENESIS_HASH, 1);
        $records[0] = new AuditChainRecord(1, AuditChainHasher::GENESIS_HASH, $hash, $payloadJson, self::displayCopy($payloadJson));

        $this->expectException(AuditChainViolationException::class);
        $this->expectExceptionMessage('副本');
        (new AuditChainVerifier())->verifyRecords($records, new AuditChainHead('org:1', 1, $hash));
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

    public function testCursorVerificationUsesFixedHighWatermarkAndSavesCheckpoint(): void
    {
        [$records] = self::chain(3);
        $highWaterHead = new AuditChainHead('org:1', 2, $records[1]->entryHash);
        $reader = new MemoryChainReader(array_slice($records, 0, 2), $highWaterHead);
        $checkpoints = new MemoryCheckpointStore();

        $verified = (new AuditChainVerifier())->verify($reader, 'org:1', $checkpoints, 1);

        self::assertSame(2, $verified->sequence);
        $checkpoint = $checkpoints->checkpoint('org:1');
        self::assertNotNull($checkpoint);
        self::assertSame(2, $checkpoint->sequence);
        self::assertSame($records[1]->entryHash, $checkpoint->hash);
    }

    public function testEventsAboveHeadAreRejectedInSameSnapshot(): void
    {
        [$records] = self::chain(3);
        $rolledBackHead = new AuditChainHead('org:1', 2, $records[1]->entryHash);
        $reader = new MemoryChainReader($records, $rolledBackHead);

        $this->expectException(AuditChainViolationException::class);
        $this->expectExceptionMessage('高于当前链头');
        (new AuditChainVerifier())->verify($reader, 'org:1', new MemoryCheckpointStore(), 1);
    }

    public function testHeadBelowTrustedCheckpointIsRejected(): void
    {
        [$records, $head] = self::chain(3);
        $checkpoints = new MemoryCheckpointStore();
        $verifier = new AuditChainVerifier();
        $verifier->verify(new MemoryChainReader($records, $head), 'org:1', $checkpoints, 2);

        $rolledBackHead = new AuditChainHead('org:1', 2, $records[1]->entryHash);

        $this->expectException(AuditChainViolationException::class);
        $this->expectExceptionMessage('可信检查点');
        $verifier->verify(new MemoryChainReader($records, $rolledBackHead), 'org:1', $checkpoints, 2);
    }

    public function testTrustedCheckpointRejectsSameLengthChainReplacement(): void
    {
        [$records, $head] = self::chain(3);
        $checkpoints = new MemoryCheckpointStore();
        $verifier = new AuditChainVerifier();
        $verifier->verify(new MemoryChainReader($records, $head), 'org:1', $checkpoints, 2);
        [$replacementRecords, $replacementHead] = self::chain(3, 100);

        $this->expectException(AuditChainViolationException::class);
        $this->expectExceptionMessage('检查点位置');
        $verifier->verify(new MemoryChainReader($replacementRecords, $replacementHead), 'org:1', $checkpoints, 2);
    }

    /** @return array{0: list<AuditChainRecord>, 1: AuditChainHead} */
    private static function chain(int $count, int $idOffset = 0): array
    {
        $hasher = new AuditChainHasher();
        $records = [];
        $previous = AuditChainHasher::GENESIS_HASH;
        for ($index = 1; $index <= $count; $index++) {
            $event = AuditFixture::event((string) (100000000000000000 + $idOffset + $index));
            $payload = AuditCanonicalJson::encode($event->canonicalPayload());
            $hash = $hasher->hashPayload($payload, $previous, $index);
            $records[] = new AuditChainRecord($index, $previous, $hash, $payload, self::displayCopy($payload));
            $previous = $hash;
        }

        return [$records, new AuditChainHead('org:1', $count, $previous)];
    }

    /** @return array<string, mixed> */
    private static function displayCopy(string $payloadJson): array
    {
        $payload = json_decode($payloadJson, true);
        if (!is_array($payload)) {
            self::fail('测试 payload 必须是 JSON 对象');
        }
        unset($payload['schema']);
        $copy = [];
        foreach ($payload as $key => $value) {
            if (!is_string($key)) {
                self::fail('测试 payload 键必须是字符串');
            }
            $copy[$key] = $value;
        }

        return $copy;
    }
}
