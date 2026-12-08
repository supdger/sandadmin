<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/**
 * 一次性恢复码：16 个无歧义字符（约 80 位熵），页面只显示一次；
 * 库里只存归一化后的 SHA-256 摘要，核销必须走原子更新。
 */
final class RecoveryCode
{
    public const COUNT = 10;
    public const RAW_LENGTH = 16;

    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private function __construct()
    {
    }

    /** @return list<string> 形如 XXXX-XXXX-XXXX-XXXX 的明文清单，只允许响应返回一次 */
    public static function generateBatch(): array
    {
        $codes = [];
        while (count($codes) < self::COUNT) {
            $raw = '';
            for ($index = 0; $index < self::RAW_LENGTH; $index++) {
                $raw .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            $codes[$raw] = implode('-', str_split($raw, 4));
        }

        return array_values($codes);
    }

    /** 用户输入允许小写、空白与连字符；摘要前统一成大写紧凑形。 */
    public static function normalize(string $code): ?string
    {
        $normalized = strtoupper((string) preg_replace('/[\s-]+/', '', trim($code)));
        if (preg_match('/^[A-Z2-9]{16}$/', $normalized) !== 1 || strpbrk($normalized, 'IO01') !== false) {
            return null;
        }

        return $normalized;
    }

    public static function digest(string $code): ?string
    {
        $normalized = self::normalize($code);

        return $normalized === null ? null : hash('sha256', $normalized);
    }

    /**
     * @param list<string> $codes
     * @return list<string>
     */
    public static function digests(array $codes): array
    {
        $digests = [];
        foreach ($codes as $code) {
            $digest = self::digest($code);
            if ($digest === null) {
                throw new \InvalidArgumentException('恢复码形状非法');
            }
            $digests[] = $digest;
        }
        if (count($digests) !== count(array_unique($digests))) {
            throw new \InvalidArgumentException('恢复码摘要重复');
        }

        return $digests;
    }
}
