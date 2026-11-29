<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Runtime;

use Sandadmin\Application\Stream\StreamRuntime;
use Sandadmin\Application\Stream\StreamSupervisor;
use Sandadmin\Domain\Stream\StreamTicker;
use Sandadmin\Infra\Stream\SseStreamWriter;
use Sandadmin\Infra\Stream\WorkermanTicker;
use Workerman\Connection\TcpConnection;
use Workerman\Worker;

/**
 * 单个 web worker 进程内的发布排空协调器。对象只保存 drain 状态、
 * 请求计数、连接号与 timer 号；请求、响应、用户、参数和正文一律不进本对象。
 */
final class WorkerDrain
{
    private const SWEEP_SECONDS = 0.1;

    private readonly StreamTicker $ticker;

    private readonly int $timeoutSeconds;

    private readonly ?StreamSupervisor $supervisor;

    /** @var null|\Closure(string): void */
    private readonly ?\Closure $logger;

    private bool $draining = false;

    private int $requests = 0;

    /** @var array<int, int> 连接号 => 已进入 handler 链的请求数 */
    private array $requestsByConnection = [];

    private ?int $sweepTimerId = null;

    private float $lastCollectAt = 0.0;

    /** @param null|\Closure(string): void $logger 测试注入；缺省写 Workerman 日志 */
    public function __construct(
        ?StreamTicker $ticker = null,
        ?int $timeoutSeconds = null,
        ?StreamSupervisor $supervisor = null,
        ?\Closure $logger = null,
    ) {
        $configured = function_exists('config') ? config('server.stop_timeout', 30) : 30;
        $timeout = $timeoutSeconds ?? (is_int($configured) && $configured > 0 ? $configured : 30);
        if ($timeout <= 0) {
            throw new \InvalidArgumentException('worker drain 硬上限必须是正整数秒');
        }
        $this->ticker = $ticker ?? new WorkermanTicker();
        $this->timeoutSeconds = $timeout;
        $this->supervisor = $supervisor;
        $this->logger = $logger;
    }

    public function beginRequest(?TcpConnection $connection): void
    {
        $this->requests++;
        if ($connection !== null) {
            $id = $connection->id;
            $this->requestsByConnection[$id] = ($this->requestsByConnection[$id] ?? 0) + 1;
        }
    }

    public function endRequest(?TcpConnection $connection): void
    {
        $this->requests = max(0, $this->requests - 1);
        if ($connection === null) {
            return;
        }
        $id = $connection->id;
        if (!isset($this->requestsByConnection[$id])) {
            return;
        }
        $remaining = $this->requestsByConnection[$id] - 1;
        if ($remaining <= 0) {
            unset($this->requestsByConnection[$id]);
        } else {
            $this->requestsByConnection[$id] = $remaining;
        }
    }

    /** onWorkerReload 与 onWorkerStop 都会进入；重复调用直接返回，不重复挂 timer。 */
    public function beginDrain(Worker $worker): void
    {
        if ($this->draining) {
            return;
        }
        $this->draining = true;
        $worker->pauseAccept();
        $this->sweep($worker);
        $this->log(sprintf(
            'worker drain start pid=%d requests=%d streams=%d',
            self::pid(),
            $this->requests,
            count($this->streamConnectionIds()),
        ));
        $this->sweepTimerId = $this->ticker->every(self::SWEEP_SECONDS, function () use ($worker): void {
            $this->sweep($worker);
        });
        $this->ticker->after((float) $this->timeoutSeconds, function () use ($worker): void {
            $this->force($worker);
        });
    }

    public function inFlightRequests(): int
    {
        return $this->requests;
    }

    public function isDraining(): bool
    {
        return $this->draining;
    }

    /** 空闲 keep-alive 用 end() 温和收尾；在途普通请求与活跃 SSE 连接跳过。 */
    private function sweep(Worker $worker): void
    {
        $busy = array_fill_keys(array_keys($this->requestsByConnection), true);
        $streams = array_fill_keys($this->streamConnectionIds(), true);
        foreach ($worker->connections as $connection) {
            if (isset($busy[$connection->id]) || isset($streams[$connection->id])) {
                continue;
            }
            if ($connection->getStatus() !== TcpConnection::STATUS_ESTABLISHED) {
                continue;
            }
            $connection->end();
        }
        // ENDING 连接经 linger 定时器收尾，定时器闭包与请求对象可能形成
        // 引用环；Workerman 靠连接析构计数退出 worker，排空周期内每秒收一次环。
        $now = microtime(true);
        if ($now - $this->lastCollectAt >= 1.0) {
            $this->lastCollectAt = $now;
            gc_collect_cycles();
        }
    }

    /** 硬上限到期后不再等待发送缓冲，destroy() 会触发 onClose 链清理流会话。 */
    private function force(Worker $worker): void
    {
        if ($this->sweepTimerId !== null) {
            $this->ticker->cancel($this->sweepTimerId);
            $this->sweepTimerId = null;
        }
        $connections = 0;
        foreach ($worker->connections as $connection) {
            if ($connection->getStatus() === TcpConnection::STATUS_CLOSED) {
                continue;
            }
            $connections++;
            $connection->destroy();
        }
        gc_collect_cycles();
        $this->log(sprintf(
            'worker drain forced timeout_seconds=%d connections=%d requests=%d streams=%d',
            $this->timeoutSeconds,
            $connections,
            $this->requests,
            count($this->streamConnectionIds()),
        ));
    }

    /** @return list<int> */
    private function streamConnectionIds(): array
    {
        $supervisor = $this->supervisor ?? StreamRuntime::supervisor('web');
        $ids = [];
        foreach ($supervisor->sessions() as $session) {
            $writer = $session->writer();
            if ($writer instanceof SseStreamWriter && !$writer->isClosed()) {
                $ids[$writer->connectionId()] = true;
            }
        }

        return array_keys($ids);
    }

    private function log(string $line): void
    {
        $logger = $this->logger;
        if ($logger !== null) {
            $logger->__invoke($line);
            return;
        }
        Worker::log($line);
    }

    private static function pid(): int
    {
        $pid = getmypid();

        return is_int($pid) ? $pid : 0;
    }
}
