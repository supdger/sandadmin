<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Audit;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Types;
use Sandadmin\Domain\Audit\AuditChainHasher;
use Sandadmin\Domain\Audit\AuditConsistentReaderInterface;
use Sandadmin\Domain\Audit\AuditChainHead;
use Sandadmin\Domain\Audit\AuditChainReaderInterface;
use Sandadmin\Domain\Audit\AuditChainRecord;
use Sandadmin\Domain\Audit\AuditCanonicalJson;
use Sandadmin\Domain\Audit\AuditEvent;
use Sandadmin\Domain\Audit\AuditEventSinkInterface;

/**
 * DBAL 审计事件库。每批在独立连接的短事务内：锁链头 → 逐条接前序哈希 →
 * 追加事件 → 推进链头 → 提交；方法返回即代表已持久提交。审计连接绝不参与
 * 外层业务事务，避免缓冲误把未提交保存点当成持久确认。多 worker 并发由链头
 * 行锁串行化，进程内存绝不保存链状态。
 */
final readonly class DbalAuditStore implements AuditEventSinkInterface, AuditChainReaderInterface, AuditConsistentReaderInterface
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
        if ($this->connection->isTransactionActive()) {
            throw new AuditStorageException('审计库连接必须独立于外层业务事务，拒绝把未提交保存点当作持久确认');
        }
        try {
            $this->connection->beginTransaction();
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
                    'update_time' => $this->withPostgresUtcOffset(gmdate('Y-m-d H:i:s.u')),
                ], [
                    'chain_key' => $chainKey,
                ]);
            }
            $this->connection->commit();
        } catch (\Throwable $error) {
            if ($this->connection->isTransactionActive()) {
                try {
                    $this->connection->rollBack();
                } catch (\Throwable) {
                    // 保留原始写失败，不用回滚次生错误覆盖。
                }
            }
            if ($this->connection->isTransactionActive()) {
                // 正常一级事务回滚总会清空 DBAL 计数；异常残留时拆掉包装，
                // 下一批在批次边界重建驱动连接，不能把坏事务状态带进重试。
                $this->connection->close();
            }
            if ($error instanceof \InvalidArgumentException || $error instanceof AuditStorageException) {
                throw $error;
            }
            throw new AuditStorageException('审计事件批量写入失败', 0, $error);
        }
    }


    public function consistentRead(\Closure $read): mixed
    {
        if ($this->connection->isTransactionActive()) {
            throw new AuditStorageException('审计链一致读不能复用外层写事务');
        }
        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            $this->connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
        $this->connection->beginTransaction();
        try {
            if ($platform instanceof PostgreSQLPlatform) {
                $this->connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }
            $result = $read->__invoke();
            $this->connection->commit();

            return $result;
        } catch (\Throwable $error) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            throw $error;
        }
    }

    public function chainRecords(string $chainKey, int $afterSequence = 0, ?int $throughSequence = null, int $limit = 500): array
    {
        if ($afterSequence < 0 || ($throughSequence !== null && $throughSequence < $afterSequence) || $limit < 1 || $limit > 1000) {
            throw new \InvalidArgumentException('审计链游标参数非法');
        }
        $orgId = self::chainOrgId($chainKey);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, chain_seq, event_kind, action, summary, actor_type, actor_id, actor_name, org_id, trace_id, ip, resource_type, resource_id, resource_label, succeeded, error_code, changes, metadata, payload, event_time, previous_hash, entry_hash FROM sand_system_audit_event WHERE chain_key = ? AND chain_seq > ? AND chain_seq <= ? AND org_id = ? ORDER BY chain_seq ASC LIMIT ?',
            [$chainKey, $afterSequence, $throughSequence ?? PHP_INT_MAX, $orgId, $limit],
            [ParameterType::STRING, ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::INTEGER],
        );
        $records = [];
        foreach ($rows as $row) {
            $sequence = self::requiredInt($row, 'chain_seq');
            $previousHash = self::requiredString($row, 'previous_hash');
            $entryHash = self::requiredString($row, 'entry_hash');
            $payload = self::requiredString($row, 'payload');
            $records[] = new AuditChainRecord(
                $sequence,
                $previousHash,
                $entryHash,
                $payload,
                self::displayCopy($row),
            );
        }

        return $records;
    }

    public function hasChainEventAfter(string $chainKey, int $sequence): bool
    {
        if ($sequence < 0) {
            throw new \InvalidArgumentException('审计链序号不能为负数');
        }
        $found = $this->connection->fetchOne(
            'SELECT chain_seq FROM ' . self::EVENT_TABLE . ' WHERE chain_key = ? AND chain_seq > ? ORDER BY chain_seq ASC LIMIT 1',
            [$chainKey, $sequence],
            [ParameterType::STRING, ParameterType::INTEGER],
        );

        return $found !== false;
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
        $eventTime = $this->withPostgresUtcOffset(
            $event->eventTime->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
        );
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
        // MySQL/PG 用同值 upsert 把“初始化”与“抢链头行锁”合成一个原子动作；
        // 并发 worker 只在同一行上排队，不能形成 INSERT IGNORE 后再加锁的死锁环。
        $sql = match (true) {
            $platform instanceof SQLitePlatform => 'INSERT OR IGNORE INTO ' . self::HEAD_TABLE . ' ' . $columns,
            $platform instanceof AbstractMySQLPlatform => 'INSERT INTO ' . self::HEAD_TABLE . ' ' . $columns
                . ' AS new ON DUPLICATE KEY UPDATE chain_key = new.chain_key',
            default => 'INSERT INTO ' . self::HEAD_TABLE . ' ' . $columns
                . ' ON CONFLICT (chain_key) DO UPDATE SET chain_key = excluded.chain_key',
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

    private function withPostgresUtcOffset(string $time): string
    {
        // timestamptz 会按会话 TimeZone 解释无偏移文本；显式 UTC 才不依赖部署时区。
        return $this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? $time . '+00' : $time;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function displayCopy(array $row): array
    {
        return [
            'action' => self::requiredString($row, 'action'),
            'actor' => [
                'id' => self::nullableString($row, 'actor_id'),
                'name' => self::requiredString($row, 'actor_name'),
                'type' => self::requiredString($row, 'actor_type'),
            ],
            'changes' => self::jsonValue($row, 'changes'),
            'error_code' => self::nullableString($row, 'error_code'),
            'event_time' => self::timeValue($row, 'event_time'),
            'id' => self::requiredString($row, 'id'),
            'ip' => self::nullableString($row, 'ip'),
            'kind' => self::requiredString($row, 'event_kind'),
            'metadata' => self::jsonValue($row, 'metadata'),
            'org_id' => self::requiredInt($row, 'org_id'),
            'resource' => [
                'id' => self::requiredString($row, 'resource_id'),
                'label' => self::requiredString($row, 'resource_label'),
                'type' => self::requiredString($row, 'resource_type'),
            ],
            'succeeded' => self::boolValue($row, 'succeeded'),
            'summary' => self::requiredString($row, 'summary'),
            'trace_id' => self::requiredString($row, 'trace_id'),
        ];
    }

    private static function chainOrgId(string $chainKey): int
    {
        if (preg_match('/^org:([1-9][0-9]{0,18})$/', $chainKey, $matches) !== 1) {
            throw new \InvalidArgumentException('审计链键必须携带组织号');
        }

        return (int) $matches[1];
    }

    /** @param array<string, mixed> $row */
    private static function requiredString(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value)) {
            return (string) $value;
        }
        throw new AuditStorageException('审计链记录字段形状非法');
    }

    /** @param array<string, mixed> $row */
    private static function nullableString(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;
        if ($value === null || is_string($value)) {
            return $value;
        }
        if (is_int($value)) {
            return (string) $value;
        }
        throw new AuditStorageException('审计链记录字段形状非法');
    }

    /** @param array<string, mixed> $row */
    private static function requiredInt(array $row, string $key): int
    {
        $value = $row[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }
        throw new AuditStorageException('审计链记录字段形状非法');
    }

    /** @param array<string, mixed> $row */
    private static function boolValue(array $row, string $key): bool
    {
        $value = $row[$key] ?? null;
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 0 || $value === 1) {
            return $value === 1;
        }
        if ($value === '0' || $value === '1') {
            return $value === '1';
        }
        throw new AuditStorageException('审计链记录布尔字段形状非法');
    }

    /**
     * @param array<string, mixed> $row
     * @return array<array-key, mixed>
     */
    private static function jsonValue(array $row, string $key): array
    {
        $value = $row[$key] ?? null;
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        throw new AuditStorageException('审计链记录 JSON 副本字段形状非法');
    }

    /** @param array<string, mixed> $row */
    private static function timeValue(array $row, string $key): string
    {
        $value = self::requiredString($row, $key);
        try {
            $time = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Exception $exception) {
            throw new AuditStorageException('审计链记录时间字段形状非法', 0, $exception);
        }

        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.u\\Z');
    }
}
