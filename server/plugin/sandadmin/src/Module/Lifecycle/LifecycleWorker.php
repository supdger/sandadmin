<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Lifecycle;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\Connection\ConnectionRegistry;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Module\Package\LifecycleClaimExecutor;

/**
 * 独立生命周期 Worker（Webman 自定义进程）。
 * 本进程不自行认领或回写申请，只周期调用 N07 唯一执行器的持久认领入口；
 * 执行器构造失败时拒绝认领，绝不把通过复核的申请留在无执行器的 running 状态。
 */
final class LifecycleWorker
{
    private const DEFAULT_POLL_SECONDS = 2.0;

    private bool $draining = false;

    private string $executorId;

    private ?LifecycleClaimExecutor $executor;

    public function __construct(
        private readonly ?Connection $connection = null,
        ?LifecycleHandler $handler = null,
        ?string $executorId = null,
        ?LifecycleClaimExecutor $executor = null,
    ) {
        // $handler 仅保留旧构造签名兼容；生命周期业务执行只允许走统一执行器。
        unset($handler);
        $this->executorId = $executorId ?? ('lifecycle-worker-' . (getmypid() ?: 1));
        $this->executor = $executor;
    }

    public function onWorkerStart(object $worker): void
    {
        if (!class_exists(\Workerman\Timer::class)) {
            throw new \RuntimeException('LifecycleWorker requires Workerman\\Timer');
        }
        \Workerman\Timer::add(
            self::DEFAULT_POLL_SECONDS,
            function (): void {
                $this->tick();
            },
        );
    }

    public function onWorkerReload(object $worker): void
    {
        $this->drain();
    }

    public function onWorkerStop(object $worker): void
    {
        $this->drain();
    }

    /**
     * 执行单个认领周期；返回已处理的申请摘要，无待处理申请时返回 null。
     *
     * @return array{id: int, state: string, error_code: ?string}|null
     */
    public function tick(): ?array
    {
        if ($this->draining) {
            return null;
        }
        $executor = $this->resolveExecutor();
        if ($executor === null) {
            return null;
        }
        try {
            $outcome = $executor->claimAndExecute();
        } catch (\Throwable $error) {
            error_log('LifecycleWorker 统一执行器异常 ' . $error::class . ': ' . $error->getMessage());

            return null;
        }
        if ($outcome['claimed'] !== true) {
            return null;
        }
        $task = $outcome['task'] ?? null;
        if ($task === null) {
            return null;
        }

        return [
            'id' => $task->id,
            'state' => $task->state,
            'error_code' => $task->errorCode,
        ];
    }

    private function drain(): void
    {
        if ($this->draining) {
            return;
        }
        $this->draining = true;
        try {
            $database = ProcessDatabase::fromWebman();
            $database?->assertNoTransaction();
            $database?->close();
        } catch (\Throwable $error) {
            error_log('LifecycleWorker 退出清理异常 ' . $error::class . ': ' . $error->getMessage());
        }
    }

    private function resolveExecutor(): ?LifecycleClaimExecutor
    {
        if ($this->executor instanceof LifecycleClaimExecutor) {
            return $this->executor;
        }
        $connection = $this->resolveConnection();
        if ($connection === null) {
            return null;
        }
        try {
            $this->executor = LifecycleExecutorFactory::create($connection, $this->executorId);
        } catch (\Throwable $error) {
            // 执行器不可用时拒绝认领；下个周期重新尝试构造。
            error_log('LifecycleWorker 执行器不可用 ' . $error::class . ': ' . $error->getMessage());
            $this->executor = null;

            return null;
        }

        return $this->executor;
    }

    private function resolveConnection(): ?Connection
    {
        if ($this->connection instanceof Connection) {
            return $this->connection;
        }
        try {
            $registry = ConnectionRegistry::fromWebman();

            return $registry instanceof ConnectionRegistry ? $registry->host() : null;
        } catch (\Throwable $error) {
            error_log('LifecycleWorker 数据库不可用：' . $error->getMessage());

            return null;
        }
    }
}
