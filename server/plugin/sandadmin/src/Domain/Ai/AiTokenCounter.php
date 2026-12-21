<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/**
 * 确定性 Token 估算器：非 ASCII 字符计 1 Token，ASCII 每 4 字符计 1 Token。
 * 它不是某个供应商的分词器；用途是超预算前的一致性收口，计量计费仍以供应商返回为准。
 */
final readonly class AiTokenCounter
{
    public const MESSAGE_OVERHEAD = 4;

    private const ASCII_UNITS_PER_TOKEN = 4;

    public function count(string $text): int
    {
        return (int) ceil($this->units($text) / self::ASCII_UNITS_PER_TOKEN);
    }

    public function messageCost(AiMessage $message): int
    {
        return $this->count($message->content) + self::MESSAGE_OVERHEAD;
    }

    /** 从尾部保留不超过 maxTokens 的内容；同一输入与预算恒得同一输出。 */
    public function clipTail(string $text, int $maxTokens): string
    {
        if ($maxTokens < 1) {
            return '';
        }
        $limit = $maxTokens * self::ASCII_UNITS_PER_TOKEN;
        $chars = mb_str_split($text, 1, 'UTF-8');
        $used = 0;
        $kept = [];
        for ($index = count($chars) - 1; $index >= 0; $index--) {
            $char = $chars[$index];
            $cost = $this->charUnits($char);
            if ($used + $cost > $limit) {
                break;
            }
            $used += $cost;
            $kept[] = $char;
        }

        return implode('', array_reverse($kept));
    }

    private function units(string $text): int
    {
        $units = 0;
        foreach (mb_str_split($text, 1, 'UTF-8') as $char) {
            $units += $this->charUnits($char);
        }

        return $units;
    }

    private function charUnits(string $char): int
    {
        return strlen($char) === 1 ? 1 : self::ASCII_UNITS_PER_TOKEN;
    }
}
