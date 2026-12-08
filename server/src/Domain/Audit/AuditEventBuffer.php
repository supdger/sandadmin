<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/**
 * 单 worker 常驻内存审计缓冲。只保存已脱敏的不可变 AuditEvent；
 * 请求对象、用户对象、连接、原始输入一律不得进入本缓冲。刷盘失败时事件保留，
 * 上限打满即背压拒绝，绝不静默丢弃。
 */
final class AuditEventBuffer
{
    /** @var list<AuditEvent> */
    private array $events = [];

    private bool $flushing = false;

    public function __construct(
        private readonly AuditEventSinkInterface $sink,
        private readonly int $batchSize = 100,
        private readonly int $maxBuffered = 1000,
    ) {
        if ($this->batchSize < 1) {
            throw new \InvalidArgumentException('审计批量大小必须是正整数');
        }
        if ($this->maxBuffered < $this->batchSize) {
            throw new \InvalidArgumentException('审计缓冲上限不能小于批量大小');
        }
    }

    public function append(AuditEvent $event): void
    {
        if (count($this->events) >= $this->maxBuffered) {
            throw new AuditBufferFullException('审计事件缓冲已满，拒绝继续接收未审计操作');
        }
        $this->events[] = $event;
        if (count($this->events) >= $this->batchSize) {
            $this->flush();
        }
    }

    /** @return int 本轮成功落盘的事件数；失败时抛出且未成功部分保留 */
    public function flush(): int
    {
        if ($this->flushing) {
            throw new \LogicException('审计刷盘不可重入');
        }
        if ($this->events === []) {
            return 0;
        }
        $this->flushing = true;
        $written = 0;
        try {
            while ($this->events !== []) {
                $batch = array_slice($this->events, 0, $this->batchSize);
                try {
                    $this->sink->appendBatch($batch);
                } catch (\Throwable $error) {
                    throw new AuditFlushException('审计事件批量刷盘失败，事件已保留待重试', 0, $error);
                }
                array_splice($this->events, 0, count($batch));
                $written += count($batch);
            }
        } finally {
            $this->flushing = false;
        }

        return $written;
    }

    public function pendingCount(): int
    {
        return count($this->events);
    }

    public function batchSize(): int
    {
        return $this->batchSize;
    }
}
