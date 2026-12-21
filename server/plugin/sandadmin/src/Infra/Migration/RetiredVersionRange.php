<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

/**
 * 经宿主审定的退役迁移编号区间（P0-09）：
 * 仅允许宿主声明历史冻结区间（例如 0015–0040），普通插件严禁声明退役区间绕过连续性检查。
 */
final readonly class RetiredVersionRange
{
    public const HOST_AI_SPLIT_FROM = 15;
    public const HOST_AI_SPLIT_TO = 40;

    public function __construct(
        public int $from,
        public int $to,
        public string $reason = '',
    ) {
        if ($this->from < 1 || $this->to < $this->from || $this->to > 9999) {
            throw new \InvalidArgumentException(
                "退役编号区间非法：{$this->from}-{$this->to}"
            );
        }
    }

    public static function hostAiSplit(): self
    {
        return new self(
            self::HOST_AI_SPLIT_FROM,
            self::HOST_AI_SPLIT_TO,
            'SandAI 迁出宿主核心后的冻结历史编号区间（0015–0040）',
        );
    }

    public function contains(int $versionNumber): bool
    {
        return $versionNumber >= $this->from && $versionNumber <= $this->to;
    }

    public function containsVersion(string $version): bool
    {
        if (preg_match('/^\d{4}$/', $version) !== 1) {
            return false;
        }

        return $this->contains((int) $version);
    }

    public function label(): string
    {
        return str_pad((string) $this->from, 4, '0', STR_PAD_LEFT)
            . '–'
            . str_pad((string) $this->to, 4, '0', STR_PAD_LEFT);
    }
}
