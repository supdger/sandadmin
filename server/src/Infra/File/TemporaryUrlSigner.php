<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\File;

use Sandadmin\Domain\File\ObjectKey;

/**
 * 本机存储临时下载链接签名。签名绑定对象键与过期秒级时间戳，
 * HMAC-SHA256 常数时间比较；密钥不进入 URL、日志或异常消息。
 */
final readonly class TemporaryUrlSigner
{
    private const SIGNATURE_BYTES = 32;

    public function __construct(private string $secret)
    {
        if (strlen($this->secret) < 32) {
            throw new \InvalidArgumentException('临时下载签名密钥至少 32 字节');
        }
    }

    /** @return array{expires: int, signature: string} */
    public function sign(ObjectKey $key, \DateTimeImmutable $expiresAt): array
    {
        $expires = $expiresAt->getTimestamp();

        return [
            'expires' => $expires,
            'signature' => $this->signature($key->value, $expires),
        ];
    }

    public function verify(string $keyValue, int $expires, string $signature, \DateTimeImmutable $now): bool
    {
        if ($expires <= $now->getTimestamp()) {
            return false;
        }
        if (preg_match('/\A[A-Za-z0-9_-]{43}\z/', $signature) !== 1) {
            return false;
        }

        return hash_equals($this->signature($keyValue, $expires), $signature);
    }

    public function signQuery(ObjectKey $key, \DateTimeImmutable $expiresAt): string
    {
        $proof = $this->sign($key, $expiresAt);

        return 'key=' . rawurlencode($key->value)
            . '&expires=' . $proof['expires']
            . '&signature=' . $proof['signature'];
    }

    private function signature(string $keyValue, int $expires): string
    {
        $digest = hash_hmac('sha256', "v1\n" . $keyValue . "\n" . $expires, $this->secret, true);
        if (strlen($digest) !== self::SIGNATURE_BYTES) {
            throw new \RuntimeException('临时下载签名计算失败');
        }

        return rtrim(strtr(base64_encode($digest), '+/', '-_'), '=');
    }
}
