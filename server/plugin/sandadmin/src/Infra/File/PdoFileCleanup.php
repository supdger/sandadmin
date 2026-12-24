<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\File;

use Sandadmin\Domain\File\FileException;
use Sandadmin\Infra\Db\SqlDialect;

/** cleanup.files 执行体的文件候选读取与墓碑写入；表结构只来自迁移。 */
final class PdoFileCleanup
{
    private const BATCH_LIMIT = 500;

    private readonly SqlDialect $dialect;

    public function __construct(private readonly \PDO $pdo)
    {
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->dialect = SqlDialect::fromPdo($pdo);
    }

    /**
     * @return list<array{id: int, storage_key: string, size_bytes: int, tombstoned: bool}>
     */
    public function candidates(\DateTimeImmutable $cutoff, int $afterId): array
    {
        $tracked = $this->dialect->isMysql() ? 'usage_tracked = 1' : 'usage_tracked';
        $statement = $this->pdo->prepare(
            'SELECT id, storage_key, size_bytes, delete_time FROM sand_system_file f'
            . ' WHERE f.id > :after_id AND (delete_time IS NOT NULL OR ('
            . "purpose = 'attachment' AND " . $tracked . ' AND create_time <= :cutoff'
            . ' AND NOT EXISTS (SELECT 1 FROM sand_system_file_usage u WHERE u.file_id = f.id)'
            . ')) ORDER BY f.id LIMIT ' . self::BATCH_LIMIT
        );
        $statement->execute([
            'cutoff' => $this->dialect->formatTime($cutoff),
            'after_id' => $afterId,
        ]);
        $rows = $statement->fetchAll();
        $candidates = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw FileException::internal('文件元数据读取失败');
            }
            $id = $row['id'] ?? null;
            $storageKey = $row['storage_key'] ?? null;
            $size = $row['size_bytes'] ?? null;
            if (!is_numeric($id) || !is_string($storageKey) || !is_numeric($size)) {
                throw FileException::internal('文件元数据损坏');
            }
            $candidates[] = [
                'id' => (int) $id,
                'storage_key' => $storageKey,
                'size_bytes' => (int) $size,
                'tombstoned' => ($row['delete_time'] ?? null) !== null,
            ];
        }

        return $candidates;
    }

    /** 行锁内复核资格后立墓碑；并发登记用途的行会被跳过，磁盘对象留到后续清理。 */
    public function retireActiveFile(int $id, \DateTimeImmutable $cutoff): bool
    {
        $this->pdo->beginTransaction();
        try {
            $select = $this->pdo->prepare(
                'SELECT id FROM sand_system_file WHERE id = :id FOR UPDATE'
            );
            $select->execute(['id' => $id]);
            if ($select->fetch() === false) {
                $this->pdo->commit();

                return false;
            }
            $tracked = $this->dialect->isMysql() ? 'usage_tracked = 1' : 'usage_tracked';
            $update = $this->pdo->prepare(
                'UPDATE sand_system_file f SET delete_time = CURRENT_TIMESTAMP, update_time = CURRENT_TIMESTAMP'
                . ' WHERE id = :id AND delete_time IS NULL'
                . " AND purpose = 'attachment' AND " . $tracked . ' AND create_time <= :cutoff'
                . ' AND NOT EXISTS (SELECT 1 FROM sand_system_file_usage u WHERE u.file_id = f.id)'
            );
            $update->execute(['id' => $id, 'cutoff' => $this->dialect->formatTime($cutoff)]);
            $retired = $update->rowCount() === 1;
            $this->pdo->commit();

            return $retired;
        } catch (\Throwable $error) {
            try {
                $this->pdo->rollBack();
            } catch (\Throwable) {
                // 回滚失败不掩盖原始异常
            }
            throw $error;
        }
    }
}
