<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Runtime;

use Sandadmin\Application\Stream\StreamRuntime;
use Sandadmin\Application\Stream\StreamSupervisor;
use Sandadmin\Domain\Stream\StreamTicker;
use Sandadmin\Infra\Db\ProcessDatabase;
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

    /** @var null|\Closure(): void */
    private readonly ?\Closure $releaseResources;

    private bool $draining = false;

    private bool $resourcesReleased = false;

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
        ?\Closure $releaseResources = null,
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
        $this->releaseResources = $releaseResources;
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
        $this->event('worker_drain_start', [
            'requests' => $this->requests,
            'streams' => count($this->streamConnectionIds()),
        ]);
        $this->sweep($worker);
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
        if ($this->requests === 0 && $streams === []) {
            $this->releaseRuntimeResources();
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
        $this->releaseRuntimeResources();
        $this->event('worker_drain_forced', [
            'timeout_seconds' => $this->timeoutSeconds,
            'connections' => $connections,
            'requests' => $this->requests,
            'streams' => count($this->streamConnectionIds()),
        ]);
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

    /** 在途请求与活跃流归零后释放进程资源；只执行一次。 */
    private function releaseRuntimeResources(): void
    {
        if ($this->resourcesReleased) {
            return;
        }
        $this->resourcesReleased = true;
        $error = null;
        try {
            if ($this->releaseResources instanceof \Closure) {
                ($this->releaseResources)();
            } elseif (function_exists('config')) {
                ProcessDatabase::fromWebman()?->close();
            }
        } catch (\Throwable $caught) {
            $error = $caught::class;
        }
        // 迁移/数据库会话锁绑定物理连接，close() 断开即释放；进程退出同时释放文件锁。
        $fields = ['database' => 'closed', 'locks' => 'connection_scoped'];
        if ($error !== null) {
            $fields['error'] = $error;
        }
        $this->event('worker_drain_resources_released', $fields);
    }

    /** @param array<string, scalar> $fields */
    private function event(string $event, array $fields): void
    {
        $payload = [
            'event' => $event,
            'pid' => self::pid(),
            'time' => gmdate('c'),
        ] + $fields;
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
        $this->log(is_string($json) ? $json : '{"event":"worker_drain_log_error"}');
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
