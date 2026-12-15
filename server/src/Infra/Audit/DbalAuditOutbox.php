<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Audit;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Sandadmin\Domain\Audit\AuditBufferFullException;
use Sandadmin\Domain\Audit\AuditCanonicalJson;
use Sandadmin\Domain\Audit\AuditEvent;
use Sandadmin\Domain\Audit\AuditEventQueueInterface;
use Sandadmin\Domain\Audit\AuditEventSinkInterface;
use Sandadmin\Domain\Audit\AuditFlushException;
use Sandadmin\Infra\Db\SqlDialect;

/**
 * 数据库持久审计出箱。append 先把已脱敏 canonical payload 同步写入 outbox；
 * flush 从出箱重放，投递成功后才标记 deliver_time。进程崩溃、worker 重启或
 * 首次投递失败都不会丢已受理事件；审计事件表主键用于识别“已投成功但标记失败”的重放行。
 */
final class DbalAuditOutbox implements AuditEventQueueInterface
{
    public const TABLE = 'sand_system_audit_outbox';
    private const MUTEX_TABLE = 'sand_system_audit_outbox_mutex';
    private const MUTEX_SCOPE = 'global';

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
        $payloadJson = AuditCanonicalJson::encode($event->canonicalPayload());
        $eventBytes = strlen($payloadJson);
        try {
            $connection->beginTransaction();
            $this->lockBudget($connection);
            if (
                self::pendingCountOn($connection) >= $this->maxBuffered
                || self::pendingBytesOn($connection) + $eventBytes > $this->maxBufferedBytes
            ) {
                throw new AuditBufferFullException('审计持久出箱已满，拒绝继续接收未审计操作');
            }
            $connection->insert(self::TABLE, [
                'id' => (int) $event->id,
                'payload' => $payloadJson,
                'attempts' => 0,
            ]);
            $connection->commit();
        } catch (\Throwable $error) {
            if ($connection->isTransactionActive()) {
                try {
                    $connection->rollBack();
                } catch (\Throwable) {
                    // 保留原始写失败，不用回滚次生错误覆盖。
                }
            }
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
                $rowId = (int) $row['id'];
                $event = self::decodeEvent($row['payload']);
                if ((int) $event->id !== $rowId) {
                    throw new AuditStorageException('审计出箱行号与载荷事件号不一致，拒绝投递确认 id=' . $rowId);
                }
                $events[] = $event;
                $ids[] = (string) $rowId;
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

    /** 容量检查与插入必须同事务持有一把全局行锁；否则并发 worker 会共用同一剩余额度。 */
    private function lockBudget(Connection $connection): void
    {
        $platform = $connection->getDatabasePlatform();
        $dialect = SqlDialect::fromConnection($connection);
        $connection->executeStatement(
            'INSERT INTO ' . self::MUTEX_TABLE . ' (scope) VALUES (?) ' . $dialect->upsertNothingClause(['scope']),
            [self::MUTEX_SCOPE],
        );
        $sql = 'SELECT scope FROM ' . self::MUTEX_TABLE . ' WHERE scope = ?';
        if ($platform instanceof AbstractMySQLPlatform || $platform instanceof PostgreSQLPlatform) {
            $sql .= ' FOR UPDATE';
        }
        if ($connection->fetchAssociative($sql, [self::MUTEX_SCOPE]) === false) {
            throw new AuditStorageException('审计出箱容量互斥行缺失，请先执行正式迁移');
        }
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

    /** 出箱行只有行号、事件号与规范化载荷三者一致，才能补确认；内容冲突保留并告警。 */
    private function markAlreadyPersisted(Connection $connection): void
    {
        $rows = $connection->fetchAllAssociative(
            'SELECT o.id, o.payload AS outbox_payload, e.payload AS event_payload FROM ' . self::TABLE . ' o'
            . ' INNER JOIN ' . DbalAuditStore::EVENT_TABLE . ' e ON e.id = o.id'
            . ' WHERE o.deliver_time IS NULL ORDER BY o.id LIMIT 100',
        );
        if ($rows === []) {
            return;
        }
        $confirmed = [];
        foreach ($rows as $row) {
            if (!is_numeric($row['id'] ?? null) || !is_string($row['outbox_payload'] ?? null) || !is_string($row['event_payload'] ?? null)) {
                throw new AuditStorageException('审计出箱事件号或载荷形状非法');
            }
            $id = (int) $row['id'];
            if (self::sameCanonicalEvent($id, $row['outbox_payload'], $row['event_payload'])) {
                $confirmed[] = (string) $id;
                continue;
            }
            error_log('审计出箱与已持久事件内容冲突，保留待人工核对 id=' . $id);
            $connection->executeStatement(
                'UPDATE ' . self::TABLE
                . ' SET last_error = ?, update_time = CURRENT_TIMESTAMP WHERE id = ? AND deliver_time IS NULL',
                ['审计出箱与已持久事件内容冲突', $id],
            );
        }
        if ($confirmed !== []) {
            $this->markDelivered($connection, $confirmed);
        }
    }

    /** 比较规范化 JSON 与载荷内事件号，避免仅凭行号把不同事件误确认。 */
    private static function sameCanonicalEvent(int $id, string $outboxPayload, string $eventPayload): bool
    {
        try {
            $outbox = json_decode($outboxPayload, true, 512, JSON_THROW_ON_ERROR);
            $event = json_decode($eventPayload, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }
        if (!is_array($outbox) || !is_array($event)) {
            return false;
        }
        $outboxEventId = $outbox['id'] ?? null;
        $eventId = $event['id'] ?? null;
        if (!is_numeric($outboxEventId) || !is_numeric($eventId)
            || (int) $outboxEventId !== $id || (int) $eventId !== $id) {
            return false;
        }
        try {
            return AuditCanonicalJson::encode($outbox) === AuditCanonicalJson::encode($event);
        } catch (\InvalidArgumentException) {
            return false;
        }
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
