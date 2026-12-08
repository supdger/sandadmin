<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Audit;

use Sandadmin\Domain\Audit\AuditEventBuffer;
use Sandadmin\Domain\Stream\StreamTicker;
use Sandadmin\Infra\Stream\WorkermanTicker;

/**
 * worker 内审计刷盘器：周期 flush；收到停机信号后立即 flush，并以短周期
 * 补刷在途请求末尾新产生的事件。对象只持有缓冲与 timer 号，不持有请求态。
 */
final class AuditFlushWorker
{
    private readonly StreamTicker $ticker;

    /** @var null|\Closure(string): void */
    private readonly ?\Closure $logger;

    private ?int $timerId = null;

    private bool $stopping = false;

    /**
     * @param float $flushSeconds 周期刷盘间隔
     * @param float $shutdownSweepSeconds 停机排空补刷间隔
     * @param null|\Closure(string): void $logger 测试注入；缺省写 Workerman 日志
     */
    public function __construct(
        private readonly AuditEventBuffer $buffer,
        ?StreamTicker $ticker = null,
        private readonly float $flushSeconds = 1.0,
        private readonly float $shutdownSweepSeconds = 0.1,
        ?\Closure $logger = null,
    ) {
        if ($flushSeconds <= 0.0 || $shutdownSweepSeconds <= 0.0) {
            throw new \InvalidArgumentException('审计刷盘间隔必须是正数秒');
        }
        $this->ticker = $ticker ?? new WorkermanTicker();
        $this->logger = $logger;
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
        // 停机后仍可能有在途请求末尾补记审计；扫尾 timer 不因为暂时为空而取消，
        // 进程随连接排空退出时由事件循环统一回收，避免“最后一条请求审计”漏刷。
        $this->ticker->every($this->shutdownSweepSeconds, function (): void {
            $this->flushSafely('shutdown-sweep');
        });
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

    private function flushSafely(string $reason): void
    {
        try {
            $written = $this->buffer->flush();
            if ($written > 0) {
                $this->log('audit flush written=' . $written . ' reason=' . $reason);
            }
        } catch (\Throwable $error) {
            // 周期刷盘不能打停 worker；事件仍在缓冲内，下个周期或停机补刷重试。
            $this->log('audit flush failed reason=' . $reason . ' pending=' . $this->buffer->pendingCount() . ' error=' . $error::class);
        }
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
