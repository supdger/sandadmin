<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Observation;

/** SQL 指纹只输出哈希：先做字面量归一化，避免同一语句因绑定值或字面量不同产生无界标签。 */
final class SqlFingerprint
{
    public static function fingerprint(string $sql): string
    {
        $normalized = preg_replace("~'(?:''|\\\\.|[^'])*'~", '?', $sql);
        if (!is_string($normalized)) {
            $normalized = $sql;
        }
        $normalized = preg_replace('/\b\d+(?:\.\d+)?\b/', '?', $normalized);
        if (!is_string($normalized)) {
            $normalized = $sql;
        }
        $normalized = preg_replace('/\s+/', ' ', trim($normalized));
        if (!is_string($normalized)) {
            $normalized = $sql;
        }

        return substr(hash('sha256', strtolower($normalized)), 0, 24);
    }

    public static function operation(string $sql): string
    {
        if (preg_match('/^\s*([A-Za-z]+)/', $sql, $match) !== 1) {
            return 'unknown';
        }

        return strtolower($match[1]);
    }
}
