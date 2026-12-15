<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Audit;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Sandadmin\Domain\Audit\AuditChainCheckpoint;
use Sandadmin\Domain\Audit\AuditCheckpointStoreInterface;

/**
 * 可信检查点 DBAL 存储。表与链头账本分离，保存时同事务按行锁重读并只许
 * 单调前进；调用方可以把本对象接到独立连接/独立库或更高权限存储上。
 */
final readonly class DbalCheckpointStore implements AuditCheckpointStoreInterface
{
    public const TABLE = 'sand_system_audit_checkpoint';

    public function __construct(private Connection $connection)
    {
    }

    public function checkpoint(string $chainKey): ?AuditChainCheckpoint
    {
        $row = $this->connection->fetchAssociative(
            'SELECT chain_key, chain_seq, chain_hash FROM ' . self::TABLE . ' WHERE chain_key = ?',
            [$chainKey],
        );
        if ($row === false) {
            return null;
        }
        if (!is_numeric($row['chain_seq'] ?? null) || !is_string($row['chain_hash'] ?? null)) {
            throw new AuditStorageException('审计可信检查点字段形状非法');
        }

        return new AuditChainCheckpoint($chainKey, (int) $row['chain_seq'], $row['chain_hash']);
    }

    public function saveCheckpoint(AuditChainCheckpoint $checkpoint): void
    {
        if ($this->connection->isTransactionActive()) {
            throw new AuditStorageException('审计检查点连接必须独立，拒绝随外层事务提交');
        }
        $retriedInsertRace = false;
        while (true) {
            try {
                $this->saveOnce($checkpoint);

                return;
            } catch (AuditStorageException $error) {
                // 两个校验器同时为首条检查点 INSERT 时，唯一键冲突不是链违规；
                // 回滚空事务后在行锁下重读，再按单调规则决出结果。
                if (!$retriedInsertRace && $error->getPrevious() instanceof UniqueConstraintViolationException) {
                    $retriedInsertRace = true;
                    continue;
                }
                throw $error;
            }
        }
    }

    private function withPostgresUtcOffset(string $time): string
    {
        // timestamptz 会按会话 TimeZone 解释无偏移文本；显式 UTC 才不依赖部署时区。
        return $this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? $time . '+00' : $time;
    }

    private function saveOnce(AuditChainCheckpoint $checkpoint): void
    {
        $this->connection->beginTransaction();
        try {
            $sql = 'SELECT chain_seq, chain_hash FROM ' . self::TABLE . ' WHERE chain_key = ?';
            $platform = $this->connection->getDatabasePlatform();
            if ($platform instanceof AbstractMySQLPlatform || $platform instanceof PostgreSQLPlatform) {
                $sql .= ' FOR UPDATE';
            }
            $row = $this->connection->fetchAssociative($sql, [$checkpoint->chainKey]);
            if ($row === false) {
                $this->connection->insert(self::TABLE, [
                    'chain_key' => $checkpoint->chainKey,
                    'chain_seq' => $checkpoint->sequence,
                    'chain_hash' => $checkpoint->hash,
                    'verify_time' => $this->withPostgresUtcOffset(gmdate('Y-m-d H:i:s.u')),
                ]);
            } else {
                if (!is_numeric($row['chain_seq'] ?? null) || !is_string($row['chain_hash'] ?? null)) {
                    throw new AuditStorageException('审计可信检查点字段形状非法');
                }
                $existingSequence = (int) $row['chain_seq'];
                $existingHash = $row['chain_hash'];
                if ($existingSequence === $checkpoint->sequence && !hash_equals($existingHash, $checkpoint->hash)) {
                    throw new AuditStorageException('审计可信检查点同序号哈希冲突');
                }
                if ($checkpoint->sequence > $existingSequence) {
                    $this->connection->update(self::TABLE, [
                        'chain_seq' => $checkpoint->sequence,
                        'chain_hash' => $checkpoint->hash,
                        'verify_time' => $this->withPostgresUtcOffset(gmdate('Y-m-d H:i:s.u')),
                    ], [
                        'chain_key' => $checkpoint->chainKey,
                    ]);
                }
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
            if ($error instanceof AuditStorageException) {
                throw $error;
            }
            throw new AuditStorageException('审计可信检查点保存失败', 0, $error);
        }
    }
}
