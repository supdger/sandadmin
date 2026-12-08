<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Audit;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Audit\AuditBufferFullException;
use Sandadmin\Domain\Audit\AuditCanonicalJson;
use Sandadmin\Domain\Audit\AuditEvent;
use Sandadmin\Domain\Audit\AuditEventQueueInterface;
use Sandadmin\Domain\Audit\AuditEventSinkInterface;
use Sandadmin\Domain\Audit\AuditFlushException;

/**
 * 数据库持久审计出箱。append 先把已脱敏 canonical payload 同步写入 outbox；
 * flush 从出箱重放，投递成功后才标记 deliver_time。进程崩溃、worker 重启或
 * 首次投递失败都不会丢已受理事件；审计事件表主键用于识别“已投成功但标记失败”的重放行。
 */
final class DbalAuditOutbox implements AuditEventQueueInterface
{
    public const TABLE = 'sand_system_audit_outbox';

    /** @var \Closure(): Connection */
    private readonly \Closure $connectionFactory;

    private bool $flushing = false;

    /** @param \Closure(): Connection $connectionFactory 每个批次边界重新求值的审计专用独立连接工厂 */
    public function __construct(
        \Closure $connectionFactory,
        private readonly AuditEventSinkInterface $sink,
        private readonly int $batchSize = 100,
        private readonly int $maxBuffered = 1000,
        private readonly int $maxBufferedBytes = 4194304,
    ) {
        if ($this->batchSize < 1) {
            throw new \InvalidArgumentException('审计出箱批量大小必须是正整数');
        }
        if ($this->maxBuffered < $this->batchSize || $this->maxBufferedBytes < 1) {
            throw new \InvalidArgumentException('审计出箱上限配置不正确');
        }
        $this->connectionFactory = $connectionFactory;
    }

    private function connection(): Connection
    {
        return ($this->connectionFactory)();
    }

    public function append(AuditEvent $event): void
    {
        $connection = $this->connection();
        if ($connection->isTransactionActive()) {
            throw new AuditStorageException('审计出箱连接必须独立于外层业务事务');
        }
        try {
            if (self::pendingCountOn($connection) >= $this->maxBuffered || self::pendingBytesOn($connection) >= $this->maxBufferedBytes) {
                throw new AuditBufferFullException('审计持久出箱已满，拒绝继续接收未审计操作');
            }
            $connection->insert(self::TABLE, [
                'id' => (int) $event->id,
                'payload' => AuditCanonicalJson::encode($event->canonicalPayload()),
                'attempts' => 0,
            ]);
        } catch (\Throwable $error) {
            if ($error instanceof AuditStorageException || $error instanceof AuditBufferFullException) {
                throw $error;
            }
            throw new AuditStorageException('审计事件写入持久出箱失败', 0, $error);
        }
    }

    public function flush(): int
    {
        if ($this->flushing) {
            throw new \LogicException('审计出箱投递不可重入');
        }
        $this->flushing = true;
        try {
            $connection = $this->connection();
            $this->markAlreadyPersisted($connection);
            $rows = $connection->fetchAllAssociative(
                'SELECT id, payload FROM ' . self::TABLE
                . ' WHERE deliver_time IS NULL ORDER BY id ASC LIMIT ' . $this->batchSize,
            );
            if ($rows === []) {
                return 0;
            }
            $events = [];
            $ids = [];
            foreach ($rows as $row) {
                if (!is_numeric($row['id'] ?? null) || !is_string($row['payload'] ?? null)) {
                    throw new AuditStorageException('审计出箱行字段形状非法');
                }
                $events[] = self::decodeEvent($row['payload']);
                $ids[] = (string) (int) $row['id'];
            }
            try {
                $this->sink->appendBatch($events);
            } catch (\Throwable $error) {
                try {
                    $this->markFailed($connection, $ids, $error);
                } catch (\Throwable) {
                    // 保留原始投递失败；失败计数下次 flush 仍会补记。
                }
                throw new AuditFlushException('审计出箱投递失败，事件已保留待重试', 0, $error);
            }
            try {
                $this->markDelivered($connection, $ids);
            } catch (\Throwable $error) {
                throw new AuditFlushException('审计出箱投递确认失败，事件保留待重放去重', 0, $error);
            }

            return count($events);
        } finally {
            $this->flushing = false;
        }
    }

    public function pendingCount(): int
    {
        return self::pendingCountOn($this->connection());
    }

    public function pendingBytes(): int
    {
        return self::pendingBytesOn($this->connection());
    }

    public function batchSize(): int
    {
        return $this->batchSize;
    }


    private static function pendingCountOn(Connection $connection): int
    {
        $count = $connection->fetchOne('SELECT COUNT(*) FROM ' . self::TABLE . ' WHERE deliver_time IS NULL');

        return is_numeric($count) ? (int) $count : 0;
    }

    private static function pendingBytesOn(Connection $connection): int
    {
        $bytes = $connection->fetchOne(
            'SELECT COALESCE(SUM(OCTET_LENGTH(payload)), 0) FROM ' . self::TABLE . ' WHERE deliver_time IS NULL',
        );

        return is_numeric($bytes) ? (int) $bytes : 0;
    }

    /** 出箱行若已在审计事件表出现，说明上次崩溃发生在“投成功、标记前”，直接补确认。 */
    private function markAlreadyPersisted(Connection $connection): void
    {
        $ids = $connection->fetchFirstColumn(
            'SELECT o.id FROM ' . self::TABLE . ' o'
            . ' INNER JOIN ' . DbalAuditStore::EVENT_TABLE . ' e ON e.id = o.id'
            . ' WHERE o.deliver_time IS NULL LIMIT 100',
        );
        if ($ids === []) {
            return;
        }
        $normalized = [];
        foreach ($ids as $id) {
            if (!is_numeric($id)) {
                throw new AuditStorageException('审计出箱事件号形状非法');
            }
            $normalized[] = (string) (int) $id;
        }
        $this->markDelivered($connection, $normalized);
    }

    /** @param list<string> $ids */
    private function markDelivered(Connection $connection, array $ids): void
    {
        foreach ($ids as $id) {
            $connection->executeStatement(
                'UPDATE ' . self::TABLE
                . ' SET deliver_time = CURRENT_TIMESTAMP, update_time = CURRENT_TIMESTAMP WHERE id = ? AND deliver_time IS NULL',
                [(int) $id],
            );
        }
    }

    /** @param list<string> $ids */
    private function markFailed(Connection $connection, array $ids, \Throwable $error): void
    {
        $message = substr($error::class . ': ' . $error->getMessage(), 0, 255);
        foreach ($ids as $id) {
            $connection->executeStatement(
                'UPDATE ' . self::TABLE
                . ' SET attempts = attempts + 1, last_error = ?, update_time = CURRENT_TIMESTAMP WHERE id = ?',
                [$message, (int) $id],
            );
        }
    }

    private static function decodeEvent(string $json): AuditEvent
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new AuditStorageException('审计出箱 payload 不是合法 JSON', 0, $error);
        }
        if (!is_array($decoded)) {
            throw new AuditStorageException('审计出箱 payload 形状非法');
        }
        $payload = [];
        foreach ($decoded as $key => $value) {
            if (!is_string($key)) {
                throw new AuditStorageException('审计出箱 payload 对象键形状非法');
            }
            $payload[$key] = $value;
        }

        try {
            return AuditEvent::fromCanonicalPayload($payload);
        } catch (\InvalidArgumentException $error) {
            throw new AuditStorageException('审计出箱 payload 不能还原为审计事件', 0, $error);
        }
    }
}
