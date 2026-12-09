<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Audit;

use Sandadmin\Application\Audit\AuditConfig;
use Sandadmin\Infra\Db\ProcessDatabase;
use support\Container;

/**
 * 审计持久出箱专用 relay。全宿主只跑一个进程，避免每个 HTTP worker
 * 都为同一个共享队列长期占用一条数据库连接；HTTP worker 只负责同步写出箱。
 */
final class AuditRelayWorker
{
    private ?AuditRuntime $runtime = null;

    public function onWorkerStart(object $worker): void
    {
        if (!AuditConfig::fromConfig()->enabled || ProcessDatabase::fromWebman() === null) {
            return;
        }
        $runtime = Container::get(AuditRuntime::class);
        if (!$runtime instanceof AuditRuntime) {
            throw new \RuntimeException('AuditRuntime 容器实例类型非法');
        }
        $this->runtime = $runtime;
        $runtime->start($worker);
    }

    public function onWorkerStop(object $worker): void
    {
        unset($worker);
        $this->runtime?->beginShutdown();
    }

    public function onWorkerReload(object $worker): void
    {
        unset($worker);
        $this->runtime?->beginShutdown();
    }
}
