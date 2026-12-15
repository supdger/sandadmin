<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db\Query;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\Query\CursorCodec;
use Sandadmin\Infra\Db\Query\CursorPosition;
use Sandadmin\Infra\Db\Query\CursorScope;

/** 游标编码：伪造、过期、跨主体/范围/版本复用都必须拒绝。 */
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

    private function scope(
        int $userId = 7,
        ?int $deptId = 3,
        bool $unread = false,
        int $limit = 20,
        string $operation = 'notifications.index',
        string $cutoff = '2026-01-02T04:00:00+00:00',
    ): CursorScope {
        return new CursorScope($operation, $userId, $deptId, $unread, $limit, new \DateTimeImmutable($cutoff));
    }

    public function testPreservesBigintTieBreak(): void
    {
        $codec = $this->codec();
        $cursor = $codec->encode($this->position(), $this->scope());
        $decoded = $codec->decode($cursor, $this->scope());

        self::assertSame('2026-01-02T03:04:05Z', $decoded->eventTimeText());
        self::assertSame(1, $decoded->kindRank);
        self::assertSame('9007199254740993', $decoded->numericId, '大于 2^53 的编号必须按字符串无损往返');
        self::assertSame('2026-01-02T04:00:00Z', $decoded->cutoffTime?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z'));
    }

    public function testRejectsTamperedExpiredAndWrongScopeCursor(): void
    {
        $codec = $this->codec();
        $cursor = $codec->encode($this->position(), $this->scope());
        $tampered = substr_replace($cursor, $cursor[0] === 'A' ? 'B' : 'A', 0, 1);
        $this->assertInvalid($tampered, $this->scope(), $codec);

        $wrongScopes = [
            $this->scope(8),
            $this->scope(7, 4),
            $this->scope(7, 3, true),
            $this->scope(7, 3, false, 10),
            $this->scope(7, 3, false, 20, 'notifications.other'),
            $this->scope(7, 3, false, 20, 'notifications.index', '2026-01-02T04:00:01+00:00'),
        ];
        foreach ($wrongScopes as $scope) {
            $this->assertInvalid($cursor, $scope, $codec);
        }

        $expired = $this->codec(1000 + CursorCodec::TTL_SECONDS);
        $this->assertInvalid($cursor, $this->scope(), $expired);
        $this->assertInvalid($this->reencodeWithVersion($cursor, 2), $this->scope(), $codec);
    }

    public function testRejectsTooLongCursorBeforeDecode(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->codec()->decode(str_repeat('a', CursorCodec::MAX_LENGTH + 1), $this->scope());
    }

    private function assertInvalid(string $cursor, CursorScope $scope, CursorCodec $codec): void
    {
        try {
            $codec->decode($cursor, $scope);
            self::fail('伪造、过期或跨范围游标不应通过');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    /** 用同一密钥重签旧版本负载：签名有效但版本复用仍必须拒绝。 */
    private function reencodeWithVersion(string $cursor, int $version): string
    {
        [$body] = explode('.', $cursor, 2);
        $payloadText = base64_decode(strtr($body, '-_', '+/'), true);
        self::assertIsString($payloadText);
        $payload = json_decode($payloadText, true);
        self::assertIsArray($payload);
        $payload['v'] = $version;
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES);
        self::assertIsString($encoded);
        $nextBody = self::base64Url($encoded);

        return $nextBody . '.' . self::base64Url(hash_hmac('sha256', $nextBody, self::KEY, true));
    }

    private static function base64Url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
