<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Audit;

use Sandadmin\Domain\Audit\AuditEventQueueInterface;
use Sandadmin\Domain\Audit\AuditRecorder;

/** worker 级审计运行时三件套；每进程一份，禁止跨进程共享缓冲。 */
final readonly class AuditRuntime
{
    public function __construct(
        public AuditRecorder $recorder,
        public AuditEventQueueInterface $buffer,
        public AuditFlushWorker $flusher,
    ) {
    }

    public function start(object $worker): void
    {
        $this->flusher->onWorkerStart($worker);
    }

    public function beginShutdown(): void
    {
        $this->flusher->beginShutdown();
    }
}
