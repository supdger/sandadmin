<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/**
 * 内置数据库检索引擎的文本处理：归一化、切片、检索词与打分。不依赖分词扩展，
 * 中文按相邻两字切词、拉丁字母数字按整词切，结果跨进程确定，便于双库一致。
 */
final readonly class AiKnowledgeText
{
    public const CHUNK_CHARS = 800;
    public const CHUNK_OVERLAP = 120;
    public const MAX_TERMS = 12;

    public static function normalize(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');
        $text = preg_replace('/[\x00-\x1F\x7F\s\x{3000}]+/u', ' ', $text) ?? $text;

        return trim($text);
    }

    /**
     * 先按空行分段，段落合并到接近 CHUNK_CHARS；超长段落按窗口滑动切开并保留重叠，
     * 让跨窗口的条文仍能被同一个检索词命中。
     *
     * @return list<string>
     */
    public static function chunk(string $content, int $maxChars = self::CHUNK_CHARS, int $overlap = self::CHUNK_OVERLAP): array
    {
        if ($maxChars < 50 || $overlap < 0 || $overlap >= $maxChars) {
            throw new \InvalidArgumentException('知识库切片参数非法');
        }
        $content = str_replace(["\r\n", "\r"], "\n", $content);
        $paragraphs = preg_split('/\n\s*\n/u', $content) ?: [$content];
        $chunks = [];
        $buffer = '';
        foreach ($paragraphs as $paragraph) {
            $paragraph = trim($paragraph);
            if ($paragraph === '') {
                continue;
            }
            if (mb_strlen($paragraph) > $maxChars) {
                if ($buffer !== '') {
                    $chunks[] = $buffer;
                    $buffer = '';
                }
                $length = mb_strlen($paragraph);
                for ($start = 0; $start < $length; $start += $maxChars - $overlap) {
                    $chunks[] = mb_substr($paragraph, $start, $maxChars);
                    if ($start + $maxChars >= $length) {
                        break;
                    }
                }
                continue;
            }
            $candidate = $buffer === '' ? $paragraph : $buffer . "\n\n" . $paragraph;
            if (mb_strlen($candidate) > $maxChars) {
                $chunks[] = $buffer;
                $buffer = $paragraph;
                continue;
            }
            $buffer = $candidate;
        }
        if ($buffer !== '') {
            $chunks[] = $buffer;
        }

        return $chunks;
    }

    /** @return list<string> 去重后的检索词，最长的优先，最多 MAX_TERMS 个 */
    public static function terms(string $query): array
    {
        $normalized = self::normalize($query);
        preg_match_all('/[\p{Han}]+|[\p{L}\p{N}]+/u', $normalized, $matches);
        $terms = [];
        foreach ($matches[0] as $token) {
            if (preg_match('/^\p{Han}+$/u', $token) === 1) {
                $length = mb_strlen($token);
                if ($length === 1) {
                    $terms[] = $token;
                    continue;
                }
                if ($length <= 4) {
                    $terms[] = $token;
                }
                for ($i = 0; $i < $length - 1; $i++) {
                    $terms[] = mb_substr($token, $i, 2);
                }
                continue;
            }
            if (mb_strlen($token) >= 2) {
                $terms[] = $token;
            }
        }
        $terms = array_values(array_unique($terms));
        usort($terms, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a) ?: strcmp($a, $b));

        return array_slice($terms, 0, self::MAX_TERMS);
    }

    /**
     * 词频按对数压缩、长词加权、标题命中额外加分；未命中任何词返回 0。
     *
     * @param list<string> $terms
     */
    public static function score(string $searchText, string $title, array $terms): float
    {
        if ($terms === []) {
            return 0.0;
        }
        $titleText = self::normalize($title);
        $score = 0.0;
        $matched = 0;
        foreach ($terms as $term) {
            $count = substr_count($searchText, $term);
            $weight = min(4, mb_strlen($term)) / 2;
            if ($count > 0) {
                $matched++;
                $score += $weight * (1 + log($count));
            }
            if ($titleText !== '' && str_contains($titleText, $term)) {
                $score += $weight;
            }
        }
        if ($matched === 0) {
            return 0.0;
        }

        return $score * ($matched / count($terms));
    }

    /** @param list<string> $terms */
    public static function snippet(string $content, array $terms, int $maxChars = 240): string
    {
        $flat = trim(preg_replace('/\s+/u', ' ', $content) ?? $content);
        $length = mb_strlen($flat);
        if ($length <= $maxChars) {
            return $flat;
        }
        $lower = mb_strtolower($flat, 'UTF-8');
        $position = 0;
        foreach ($terms as $term) {
            $found = mb_strpos($lower, $term);
            if ($found !== false) {
                $position = $found;
                break;
            }
        }
        $start = max(0, min($position - intdiv($maxChars, 4), $length - $maxChars));
        $snippet = mb_substr($flat, $start, $maxChars);

        return ($start > 0 ? '…' : '') . $snippet . ($start + $maxChars < $length ? '…' : '');
    }

    /** 与 AiTokenCounter 同一口径的切片 Token 估算，只用于预算展示。 */
    public static function tokenCount(string $text): int
    {
        return (new AiTokenCounter())->count($text);
    }
}
