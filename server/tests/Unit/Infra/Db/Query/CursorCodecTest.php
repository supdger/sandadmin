<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db\Query;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\Query\CursorCodec;
use Sandadmin\Infra\Db\Query\CursorPosition;
use Sandadmin\Infra\Db\Query\CursorScope;

/** 游标编码：伪造、过期、跨用户/筛选/页大小复用都必须拒绝。 */
final class CursorCodecTest extends TestCase
{
    private const KEY = '12345678901234567890123456789012';

    private function codec(int $now = 1000): CursorCodec
    {
        return new CursorCodec(self::KEY, static fn (): int => $now);
    }

    private function position(): CursorPosition
    {
        return new CursorPosition(new \DateTimeImmutable('2026-01-02T03:04:05+00:00'), 1, '9007199254740993');
    }

    private function scope(int $userId = 7, bool $unread = false, int $limit = 20): CursorScope
    {
        return new CursorScope('notifications.index', $userId, 3, $unread, $limit);
    }

    public function testRoundTripPreservesLargeIdAndScope(): void
    {
        $codec = $this->codec();
        $cursor = $codec->encode($this->position(), $this->scope());
        $decoded = $codec->decode($cursor, $this->scope());

        self::assertSame('2026-01-02T03:04:05Z', $decoded->eventTimeText());
        self::assertSame(1, $decoded->kindRank);
        self::assertSame('9007199254740993', $decoded->numericId);
    }

    public function testRejectsTamperedCursor(): void
    {
        $codec = $this->codec();
        $cursor = $codec->encode($this->position(), $this->scope());
        $tampered = substr_replace($cursor, $cursor[0] === 'A' ? 'B' : 'A', 0, 1);

        $this->expectException(\InvalidArgumentException::class);
        $codec->decode($tampered, $this->scope());
    }

    public function testRejectsDifferentSubjectFilterOrLimit(): void
    {
        $codec = $this->codec();
        $cursor = $codec->encode($this->position(), $this->scope());
        foreach ([$this->scope(8), $this->scope(7, true), $this->scope(7, false, 10)] as $scope) {
            try {
                $codec->decode($cursor, $scope);
                self::fail('跨范围游标不应通过');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testRejectsExpiredCursor(): void
    {
        $issued = $this->codec(1000);
        $cursor = $issued->encode($this->position(), $this->scope());
        $later = $this->codec(1000 + CursorCodec::TTL_SECONDS);

        $this->expectException(\InvalidArgumentException::class);
        $later->decode($cursor, $this->scope());
    }

    public function testRejectsTooLongCursorBeforeDecode(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->codec()->decode(str_repeat('a', CursorCodec::MAX_LENGTH + 1), $this->scope());
    }
}
