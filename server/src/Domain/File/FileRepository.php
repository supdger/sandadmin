<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\File;

/**
 * sand_system_file / sand_system_file_usage 的持久化端口。
 * 只读视图含 usage_state/usage_label/uploader_name 推出字段；
 * 软删除保留墓碑行，被引用信息不丢。
 */
interface FileRepository
{
    public function insert(FileDraft $draft): int;

    /** 未软删的文件（任意 purpose）；不存在或已删返回 null。 */
    public function findById(int $id): ?FileRecord;

    /** 按唯一存储键读取未软删文件；用于分片完成重试的幂等恢复。 */
    public function findByStorageKey(string $storageKey): ?FileRecord;

    public function search(FileQuery $query): FilePage;

    /** 置 delete_time；只影响未删除行，返回是否真的更新了一行。 */
    public function softDelete(int $id): bool;

    /** 物理回收未发布且未被引用的文件行；存储键不匹配或已有引用时返回 false。 */
    public function removeUnreferenced(int $id, string $storageKey): bool;

    /** 条件更新存储键；并发已改成其他键时返回 false，由调用方复核目标键。 */
    public function updateStorageKey(int $id, string $fromKey, string $toKey): bool;

    /** @return list<FileUsage> */
    public function usagesFor(int $fileId): array;

    /** 幂等登记：同 (file_id, subject_type, subject_id) 重复写入直接忽略。 */
    public function addUsage(FileUsage $usage): void;

    public function removeUsage(FileUsage $usage): void;

    /**
     * 在同一事务内执行 $work；$work 抛错整体回滚。
     * 已在事务中时直接执行（并入外层事务）。
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function transaction(callable $work): mixed;
}
