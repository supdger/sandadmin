<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Runtime;

use Sandadmin\Infra\Observability\MetricsRegistry;
use support\Container;
use Workerman\Worker;

/**
 * 常驻进程软回收：web 组按 max_requests 计数，全部组按内存水位检查，
 * 触发后给本进程发 SIGUSR2——workerman 子进程把它当 graceful reload；
 * SIGUSR1 是非优雅 reload，会绕过应用层 drain。master 监护发现子进程
 * 退出后自动拉起新进程（单进程平滑重启，在途请求限期完成）。
 * 只在 Worker 处于 RUNNING 状态时发信号，测试与 CLI 进程天然不触发。
 */
final class ProcessRecycle
{
    /** 上限未配置时的兜底内存上限：256MiB（3k R11）。 */
    public const FALLBACK_LIMIT_BYTES = 268435456;

    private int $requests = 0;

    private int $totalRequests = 0;

    private bool $recycleRequested = false;

    /** @var \Closure(): bool */
    private readonly \Closure $signalAvailable;

    /** @var \Closure(int, int): bool */
    private readonly \Closure $sendSignal;

    /** @var \Closure(): int */
    private readonly \Closure $memoryReader;

    /**
     * @param null|\Closure(): bool $signalAvailable 信号能力判定替身，测试注入
     * @param null|\Closure(int, int): bool $sendSignal 信号发送替身：入参 pid 与信号编号
     * @param null|\Closure(): int $memoryReader 内存占用字节读取器，测试注入
     */
    public function __construct(
        private readonly int $maxRequests,
        private readonly int $memoryWatermarkBytes,
        private readonly ?MetricsRegistry $metrics = null,
        private readonly ?WorkerRecycleHistory $history = null,
        ?\Closure $signalAvailable = null,
        ?\Closure $sendSignal = null,
        ?\Closure $memoryReader = null,
    ) {
        if ($maxRequests < 0 || $memoryWatermarkBytes < 0) {
            throw new \InvalidArgumentException('回收阈值为 0（不启用）或正数');
        }
        $this->signalAvailable = $signalAvailable ?? static fn (): bool => self::canSignal();
        $this->sendSignal = $sendSignal ?? static function (int $pid, int $signal): bool {
            return posix_kill($pid, $signal);
        };
        $this->memoryReader = $memoryReader ?? static fn (): int => max(
            memory_get_usage(true),
            \Sandadmin\Infra\Observability\WorkerMonitor::readProcessRssBytes(),
        );
    }

    /**
     * 从运行配置装配：max_requests 取 web 进程组 profile；
     * 水位优先 runtime.memory_watermark_bytes（0 显式关闭），
     * 缺省取进程内存上限的 80%，上限取 stream 各 profile
     * memory_limit_bytes 最大值，全部未配置时按 256MiB 兜底。
     */
    public static function fromConfig(): self
    {
        $explicit = self::read('runtime.memory_watermark_bytes');
        $watermark = is_int($explicit) && $explicit >= 0
            ? $explicit
            : self::deriveWatermark();

        return new self(
            maxRequests: self::nonNegativeInt(self::read('stream.profiles.web.max_requests'), 0),
            memoryWatermarkBytes: $watermark,
            metrics: self::sharedMetrics(),
            history: WorkerRecycleHistory::runtimeDefault(),
        );
    }

    /** 每处理完一个请求调用一次；到上限即回收。 */
    public function noteRequest(): void
    {
        $this->totalRequests++;
        if ($this->maxRequests <= 0) {
            return;
        }
        if (++$this->requests >= $this->maxRequests) {
            $this->requests = 0;
            $this->recycle('max_requests');
        }
    }

    /** 由定时器周期调用；真实内存占用到水位即回收。 */
    public function checkMemory(): void
    {
        if ($this->memoryWatermarkBytes <= 0) {
            return;
        }
        $usage = max(0, ($this->memoryReader)());
        $pid = function_exists('posix_getpid') ? posix_getpid() : 0;
        $this->metrics?->setGauge('sandadmin_worker_memory_bytes', ['worker_pid' => (string) $pid], (float) $usage);
        if ($usage >= $this->memoryWatermarkBytes) {
            $this->recycle('memory_watermark');
        }
    }

    public function requestsHandled(): int
    {
        return $this->totalRequests;
    }

    public function memoryWatermarkBytes(): int
    {
        return $this->memoryWatermarkBytes;
    }

    public function maxRequests(): int
    {
        return $this->maxRequests;
    }

    public function isRecycleRequested(): bool
    {
        return $this->recycleRequested;
    }

    private static function deriveWatermark(): int
    {
        $cap = 0;
        $profiles = self::read('stream.profiles', []);
        if (is_array($profiles)) {
            foreach ($profiles as $profile) {
                if (is_array($profile)) {
                    $limit = $profile['memory_limit_bytes'] ?? 0;
                    if (is_int($limit) && $limit > $cap) {
                        $cap = $limit;
                    }
                }
            }
        }
        if ($cap <= 0) {
            $cap = self::FALLBACK_LIMIT_BYTES;
        }

        return intdiv($cap * 4, 5);
    }

    private static function sharedMetrics(): ?MetricsRegistry
    {
        if (!class_exists(Container::class)) {
            return null;
        }
        try {
            $candidate = Container::get(MetricsRegistry::class);

            return $candidate instanceof MetricsRegistry ? $candidate : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function read(string $key, mixed $default = null): mixed
    {
        return function_exists('config') ? config($key, $default) : $default;
    }

    private static function nonNegativeInt(mixed $value, int $default): int
    {
        return is_int($value) && $value >= 0 ? $value : $default;
    }

    private function recycle(string $reason): void
    {
        if ($this->recycleRequested || !($this->signalAvailable)()) {
            return;
        }
        $pid = function_exists('posix_getpid') ? posix_getpid() : (int) getmypid();
        try {
            $sent = ($this->sendSignal)($pid, SIGUSR2);
        } catch (\Throwable $error) {
            $this->logEvent('worker_recycle_signal_failed', $reason, ['error' => $error::class]);
            return;
        }
        if (!$sent) {
            $this->logEvent('worker_recycle_signal_failed', $reason);
            return;
        }
        $this->recycleRequested = true;
        try {
            $this->history?->note($reason);
        } catch (\Throwable $error) {
            $this->logEvent('worker_recycle_history_failed', $reason, ['error' => $error::class]);
        }
        $this->metrics?->increment('sandadmin_worker_recycle_total', ['reason' => $reason]);
        $this->logEvent('worker_recycle_triggered', $reason);
    }

    /** @param array<string, string> $extra */
    private function logEvent(string $event, string $reason, array $extra = []): void
    {
        try {
            Worker::log(json_encode([
                'event' => $event,
                'reason' => $reason,
                'pid' => getmypid(),
                'time' => gmdate('c'),
            ] + $extra, JSON_UNESCAPED_SLASHES) ?: $event);
        } catch (\Throwable) {
            // 日志后端异常不能反过来阻断已触发的回收。
        }
    }

    private static function canSignal(): bool
    {
        return PHP_OS_FAMILY !== 'Windows'
            && function_exists('posix_kill')
            && Worker::getStatus() === Worker::STATUS_RUNNING;
    }
}
