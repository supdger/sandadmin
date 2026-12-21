<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

final class SlowQuery
{
    public const THRESHOLD_MS = 1000;

    public static function note(string $entry, string $driver, string $sql, float $elapsedMs, string $result = 'ok'): void
    {
        if ($elapsedMs < self::THRESHOLD_MS) {
            return;
        }
        $event = self::event($entry, $driver, $sql, $elapsedMs, $result);
        $encoded = json_encode($event, JSON_UNESCAPED_SLASHES);
        if (is_string($encoded)) {
            error_log($encoded);
        }
    }

    /**
     * 指标事件只带结构指纹散列；SQL 原文、参数、DSN、主体和凭据不出现在字段里。
     *
     * @return array{event: string, entry: string, driver: string, elapsed_ms: int, result: string, fingerprint: string}
     */
    public static function event(string $entry, string $driver, string $sql, float $elapsedMs, string $result = 'ok'): array
    {
        return [
            'event' => 'db_slow_query',
            'entry' => $entry,
            'driver' => $driver,
            'elapsed_ms' => (int)round($elapsedMs),
            'result' => $result,
            'fingerprint' => hash('sha256', self::normalizeSql($sql)),
        ];
    }

    private static function normalizeSql(string $sql): string
    {
        $normalized = preg_replace("/'(?:''|\\\\'|[^'])*'/", '?', $sql) ?? $sql;
        $normalized = preg_replace('/"(?:""|\\\\"|[^"])*"/', '?', $normalized) ?? $normalized;
        $normalized = preg_replace('/\b\d+(?:\.\d+)?\b/', '?', $normalized) ?? $normalized;
        $normalized = preg_replace('/\s+/', ' ', $normalized) ?? $normalized;

        return strtolower(trim($normalized));
    }
}
