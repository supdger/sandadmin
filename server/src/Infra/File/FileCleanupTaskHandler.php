<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\File;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Domain\File\FileException;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Task\TaskHandler;
use Sandadmin\Task\TaskProgress;
use Sandadmin\Task\TaskRun;

/**
 * cleanup.files 后台任务：清理已登记用途但当前无引用、上传满 30 天的附件。
 * 先用一行原子 UPDATE 把仍无引用的文件置为墓碑，再删对象；对象删除失败
 * 宁可留下孤儿对象，也不能在引用登记竞态中先删字节造成在线文件断裂。
 */
final class FileCleanupTaskHandler implements TaskHandler
{
    private const BATCH_SIZE = 100;

    private const UNUSED_AFTER_DAYS = 30;

    private readonly SqlDialect $dialect;

    public function __construct(
        private readonly \PDO $pdo,
        private readonly ?string $storageRoot,
    ) {
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->dialect = SqlDialect::fromPdo($pdo);
    }

    /**
     * @return array{scanned: int, deleted: int, failed: int}
     */
    public function handle(TaskRun $task, TaskProgress $progress): array
    {
        if ($this->storageRoot === null || $this->storageRoot === '') {
            throw FileException::internal(ErrorText::detail('file_cleanup_storage_unavailable'));
        }
        $storage = LocalFileStorage::open($this->storageRoot, null);
        $cutoff = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->modify('-' . self::UNUSED_AFTER_DAYS . ' days');
        $scanned = 0;
        $deleted = 0;
        $failed = 0;
        while (true) {
            $candidates = $this->loadCandidates($cutoff, self::BATCH_SIZE);
            if ($candidates === []) {
                break;
            }
            $advanced = false;
            foreach ($candidates as $candidate) {
                $scanned++;
                try {
                    if ($this->markDeletedIfUnused($candidate['id'])) {
                        $storage->delete($candidate['storage_key']);
                        $deleted++;
                        $advanced = true;
                    }
                } catch (\Throwable $error) {
                    $failed++;
                    error_log('file cleanup failed file_id=' . $candidate['id'] . ' ' . $error::class . ': ' . $error->getMessage());
                }
            }
            $progress->report(ErrorText::detail('task_stage_running'), 50);
            if (!$advanced || count($candidates) < self::BATCH_SIZE) {
                break;
            }
        }

        if ($failed > 0) {
            throw FileException::internal(ErrorText::detail('file_cleanup_partial_failed'));
        }

        return ['scanned' => $scanned, 'deleted' => $deleted, 'failed' => 0];
    }

    /**
     * @return list<array{id: int, storage_key: string}>
     */
    private function loadCandidates(\DateTimeImmutable $cutoff, int $limit): array
    {
        $statement = $this->pdo->prepare(
            'SELECT f.id, f.storage_key FROM sand_system_file f'
            . " WHERE f.purpose = 'attachment' AND f.delete_time IS NULL AND f.usage_tracked = :tracked"
            . ' AND f.create_time <= :cutoff'
            . ' AND NOT EXISTS (SELECT 1 FROM sand_system_file_usage u WHERE u.file_id = f.id)'
            . ' AND NOT EXISTS (SELECT 1 FROM sand_system_user avatar_owner WHERE avatar_owner.avatar_file_id = f.id)'
            . ' ORDER BY f.id LIMIT ' . max(1, $limit)
        );
        $statement->execute([
            'tracked' => $this->dialect->booleanValue(true),
            'cutoff' => $this->dialect->formatTime($cutoff),
        ]);
        $rows = $statement->fetchAll();
        $candidates = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_numeric($row['id'] ?? null) || !is_string($row['storage_key'] ?? null)) {
                throw FileException::internal(ErrorText::detail('file_cleanup_candidates_invalid'));
            }
            $candidates[] = ['id' => (int) $row['id'], 'storage_key' => $row['storage_key']];
        }

        return $candidates;
    }

    /**
     * 原子抢占删除资格：引用方在事务内先锁未删文件行再写引用，
     * 因此这里要么等到引用提交后放弃，要么先立墓碑让后续引用验证失败。
     */
    private function markDeletedIfUnused(int $id): bool
    {
        $now = $this->dialect->formatTime(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $statement = $this->pdo->prepare(
            'UPDATE sand_system_file SET delete_time = :delete_time, update_time = :update_time'
            . ' WHERE id = :id AND delete_time IS NULL'
            . ' AND NOT EXISTS (SELECT 1 FROM sand_system_file_usage u WHERE u.file_id = sand_system_file.id)'
            . ' AND NOT EXISTS (SELECT 1 FROM sand_system_user avatar_owner WHERE avatar_owner.avatar_file_id = sand_system_file.id)'
        );
        $statement->execute(['delete_time' => $now, 'update_time' => $now, 'id' => $id]);

        return $statement->rowCount() > 0;
    }
}
