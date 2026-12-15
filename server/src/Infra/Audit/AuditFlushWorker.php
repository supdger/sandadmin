<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Audit;

use Sandadmin\Domain\Audit\AuditEventQueueInterface;
use Sandadmin\Domain\Stream\StreamTicker;
use Sandadmin\Infra\Stream\WorkermanTicker;

/**
 * worker 内审计刷盘器：周期 flush；收到停机信号后在 onWorkerStop 调用栈内
 * 同步排空。Workerman 的退出检查不会因普通 timer 而等待审计队列，因此缓冲清空
 * 必须是 beginShutdown() 返回前的退出条件；数据库持续失败时按周期留下明确故障日志
 * 并继续等，绝不主动返回并假装排空完成。唯一提前结束路径是 Workerman 外部强杀。
 */
final class AuditFlushWorker
{
    private readonly StreamTicker $ticker;

    /** @var null|\Closure(string): void */
    private readonly ?\Closure $logger;

    /** @var null|\Closure(float): void */
    private readonly ?\Closure $sleeper;

    private ?int $timerId = null;

    private bool $stopping = false;

    /**
     * @param float $flushSeconds 周期刷盘间隔
     * @param float $shutdownSweepSeconds 停机排空重试间隔
     * @param float $shutdownReportSeconds 停机未排空时的重复告警间隔
     * @param null|\Closure(string): void $logger 测试注入；缺省写 Workerman 日志
     * @param null|\Closure(float): void $sleeper 测试注入；缺省 usleep
     */
    public function __construct(
        private readonly AuditEventQueueInterface $buffer,
        ?StreamTicker $ticker = null,
        private readonly float $flushSeconds = 1.0,
        private readonly float $shutdownSweepSeconds = 0.1,
        private readonly float $shutdownReportSeconds = 8.0,
        ?\Closure $logger = null,
        ?\Closure $sleeper = null,
    ) {
        if ($flushSeconds <= 0.0 || $shutdownSweepSeconds <= 0.0 || $shutdownReportSeconds <= 0.0) {
            throw new \InvalidArgumentException('审计刷盘间隔必须是正数秒');
        }
        $this->ticker = $ticker ?? new WorkermanTicker();
        $this->logger = $logger;
        $this->sleeper = $sleeper;
    }

    public function onWorkerStart(object $worker): void
    {
        unset($worker);
        if ($this->timerId !== null) {
            return;
        }
        $this->timerId = $this->ticker->every($this->flushSeconds, function (): void {
            $this->flushSafely('timer');
        });
    }

    /** 停机入口可由 onWorkerStop/onWorkerReload 调用；重复进入只走一次状态切换。 */
    public function beginShutdown(): void
    {
        if ($this->stopping) {
            return;
        }
        $this->stopping = true;
        if ($this->timerId !== null) {
            $this->ticker->cancel($this->timerId);
            $this->timerId = null;
        }

        $this->flushSafely('shutdown');
        $nextReportTime = microtime(true) + $this->shutdownReportSeconds;
        while (($pending = $this->readPendingCount()) !== 0) {
            $this->sleep($this->shutdownSweepSeconds);
            $this->flushSafely('shutdown-drain');
            $pending = $this->readPendingCount();
            if ($pending === 0) {
                return;
            }
            if (microtime(true) >= $nextReportTime) {
                // 继续等待是刻意的：主动返回会让 Workerman 把未持久化事件随进程一起带走。
                $this->log('audit shutdown drain still pending=' . self::formatPending($pending));
                $nextReportTime = microtime(true) + $this->shutdownReportSeconds;
            }
        }
    }

    public function onWorkerStop(object $worker): void
    {
        unset($worker);
        $this->beginShutdown();
    }

    /** @return int 成功落盘事件数；失败抛 AuditFlushException，事件保留 */
    public function flushNow(): int
    {
        return $this->buffer->flush();
    }

    public function pendingCount(): int
    {
        return $this->buffer->pendingCount();
    }

    public function isDrained(): bool
    {
        return $this->buffer->pendingCount() === 0;
    }

    private function flushSafely(string $reason): void
    {
        try {
            $written = $this->buffer->flush();
            if ($written > 0) {
                $this->log('audit flush written=' . $written . ' reason=' . $reason);
            }
        } catch (\Throwable $error) {
            // 周期刷盘不能打停 worker；事件仍在队列内，下个周期或停机排空重试。
            // 队列不可用时不能再为写日志访问数据库；未知存量按未排空保守处理。
            $this->log('audit flush failed reason=' . $reason . ' pending=unknown error=' . $error::class);
        }
    }

    private function readPendingCount(): ?int
    {
        try {
            return $this->buffer->pendingCount();
        } catch (\Throwable) {
            return null;
        }
    }

    private static function formatPending(?int $pending): string
    {
        return $pending === null ? 'unknown' : (string) $pending;
    }

    private function sleep(float $seconds): void
    {
        $sleeper = $this->sleeper;
        if ($sleeper !== null) {
            $sleeper->__invoke($seconds);
            return;
        }
        usleep(max(1, (int) round($seconds * 1_000_000)));
    }

    private function log(string $line): void
    {
        $logger = $this->logger;
        if ($logger !== null) {
            $logger->__invoke($line);
            return;
        }
        if (class_exists(\Workerman\Worker::class) && \Workerman\Worker::$logFile !== '') {
            \Workerman\Worker::log($line);
        }
    }
}
