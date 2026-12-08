<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Cache;

/**
 * 缓存查询结果：hit/negative_hit/miss/unavailable/limited 五态。
 * unavailable 映射 503 DEPENDENCY_UNAVAILABLE，limited 映射 429 RATE_LIMITED；
 * 故障期间的 miss 绝不意味着可以回源——是否允许访问源由状态机决定。
 */
final class CacheLookup
{
    public const HIT = 'hit';
    public const NEGATIVE_HIT = 'negative_hit';
    public const MISS = 'miss';
    public const UNAVAILABLE = 'unavailable';
    public const LIMITED = 'limited';

    private function __construct(
        private readonly string $status,
        private readonly ?CacheValue $value,
        private readonly ?string $layer,
    ) {
    }

    public static function hit(CacheValue $value, string $layer): self
    {
        return new self(self::HIT, $value, $layer);
    }

    public static function negativeHit(string $layer): self
    {
        return new self(self::NEGATIVE_HIT, CacheValue::negative(), $layer);
    }

    public static function miss(): self
    {
        return new self(self::MISS, null, null);
    }

    public static function unavailable(): self
    {
        return new self(self::UNAVAILABLE, null, null);
    }

    public static function limited(): self
    {
        return new self(self::LIMITED, null, null);
    }

    public function status(): string
    {
        return $this->status;
    }

    public function isHit(): bool
    {
        return $this->status === self::HIT || $this->status === self::NEGATIVE_HIT;
    }

    public function value(): ?CacheValue
    {
        return $this->value;
    }

    /** 命中来源层：redis/database；未命中为 null。 */
    public function layer(): ?string
    {
        return $this->layer;
    }
}
