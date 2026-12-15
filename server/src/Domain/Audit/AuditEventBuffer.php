<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/**
 * 单 worker 常驻内存审计缓冲。只保存已脱敏的不可变 AuditEvent；
 * 请求对象、用户对象、连接、原始输入一律不得进入本缓冲。sink 返回即代表
 * 本批已持久提交，只有返回后内存记录才许移除；刷盘失败时事件保留，
 * 条数与总字节任一上限打满即背压拒绝，绝不静默丢弃。
 */
final class AuditEventBuffer implements AuditEventQueueInterface
{
    private const EVENT_OVERHEAD_BYTES = 1024;

    /** @var list<array{event: AuditEvent, bytes: int}> */
    private array $entries = [];

    private int $bufferedBytes = 0;

    private bool $flushing = false;

    public function __construct(
        private readonly AuditEventSinkInterface $sink,
        private readonly int $batchSize = 100,
        private readonly int $maxBuffered = 1000,
        private readonly int $maxBufferedBytes = 4194304,
    ) {
        if ($this->batchSize < 1) {
            throw new \InvalidArgumentException('审计批量大小必须是正整数');
        }
        if ($this->maxBuffered < $this->batchSize) {
            throw new \InvalidArgumentException('审计缓冲上限不能小于批量大小');
        }
        if ($this->maxBufferedBytes < 1) {
            throw new \InvalidArgumentException('审计缓冲字节上限必须是正整数');
        }
    }

    public function append(AuditEvent $event): void
    {
        $eventBytes = self::eventBytes($event);
        if ($this->entries !== [] && $this->bufferedBytes + $eventBytes > $this->maxBufferedBytes) {
            // 字节上限比条数更早打满时先尝试腾位；失败则事件保留且新事件不得入队。
            $this->flush();
        }
        if (count($this->entries) >= $this->maxBuffered || $this->bufferedBytes + $eventBytes > $this->maxBufferedBytes) {
            throw new AuditBufferFullException('审计事件缓冲已满，拒绝继续接收未审计操作');
        }
        $this->entries[] = ['event' => $event, 'bytes' => $eventBytes];
        $this->bufferedBytes += $eventBytes;
        if (count($this->entries) >= $this->batchSize) {
            $this->flush();
        }
    }

    /** @return int 本轮成功落盘的事件数；失败时抛出且未成功部分保留 */
    public function flush(): int
    {
        if ($this->flushing) {
            throw new \LogicException('审计刷盘不可重入');
        }
        if ($this->entries === []) {
            return 0;
        }
        $this->flushing = true;
        $written = 0;
        try {
            while ($this->entries !== []) {
                $batchEntries = array_slice($this->entries, 0, $this->batchSize);
                $batch = [];
                $batchBytes = 0;
                foreach ($batchEntries as $entry) {
                    $batch[] = $entry['event'];
                    $batchBytes += $entry['bytes'];
                }
                try {
                    $this->sink->appendBatch($batch);
                } catch (\Throwable $error) {
                    throw new AuditFlushException('审计事件批量刷盘失败，事件已保留待重试', 0, $error);
                }
                array_splice($this->entries, 0, count($batchEntries));
                $this->bufferedBytes -= $batchBytes;
                $written += count($batchEntries);
            }
        } finally {
            $this->flushing = false;
        }

        return $written;
    }

    public function pendingCount(): int
    {
        return count($this->entries);
    }

    public function pendingBytes(): int
    {
        return $this->bufferedBytes;
    }

    public function batchSize(): int
    {
        return $this->batchSize;
    }

    private static function eventBytes(AuditEvent $event): int
    {
        // 对象与引用本身也有常驻内存成本；按 canonical 字节加固定余量记账，
        // 宁可提前背压也不让大批小对象绕过字节上限。
        return strlen(AuditCanonicalJson::encode($event->canonicalPayload())) + self::EVENT_OVERHEAD_BYTES;
    }
}
