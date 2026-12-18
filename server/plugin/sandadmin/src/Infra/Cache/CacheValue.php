<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Cache;

/**
 * 缓存载荷：UTF-8 JSON 文本或显式空值占位。禁止 PHP 序列化对象；
 * 空值占位与 miss 是两种状态，穿透防护靠占位短 TTL 而不是重复回源。
 */
final class CacheValue
{
    public const PAYLOAD_MAX_BYTES = 32768;

    private function __construct(
        private readonly ?string $payload,
        private readonly bool $negative,
    ) {
    }

    public static function payload(string $payload): self
    {
        if (strlen($payload) > self::PAYLOAD_MAX_BYTES) {
            throw new \InvalidArgumentException('缓存载荷超过 32768 字节上限');
        }
        json_decode($payload, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \InvalidArgumentException('缓存载荷必须是合法 JSON：' . json_last_error_msg());
        }

        return new self($payload, false);
    }

    /** 显式空值占位：穿透防护的短 TTL 空缓存，与「无数据可缓存」区分。 */
    public static function negative(): self
    {
        return new self(null, true);
    }

    public function isNegative(): bool
    {
        return $this->negative;
    }

    /** 非占位载荷原文；占位返回 null。 */
    public function raw(): ?string
    {
        return $this->payload;
    }
}
