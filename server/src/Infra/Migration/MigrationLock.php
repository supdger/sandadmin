<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Migration\Exception\MigrationBusyException;

/**
 * 迁移锁：PostgreSQL 用会话级 advisory lock，MySQL 用命名锁 GET_LOCK。
 * 两者都是会话级锁，连接断开自动释放；拿不到锁立即报错退出，不排队等待。
 */
final class MigrationLock
{
    private readonly int $key;
    private ?MigrationDialect $dialect = null;

    public function __construct(private readonly Connection $conn)
    {
        // 60 位以内的正数键，保证落在 bigint 正数域
        $this->key = (int) hexdec(substr(hash('sha256', 'sandadmin:migration-lock'), 0, 15));
    }

    public function key(): int
    {
        return $this->key;
    }

    /**
     * MySQL 命名锁全实例共享、上限 64 字符：拼库名做按库隔离，超长退化为哈希后缀。
     */
    public static function mysqlLockName(string $database): string
    {
        $prefix = 'sandadmin:migration-lock';
        if ($database === '') {
            return $prefix;
        }
        $candidate = $prefix . ':' . $database;
        if (strlen($candidate) <= 64) {
            return $candidate;
        }

        return $prefix . ':' . substr(hash('sha256', $database), 0, 16);
    }

    /**
     * @throws MigrationBusyException 锁被其他会话持有时
     */
    public function acquire(): void
    {
        $dialect = $this->dialect();
        if ($dialect === MigrationDialect::Mysql) {
            $this->acquireMysql();

            return;
        }
        $got = $this->conn->executeQuery(
            $dialect->lockAcquireSql(),
            ['key' => $this->key],
        )->fetchOne();
        if ($got !== true && $got !== 't' && $got !== 1 && $got !== '1') {
            throw new MigrationBusyException(
                '迁移锁被另一执行者持有，按约定不排队、直接退出。'
                . '确认没有并发迁移在跑后重试；残留锁可用 pg_advisory_unlock 人工释放。'
            );
        }
    }

    public function release(): void
    {
        $dialect = $this->dialect();
        if ($dialect === MigrationDialect::Mysql) {
            $this->conn->executeStatement(
                $dialect->lockReleaseSql(),
                ['name' => self::mysqlLockName($this->databaseName())],
            );

            return;
        }
        $this->conn->executeStatement(
            $dialect->lockReleaseSql(),
            ['key' => $this->key],
        );
    }

    /**
     * GET_LOCK(名称, 0)：0 秒超时，拿不到立即返回，不排队。
     */
    private function acquireMysql(): void
    {
        $name = self::mysqlLockName($this->databaseName());
        $got = $this->conn->executeQuery(
            MigrationDialect::Mysql->lockAcquireSql(),
            ['name' => $name],
        )->fetchOne();
        if ($got !== 1 && $got !== '1') {
            throw new MigrationBusyException(
                '迁移锁被另一执行者持有，按约定不排队、直接退出。'
                . '确认没有并发迁移在跑后重试；残留锁可用 IS_USED_LOCK 找到持有会话后 KILL 释放：'
                . "SELECT IS_USED_LOCK('{$name}')"
            );
        }
    }

    private function databaseName(): string
    {
        $database = $this->conn->getDatabase();

        return is_string($database) ? $database : '';
    }

    private function dialect(): MigrationDialect
    {
        return $this->dialect ??= MigrationDialect::fromConnection($this->conn);
    }
}
