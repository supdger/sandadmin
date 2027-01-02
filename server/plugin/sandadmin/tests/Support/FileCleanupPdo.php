<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

/** 内存 SQLite 冒充 MySQL 跑文件清理 SQL；行锁语法 SQLite 不认，去掉后执行，锁行为由集成测试覆盖。 */
final class FileCleanupPdo extends \PDO
{
    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        $this->exec(
            'CREATE TABLE sand_system_file (id integer primary key, storage_key text, size_bytes integer,'
            . ' purpose text, usage_tracked integer, create_time text, update_time text, delete_time text)'
        );
        $this->exec('CREATE TABLE sand_system_file_usage (file_id integer)');
        $this->exec('CREATE TABLE sand_system_user (avatar_file_id integer)');
        $this->exec('CREATE TABLE sand_system_lifecycle_request (package_file_id integer)');
    }

    /** @param array<array-key, mixed> $options */
    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        return parent::prepare(str_replace(' FOR UPDATE', '', $query), $options);
    }

    public function getAttribute(int $attribute): mixed
    {
        return match ($attribute) {
            \PDO::ATTR_DRIVER_NAME => 'mysql',
            \PDO::ATTR_SERVER_VERSION => '8.4.0',
            default => parent::getAttribute($attribute),
        };
    }

    public function addFile(
        int $id,
        string $storageKey,
        string $createTime = '2000-01-01 00:00:00',
        bool $usageTracked = true,
        ?string $deleteTime = null,
        string $purpose = 'attachment',
    ): void {
        $statement = $this->prepare(
            'INSERT INTO sand_system_file (id, storage_key, size_bytes, purpose, usage_tracked, create_time, delete_time)'
            . ' VALUES (?, ?, 10, ?, ?, ?, ?)'
        );
        if ($statement === false) {
            throw new \RuntimeException('测试文件写入失败');
        }
        $statement->execute([$id, $storageKey, $purpose, $usageTracked ? 1 : 0, $createTime, $deleteTime]);
    }

    /** @return list<int> 未立墓碑的文件编号 */
    public function activeIds(): array
    {
        $statement = $this->query('SELECT id FROM sand_system_file WHERE delete_time IS NULL ORDER BY id');
        if ($statement === false) {
            throw new \RuntimeException('测试文件读取失败');
        }
        $ids = [];
        foreach ($statement->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $ids[] = is_numeric($id) ? (int) $id : 0;
        }

        return $ids;
    }
}
