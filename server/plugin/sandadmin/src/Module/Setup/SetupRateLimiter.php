<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Setup;

/**
 * 安装向导写接口专用 IP 限流器：安装前数据库与 Redis 尚未就绪，
 * 使用 runtime 目录下的 0600 锁文件执行固定窗口计数，防止未认证 SSRF 与爆破探测。
 */
final class SetupRateLimiter
{
    public const DEFAULT_LIMIT = 10;
    public const DEFAULT_WINDOW_SECONDS = 60;

    public function __construct(
        private readonly string $stateFile,
        private readonly int $limit = self::DEFAULT_LIMIT,
        private readonly int $windowSeconds = self::DEFAULT_WINDOW_SECONDS,
    ) {
    }

    public static function forServerRoot(string $serverRoot, int $limit = self::DEFAULT_LIMIT, int $windowSeconds = self::DEFAULT_WINDOW_SECONDS): self
    {
        return new self(rtrim($serverRoot, '/\\') . '/runtime/setup-ratelimit.json', $limit, $windowSeconds);
    }

    /**
     * 记录一次请求并返回是否放行及重试等待秒数。
     *
     * @return array{allowed: bool, retry_after: int}
     */
    public function consume(string $ip, ?int $now = null): array
    {
        $current = $now ?? time();
        $bucket = trim($ip) !== '' ? trim($ip) : 'unknown';
        $directory = dirname($this->stateFile);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            return ['allowed' => false, 'retry_after' => $this->windowSeconds];
        }

        $oldUmask = umask(0077);
        try {
            $handle = @fopen($this->stateFile, 'c+');
        } finally {
            umask($oldUmask);
        }
        if ($handle === false) {
            return ['allowed' => false, 'retry_after' => $this->windowSeconds];
        }
        @chmod($this->stateFile, 0600);

        try {
            if (!flock($handle, LOCK_EX)) {
                return ['allowed' => false, 'retry_after' => $this->windowSeconds];
            }
            $raw = stream_get_contents($handle);
            $decoded = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : [];
            $records = is_array($decoded) ? $decoded : [];

            $cleaned = [];
            foreach ($records as $key => $entry) {
                if (!is_string($key) || !is_array($entry)) {
                    continue;
                }
                $resetAt = is_int($entry['reset_at'] ?? null) ? $entry['reset_at'] : 0;
                $count = is_int($entry['count'] ?? null) ? $entry['count'] : 0;
                if ($resetAt > $current && $count > 0) {
                    $cleaned[$key] = ['count' => $count, 'reset_at' => $resetAt];
                }
            }

            $entry = $cleaned[$bucket] ?? ['count' => 0, 'reset_at' => $current + $this->windowSeconds];
            if ($entry['count'] >= $this->limit) {
                return ['allowed' => false, 'retry_after' => max(1, $entry['reset_at'] - $current)];
            }

            $entry['count']++;
            $cleaned[$bucket] = $entry;

            rewind($handle);
            ftruncate($handle, 0);
            $encoded = json_encode($cleaned, JSON_UNESCAPED_SLASHES);
            if (is_string($encoded)) {
                fwrite($handle, $encoded);
                fflush($handle);
            }

            return ['allowed' => true, 'retry_after' => 0];
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
