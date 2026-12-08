<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Audit;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Types;
use Sandadmin\Domain\Audit\AuditChainHasher;
use Sandadmin\Domain\Audit\AuditChainHead;
use Sandadmin\Domain\Audit\AuditChainReaderInterface;
use Sandadmin\Domain\Audit\AuditChainRecord;
use Sandadmin\Domain\Audit\AuditCanonicalJson;
use Sandadmin\Domain\Audit\AuditEvent;
use Sandadmin\Domain\Audit\AuditEventSinkInterface;

/**
 * DBAL 审计事件库。每批在单事务内：锁链头 → 逐条接前序哈希 → 追加事件 →
 * 推进链头；多 worker 并发由链头行锁串行化，进程内存绝不保存链状态。
 */
final readonly class DbalAuditStore implements AuditEventSinkInterface, AuditChainReaderInterface
{
    public const EVENT_TABLE = 'sand_system_audit_event';
    public const HEAD_TABLE = 'sand_system_audit_chain_head';

    public function __construct(
        private Connection $connection,
        private AuditChainHasher $hasher = new AuditChainHasher(),
    ) {
    }

    public function appendBatch(array $events): void
    {
        if ($events === []) {
            return;
        }
        $ownsTransaction = !$this->connection->isTransactionActive();
        $savepoint = null;
        if ($ownsTransaction) {
            $this->connection->beginTransaction();
        } else {
            // 业务事务内直接写审计时，用 SAVEPOINT 保证本批原子，同时绝不提前提交或回滚业务事务。
            $savepoint = 'sand_audit_' . bin2hex(random_bytes(8));
            $this->connection->createSavepoint($savepoint);
        }
        try {
            /** @var array<string, list<AuditEvent>> $groups */
            $groups = [];
            foreach ($events as $event) {
                $groups[$event->chainKey()][] = $event;
            }
            $chainKeys = array_keys($groups);
            sort($chainKeys, SORT_STRING);
            foreach ($chainKeys as $chainKey) {
                $group = $groups[$chainKey];
                $this->ensureHead($chainKey);
                $head = $this->lockedHead($chainKey);
                $sequence = $head->sequence;
                $previousHash = $head->hash;
                foreach ($group as $event) {
                    $sequence++;
                    $payloadJson = AuditCanonicalJson::encode($event->canonicalPayload());
                    $entryHash = $this->hasher->hashPayload($payloadJson, $previousHash, $sequence);
                    $this->insertEvent($event, $sequence, $previousHash, $entryHash, $payloadJson);
                    $previousHash = $entryHash;
                }
                $this->connection->update(self::HEAD_TABLE, [
                    'head_seq' => $sequence,
                    'head_hash' => $previousHash,
                    'update_time' => gmdate('Y-m-d H:i:s.u'),
                ], [
                    'chain_key' => $chainKey,
                ]);
            }
            if ($ownsTransaction) {
                $this->connection->commit();
            } elseif ($savepoint !== null) {
                $this->connection->releaseSavepoint($savepoint);
            }
        } catch (\Throwable $error) {
            if ($ownsTransaction) {
                if ($this->connection->isTransactionActive()) {
                    try {
                        $this->connection->rollBack();
                    } catch (\Throwable) {
                        // 保留原始写失败，不用回滚次生错误覆盖。
                    }
                }
            } elseif ($this->connection->isTransactionActive()) {
                try {
                    $this->connection->rollbackSavepoint($savepoint);
                } catch (\Throwable) {
                    // 保留原始写失败，不用回滚次生错误覆盖。
                }
            }
            if ($error instanceof \InvalidArgumentException) {
                throw $error;
            }
            throw new AuditStorageException('审计事件批量写入失败', 0, $error);
        }
    }

    public function chainRecords(string $chainKey): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT chain_seq, previous_hash, entry_hash, payload FROM ' . self::EVENT_TABLE . ' WHERE chain_key = ? ORDER BY chain_seq ASC',
            [$chainKey],
        );
        $records = [];
        foreach ($rows as $row) {
            if (!is_numeric($row['chain_seq'] ?? null) || !is_string($row['previous_hash'] ?? null) || !is_string($row['entry_hash'] ?? null) || !is_string($row['payload'] ?? null)) {
                throw new AuditStorageException('审计链记录字段形状非法');
            }
            $records[] = new AuditChainRecord(
                (int) $row['chain_seq'],
                $row['previous_hash'],
                $row['entry_hash'],
                $row['payload'],
            );
        }

        return $records;
    }

    public function chainHead(string $chainKey): AuditChainHead
    {
        $row = $this->connection->fetchAssociative(
            'SELECT chain_key, head_seq, head_hash FROM ' . self::HEAD_TABLE . ' WHERE chain_key = ?',
            [$chainKey],
        );
        if ($row === false) {
            return AuditChainHead::genesis($chainKey);
        }
        if (!is_string($row['chain_key'] ?? null) || !is_numeric($row['head_seq'] ?? null) || !is_string($row['head_hash'] ?? null)) {
            throw new AuditStorageException('审计链头字段形状非法');
        }

        return new AuditChainHead($row['chain_key'], (int) $row['head_seq'], $row['head_hash']);
    }

    private function insertEvent(AuditEvent $event, int $sequence, string $previousHash, string $entryHash, string $payloadJson): void
    {
        $eventTime = $event->eventTime->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
        $this->connection->insert(self::EVENT_TABLE, [
            'id' => (int) $event->id,
            'chain_key' => $event->chainKey(),
            'chain_seq' => $sequence,
            'event_kind' => $event->kind->value,
            'action' => $event->action,
            'summary' => $event->summary,
            'actor_type' => $event->actor->type->value,
            'actor_id' => $event->actor->id,
            'actor_name' => $event->actor->name,
            'org_id' => $event->orgId,
            'trace_id' => $event->traceId,
            'ip' => $event->ip,
            'resource_type' => $event->resource->type,
            'resource_id' => $event->resource->id,
            'resource_label' => $event->resource->label,
            'succeeded' => $event->succeeded,
            'error_code' => $event->errorCode,
            'changes' => AuditCanonicalJson::encode($event->changes),
            'metadata' => AuditCanonicalJson::encode($event->metadata),
            'payload' => $payloadJson,
            'event_time' => $eventTime,
            'previous_hash' => $previousHash,
            'entry_hash' => $entryHash,
        ], [
            'succeeded' => Types::BOOLEAN,
        ]);
    }

    private function ensureHead(string $chainKey): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $columns = '(chain_key, head_seq, head_hash) VALUES (?, 0, ?)';
        $sql = match (true) {
            $platform instanceof SQLitePlatform => 'INSERT OR IGNORE INTO ' . self::HEAD_TABLE . ' ' . $columns,
            $platform instanceof AbstractMySQLPlatform => 'INSERT IGNORE INTO ' . self::HEAD_TABLE . ' ' . $columns,
            default => 'INSERT INTO ' . self::HEAD_TABLE . ' ' . $columns . ' ON CONFLICT DO NOTHING',
        };
        $this->connection->executeStatement($sql, [$chainKey, AuditChainHasher::GENESIS_HASH]);
    }

    private function lockedHead(string $chainKey): AuditChainHead
    {
        $platform = $this->connection->getDatabasePlatform();
        $sql = 'SELECT chain_key, head_seq, head_hash FROM ' . self::HEAD_TABLE . ' WHERE chain_key = ?';
        if ($platform instanceof AbstractMySQLPlatform || $platform instanceof PostgreSQLPlatform) {
            $sql .= ' FOR UPDATE';
        }
        $row = $this->connection->fetchAssociative($sql, [$chainKey]);
        if ($row === false || !is_numeric($row['head_seq'] ?? null) || !is_string($row['head_hash'] ?? null)) {
            throw new AuditStorageException('审计链头初始化失败');
        }

        return new AuditChainHead($chainKey, (int) $row['head_seq'], $row['head_hash']);
    }
}
