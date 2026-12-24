<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\Mcp\Contract;

/** 字段保护偏序：数值越小，保护越强。 */
enum FieldProtection: string
{
    case SecretNever = 'secret_never';
    case InternalOnly = 'internal_only';
    case Masked = 'masked';
    case AggregateOnly = 'aggregate_only';
    case Readable = 'readable';

    public function rank(): int
    {
        return match ($this) {
            self::SecretNever => 0,
            self::InternalOnly => 1,
            self::Masked => 2,
            self::AggregateOnly => 3,
            self::Readable => 4,
        };
    }

    public static function default(): self
    {
        return self::InternalOnly;
    }

    public function isAtMost(self $ceiling): bool
    {
        return $this->rank() <= $ceiling->rank();
    }

    public function exposesOutsideInternalMcp(): bool
    {
        return $this->rank() >= self::Masked->rank();
    }
}
