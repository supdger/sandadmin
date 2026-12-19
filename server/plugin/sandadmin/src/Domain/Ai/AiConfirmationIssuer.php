<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

use Sandadmin\Task\Clock;

/** 高危工具显式确认令牌：HMAC 绑定组织、操作人、工具与规范化参数摘要，且一次性核销。 */
final readonly class AiConfirmationIssuer
{
    private const VERSION = 'v1';

    public function __construct(
        private string $secret,
        private AiConfirmationStore $store,
        private Clock $clock,
        private int $ttlSeconds = 300,
    ) {
        if (strlen($secret) < 32) {
            throw new \InvalidArgumentException('AI 确认令牌密钥至少 32 字节');
        }
        if ($ttlSeconds < 30 || $ttlSeconds > 3600) {
            throw new \InvalidArgumentException('AI 确认令牌有效期必须在 30 秒到 1 小时之间');
        }
    }

    /** @param array<string, mixed> $arguments */
    public function issue(AiToolContext $context, string $tool, array $arguments): string
    {
        $now = $this->clock->now()->getTimestamp();
        $nonce = bin2hex(random_bytes(16));
        $payload = [
            'org' => $context->orgId,
            'actor' => $context->actorId,
            'tool' => $tool,
            'digest' => AiDigest::ofArguments($arguments),
            'nonce' => $nonce,
            'exp' => $now + $this->ttlSeconds,
        ];
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new \RuntimeException('AI 确认令牌载荷无法编码');
        }
        $encoded = $this->encode($json);
        $signature = hash_hmac('sha256', $encoded, $this->secret, true);
        $this->store->put(hash('sha256', $nonce), (int) $payload['exp']);

        return self::VERSION . '.' . $encoded . '.' . $this->encode($signature);
    }

    /** @param array<string, mixed> $arguments */
    public function consume(AiToolContext $context, string $tool, array $arguments, string $token): bool
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3 || $parts[0] !== self::VERSION) {
            return false;
        }
        $encoded = $parts[1];
        $signature = $this->decode($parts[2]);
        if ($signature === null || !hash_equals(hash_hmac('sha256', $encoded, $this->secret, true), $signature)) {
            return false;
        }
        $raw = $this->decode($encoded);
        if ($raw === null) {
            return false;
        }
        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            return false;
        }
        $now = $this->clock->now()->getTimestamp();
        try {
            $digest = AiDigest::ofArguments($arguments);
        } catch (\InvalidArgumentException) {
            return false;
        }
        $matches = ($payload['org'] ?? null) === $context->orgId
            && ($payload['actor'] ?? null) === $context->actorId
            && ($payload['tool'] ?? null) === $tool
            && ($payload['digest'] ?? null) === $digest
            && is_int($payload['exp'] ?? null)
            && (int) $payload['exp'] >= $now
            && is_string($payload['nonce'] ?? null)
            && preg_match('/^[0-9a-f]{32}$/', (string) $payload['nonce']) === 1;
        if (!$matches) {
            return false;
        }

        return $this->store->consume(hash('sha256', (string) $payload['nonce']), $now);
    }

    private function encode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private function decode(string $encoded): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/', $encoded) !== 1) {
            return null;
        }
        $padding = strlen($encoded) % 4;
        if ($padding > 0) {
            $encoded .= str_repeat('=', 4 - $padding);
        }
        $raw = base64_decode(strtr($encoded, '-_', '+/'), true);

        return is_string($raw) ? $raw : null;
    }
}
