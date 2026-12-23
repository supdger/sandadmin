<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Tests\Unit\Mcp\Dev;

use App\Mcp\Dev\FileLock;
use App\Mcp\Dev\FileLockStore;
use App\Mcp\Dev\PathPolicy;
use App\Mcp\Dev\WriteGuardException;
use PHPUnit\Framework\TestCase;

/** 共享文件锁竞争。 */
final class FileLockTest extends TestCase
{
    public function testCompetingSharedFileLockIsRejectedAndReleasedLockCanBeReacquired(): void
    {
        $directory = sys_get_temp_dir() . '/sand-dev-lock-test-' . bin2hex(random_bytes(6));
        mkdir($directory, 0775, true);
        $locks = new FileLockStore($directory);
        $first = $locks->acquire('shared:server/plugin/sandadmin/config/route.generated.php');

        try {
            $locks->acquire('shared:server/plugin/sandadmin/config/route.generated.php');
            self::fail('同一路径的第二把锁应竞争失败');
        } catch (WriteGuardException $error) {
            self::assertSame('WRITE_LOCK_BUSY', $error->errorCode);
        }

        $first->release();
        $second = $locks->acquire('shared:server/plugin/sandadmin/config/route.generated.php');
        $second->release();

        foreach (glob($directory . '/*.lock') ?: [] as $file) {
            unlink($file);
        }
        rmdir($directory);
    }

    public function testSimilarTargetLockNamesDoNotCollide(): void
    {
        $directory = sys_get_temp_dir() . '/sand-dev-lock-test-' . bin2hex(random_bytes(6));
        mkdir($directory, 0775, true);
        $locks = new FileLockStore($directory);
        $first = $locks->acquire('target:server/plugin/sandadmin/src/Contract/Generated/Nested/Example.php');
        $second = $locks->acquire('target:server/plugin/sandadmin/src/Contract/Generated/Nested_Example.php');
        self::assertInstanceOf(FileLock::class, $first);
        self::assertInstanceOf(FileLock::class, $second);
        $first->release();
        $second->release();

        foreach (glob($directory . '/*.lock') ?: [] as $file) {
            unlink($file);
        }
        rmdir($directory);
    }

    public function testMigrationLockCoversWholeDialectNamespace(): void
    {
        self::assertSame(
            'migration:server/plugin/sandadmin/database/migrations/',
            PathPolicy::migrationLockName('server/plugin/sandadmin/database/migrations/0001_create_example.sql'),
        );
        self::assertSame(
            'migration:server/plugin/sandadmin/database/migrations/mysql/',
            PathPolicy::migrationLockName('server/plugin/sandadmin/database/migrations/mysql/0001_create_example.sql'),
        );
        self::assertNull(PathPolicy::migrationLockName('server/plugin/sandadmin/src/Contract/Generated/Example.php'));
    }
}
