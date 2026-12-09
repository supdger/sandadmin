<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Runtime;

/**
 * 单机上跨 worker 代际保留的主动回收账本。worker 内存指标随进程退出消失，
 * 这个文件只记 reason 到次数的整数映射，不记请求、租户、用户或输入内容。
 */
final class WorkerRecycleHistory
{
    public function __construct(private readonly string $file)
    {
    }

    public static function runtimeDefault(): ?self
    {
        if (!function_exists('runtime_path')) {
            return null;
        }
        $dir = runtime_path() . '/metrics';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return null;
        }

        return new self($dir . '/worker-recycle.json');
    }

    public function note(string $reason): void
    {
        $this->assertReason($reason);
        $handle = @fopen($this->file, 'c+');
        if (!is_resource($handle)) {
            throw new \RuntimeException('worker recycle ledger open failed');
        }
        $locked = false;
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new \RuntimeException('worker recycle ledger lock failed');
            }
            $locked = true;
            $totals = $this->readTotals($handle);
            $totals[$reason] = ($totals[$reason] ?? 0) + 1;
            ksort($totals);
            $encoded = json_encode($totals, JSON_UNESCAPED_SLASHES);
            if (!is_string($encoded)) {
                throw new \RuntimeException('worker recycle ledger encode failed');
            }
            rewind($handle);
            if (!ftruncate($handle, 0)) {
                throw new \RuntimeException('worker recycle ledger truncate failed');
            }
            $written = fwrite($handle, $encoded);
            if ($written !== strlen($encoded)) {
                throw new \RuntimeException('worker recycle ledger write failed');
            }
            if (!fflush($handle)) {
                throw new \RuntimeException('worker recycle ledger flush failed');
            }
        } finally {
            if ($locked) {
                flock($handle, LOCK_UN);
            }
            fclose($handle);
        }
    }

    /** @return array<string, int> */
    public function totals(): array
    {
        $handle = @fopen($this->file, 'rb');
        if (!is_resource($handle)) {
            return [];
        }
        try {
            if (!flock($handle, LOCK_SH)) {
                return [];
            }
            $totals = $this->readTotals($handle);
            flock($handle, LOCK_UN);

            return $totals;
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param resource $handle
     * @return array<string, int>
     */
    private function readTotals(mixed $handle): array
    {
        rewind($handle);
        $raw = stream_get_contents($handle);
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        $totals = [];
        foreach ($decoded as $reason => $count) {
            if (is_string($reason) && preg_match('/^[a-z0-9_]{1,32}$/', $reason) === 1 && is_int($count) && $count > 0) {
                $totals[$reason] = $count;
            }
        }

        return $totals;
    }

    private function assertReason(string $reason): void
    {
        if (preg_match('/^[a-z0-9_]{1,32}$/', $reason) !== 1) {
            throw new \InvalidArgumentException('invalid worker recycle reason');
        }
    }
}
