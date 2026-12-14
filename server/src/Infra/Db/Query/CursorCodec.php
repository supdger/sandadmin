<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Query;

/** 版本化、带 HMAC 的游标编码；密钥只经构造注入，不写日志。 */
final readonly class CursorCodec
{
    public const MAX_LENGTH = 1024;
    public const TTL_SECONDS = 900;
    private const VERSION = 1;

    private \Closure $clock;

    /** @param callable(): int|null $clock Unix 秒，测试可注入固定时钟 */
    public function __construct(
        private string $secret,
        ?callable $clock = null,
    ) {
        if (strlen($secret) !== 32) {
            throw new \InvalidArgumentException('cursor HMAC key must be 32 bytes');
        }
        $this->clock = $clock === null ? static fn (): int => time() : \Closure::fromCallable($clock);
    }

    public static function fromBase64(string $encoded, ?callable $clock = null): self
    {
        $decoded = base64_decode($encoded, true);
        if (!is_string($decoded)) {
            throw new \InvalidArgumentException('cursor HMAC key must be base64');
        }

        return new self($decoded, $clock);
    }

    public function encode(CursorPosition $position, CursorScope $scope): string
    {
        $payload = json_encode([
            'v' => self::VERSION,
            'exp' => ($this->clock)() + self::TTL_SECONDS,
            'scope' => $scope->digest(),
            'cutoff_time' => $scope->cutoffTimeText(),
            'event_time' => $position->eventTimeText(),
            'kind_rank' => $position->kindRank,
            'numeric_id' => $position->numericId,
        ], JSON_UNESCAPED_SLASHES);
        if (!is_string($payload)) {
            throw new \RuntimeException('cursor encoding failed');
        }
        $body = self::base64Url($payload);
        $signature = self::base64Url(hash_hmac('sha256', $body, $this->secret, true));

        return $body . '.' . $signature;
    }

    public function decode(string $cursor, CursorScope $scope): CursorPosition
    {
        if ($cursor === '' || strlen($cursor) > self::MAX_LENGTH) {
            throw new \InvalidArgumentException('invalid cursor format');
        }
        $parts = explode('.', $cursor);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw new \InvalidArgumentException('invalid cursor format');
        }
        [$body, $signature] = $parts;
        $expected = self::base64Url(hash_hmac('sha256', $body, $this->secret, true));
        if (!hash_equals($expected, $signature)) {
            throw new \InvalidArgumentException('invalid cursor signature');
        }
        $payloadText = base64_decode(strtr($body, '-_', '+/'), true);
        if (!is_string($payloadText)) {
            throw new \InvalidArgumentException('invalid cursor format');
        }
        $payload = json_decode($payloadText, true);
        if (!is_array($payload)) {
            throw new \InvalidArgumentException('invalid cursor format');
        }
        if ($scope->cutoffTime instanceof \DateTimeImmutable
            && is_string($payload['cutoff_time'] ?? null)
            && $scope->cutoffTimeText() !== $payload['cutoff_time']
        ) {
            throw new \InvalidArgumentException('cursor cutoff cannot be used for the current query');
        }
        if (($payload['v'] ?? null) !== self::VERSION
            || !is_int($payload['exp'] ?? null)
            || $payload['exp'] <= ($this->clock)()
            || !is_string($payload['cutoff_time'] ?? null)
            || ($payload['scope'] ?? null) !== $scope->digest((string) $payload['cutoff_time'])
            || !is_string($payload['event_time'] ?? null)
            || !is_int($payload['kind_rank'] ?? null)
            || !is_string($payload['numeric_id'] ?? null)
        ) {
            throw new \InvalidArgumentException('cursor is expired or cannot be used for the current query');
        }
        try {
            $eventTime = new \DateTimeImmutable($payload['event_time']);
            $cutoffTime = new \DateTimeImmutable($payload['cutoff_time']);
        } catch (\Exception $exception) {
            throw new \InvalidArgumentException('invalid cursor time', 0, $exception);
        }

        return new CursorPosition($eventTime, $payload['kind_rank'], $payload['numeric_id'], $cutoffTime);
    }

    private static function base64Url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
