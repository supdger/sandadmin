<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Migration;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Migration\MigrationLock;

/**
 * MySQL 命名锁的锁名派生：稳定、按库隔离、不超 64 字符上限。
 */
final class MigrationLockNameTest extends TestCase
{
    public function testLockNameContainsDatabase(): void
    {
        self::assertSame(
            'sandadmin:migration-lock:sandadmin',
            MigrationLock::mysqlLockName('sandadmin'),
        );
    }

    public function testLockNameIsStable(): void
    {
        self::assertSame(
            MigrationLock::mysqlLockName('sandadmin'),
            MigrationLock::mysqlLockName('sandadmin'),
        );
    }

    public function testLockNameDiffersPerDatabase(): void
    {
        self::assertNotSame(
            MigrationLock::mysqlLockName('alpha'),
            MigrationLock::mysqlLockName('beta'),
        );
    }

    public function testLongDatabaseNameFallsBackToHashWithinLimit(): void
    {
        $name = MigrationLock::mysqlLockName(str_repeat('a', 100));
        self::assertLessThanOrEqual(64, strlen($name));
        self::assertStringStartsWith('sandadmin:migration-lock:', $name);
        // 超长库名退化哈希后仍然按库隔离
        self::assertNotSame(
            $name,
            MigrationLock::mysqlLockName(str_repeat('b', 100)),
        );
    }

    public function testEmptyDatabaseUsesBarePrefix(): void
    {
        self::assertSame('sandadmin:migration-lock', MigrationLock::mysqlLockName(''));
        self::assertLessThanOrEqual(64, strlen(MigrationLock::mysqlLockName('')));
    }
}
