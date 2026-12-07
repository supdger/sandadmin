<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Migration;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Migration\Exception\MigrationException;
use Sandadmin\Infra\Migration\MigrationCommand;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationRunner;

/**
 * 迁移目录按平台选择（PG 用根部、MySQL 用 mysql/ 子目录）
 * 与 MySQL 失败文案（写明隐式提交、不暗示整体回滚）。
 */
final class MigrationCommandDirTest extends TestCase
{
    public function testPostgresKeepsBaseDir(): void
    {
        self::assertSame(
            '/tmp/whatever',
            MigrationCommand::resolveMigrationsDir('/tmp/whatever', MigrationDialect::Postgres),
        );
    }

    public function testMysqlUsesMysqlSubdirWhenPresent(): void
    {
        $base = $this->scratchDir();
        mkdir($base . '/mysql');
        self::assertSame(
            $base . '/mysql',
            MigrationCommand::resolveMigrationsDir($base, MigrationDialect::Mysql),
        );
    }

    public function testMysqlWithoutSubdirFailsClearly(): void
    {
        $base = $this->scratchDir();
        $this->expectException(MigrationException::class);
        $this->expectExceptionMessage('mysql');
        MigrationCommand::resolveMigrationsDir($base, MigrationDialect::Mysql);
    }

    public function testRealRepoMysqlDirResolves(): void
    {
        $base = dirname(__DIR__, 4) . '/database/migrations';
        $resolved = MigrationCommand::resolveMigrationsDir($base, MigrationDialect::Mysql);
        self::assertSame($base . '/mysql', $resolved);
        self::assertDirectoryExists($resolved);
    }

    public function testMysqlFailureMessageStatesImplicitCommit(): void
    {
        $message = MigrationRunner::mysqlFailureMessage('迁移', '0007_x.sql', 'boom');
        self::assertStringContainsString('隐式提交', $message);
        self::assertStringContainsString('半成品', $message);
        self::assertStringContainsString('failed', $message);
        self::assertStringContainsString('人工恢复', $message);
        self::assertStringContainsString('boom', $message);
        // 不许暗示已整体回滚
        self::assertStringNotContainsString('整体回滚', $message);
    }

    public function testProductionRejectsDsnAndDownBeforeConnecting(): void
    {
        $previous = getenv('APP_ENV');
        putenv('APP_ENV=production');
        try {
            $root = dirname(__DIR__, 4);
            self::assertSame(2, MigrationCommand::main([
                'migrate',
                'status',
                '--dsn=pgsql://u:p@db.example:5432/app',
            ], $root));
            self::assertSame(2, MigrationCommand::main([
                'migrate',
                'down',
                '--connection=default',
                '--to=0001',
                '--recovery-point=test',
            ], $root));
        } finally {
            putenv($previous === false ? 'APP_ENV' : 'APP_ENV=' . $previous);
        }
    }

    private function scratchDir(): string
    {
        $dir = sys_get_temp_dir() . '/sand_migration_dir_test_' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);

        return $dir;
    }
}
