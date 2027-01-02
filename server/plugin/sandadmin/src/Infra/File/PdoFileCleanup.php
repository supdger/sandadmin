<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\File;

use Sandadmin\Domain\File\FileException;
use Sandadmin\Infra\Db\SqlDialect;

/**
 * 文件清理的候选读取与墓碑写入。可清理的只有登记过用途、现已无引用、超过期限的附件；
 * 用户头像和安装包直接存文件编号，不写引用行，必须单独排除。
 */
final class PdoFileCleanup
{
    private const BATCH_LIMIT = 500;

    private const UNREFERENCED = 'NOT EXISTS (SELECT 1 FROM sand_system_file_usage u WHERE u.file_id = f.id)'
        . ' AND NOT EXISTS (SELECT 1 FROM sand_system_user a WHERE a.avatar_file_id = f.id)'
        . ' AND NOT EXISTS (SELECT 1 FROM sand_system_lifecycle_request r WHERE r.package_file_id = f.id)';

    private readonly SqlDialect $dialect;

    public function __construct(private readonly \PDO $pdo)
    {
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->dialect = SqlDialect::fromPdo($pdo);
    }

    /**
     * 已立墓碑的行也返回：删除文件时磁盘对象可能没删掉，由清理任务补删。
     *
     * @return list<array{id: int, storage_key: string, size_bytes: int, tombstoned: bool}>
     */
    public function candidates(\DateTimeImmutable $cutoff, int $afterId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT f.id, f.storage_key, f.size_bytes, f.delete_time FROM sand_system_file f'
            . ' WHERE f.id > :after_id AND (f.delete_time IS NOT NULL OR (' . $this->expiredSql() . '))'
            . ' ORDER BY f.id LIMIT ' . self::BATCH_LIMIT
        );
        $statement->execute([
            'after_id' => $afterId,
            'cutoff' => $this->dialect->formatTime($cutoff),
        ]);
        $candidates = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $id = is_array($row) ? $row['id'] ?? null : null;
            $storageKey = is_array($row) ? $row['storage_key'] ?? null : null;
            $size = is_array($row) ? $row['size_bytes'] ?? null : null;
            if (!is_array($row) || !is_numeric($id) || !is_string($storageKey) || !is_numeric($size)) {
                throw FileException::internal('文件元数据读取失败');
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

    /** 先锁行再复核：并发登记引用会持有该行的外键锁，等它提交后再判断，不会误删刚被引用的文件。 */
    public function retire(int $id, \DateTimeImmutable $cutoff): bool
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('SELECT id FROM sand_system_file WHERE id = :id FOR UPDATE')->execute(['id' => $id]);
            $update = $this->pdo->prepare(
                'UPDATE sand_system_file AS f SET delete_time = CURRENT_TIMESTAMP, update_time = CURRENT_TIMESTAMP'
                . ' WHERE f.id = :id AND f.delete_time IS NULL AND ' . $this->expiredSql()
            );
            $update->execute(['id' => $id, 'cutoff' => $this->dialect->formatTime($cutoff)]);
            $retired = $update->rowCount() === 1;
            $this->pdo->commit();

            return $retired;
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    private function expiredSql(): string
    {
        return "f.purpose = 'attachment' AND f.usage_tracked = " . $this->dialect->booleanLiteral(true)
            . ' AND f.create_time <= :cutoff AND ' . self::UNREFERENCED;
    }
}
