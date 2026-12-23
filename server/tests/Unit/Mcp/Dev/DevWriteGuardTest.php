<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Tests\Unit\Mcp\Dev;

use App\Mcp\Dev\DevWriteGuard;
use App\Mcp\Dev\WriteGuardException;
use PHPUnit\Framework\TestCase;

/** 生成区边界、人工修改防覆盖与哈希账本。 */
final class DevWriteGuardTest extends TestCase
{
    /** @var list<string> */
    private array $temporaryDirectories = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryDirectories as $directory) {
            $this->removeDirectory($directory);
        }
        $this->temporaryDirectories = [];
    }

    public function testManualZoneIsRejectedDuringRegistration(): void
    {
        [$root, $state] = $this->fixture();
        $guard = new DevWriteGuard($root, $state);
        try {
            $guard->registerExecution('bp-manual', ['server/app/functions.php'], 'tester');
            self::fail('手写区目标应在登记阶段被拒绝');
        } catch (WriteGuardException $error) {
            self::assertSame('WRITE_OUTSIDE_GENERATED_ZONE', $error->errorCode);
            self::assertSame('server/app/functions.php', $error->details['path'] ?? null);
        }
    }

    public function testSuccessfulWritePersistsLedger(): void
    {
        [$root, $state] = $this->fixture();
        $guard = new DevWriteGuard($root, $state);
        $path = 'server/plugin/sandadmin/src/Contract/Generated/ExampleRegistry.php';
        $registration = $guard->registerExecution('bp-ok', [$path], 'tester');
        $result = $guard->writeFile($registration['execution_id'], $path, "<?php\n// generated\n");

        self::assertSame($path, $result['path']);
        self::assertSame(hash('sha256', "<?php\n// generated\n"), $result['sha256']);
        self::assertFileExists($root . '/' . $path);
        $ledger = json_decode((string) file_get_contents($state . '/write-ledger.json'), true);
        self::assertIsArray($ledger);
        $files = $ledger['files'] ?? null;
        self::assertIsArray($files);
        $entry = $files[$path] ?? null;
        self::assertIsArray($entry);
        self::assertSame($result['sha256'], $entry['sha256'] ?? null);
    }

    public function testManualModificationAfterGenerationAbortsOverwriteWithDiffPath(): void
    {
        [$root, $state] = $this->fixture();
        $guard = new DevWriteGuard($root, $state);
        $path = 'server/plugin/sandadmin/src/Contract/Generated/ExampleRegistry.php';
        $first = $guard->registerExecution('bp-first', [$path], 'tester');
        $guard->writeFile($first['execution_id'], $path, "<?php\n// generated v1\n");

        file_put_contents($root . '/' . $path, "<?php\n// human edit\n");
        $second = $guard->registerExecution('bp-second', [$path], 'tester');
        try {
            $guard->writeFile($second['execution_id'], $path, "<?php\n// generated v2\n");
            self::fail('人工修改后应中止覆盖');
        } catch (WriteGuardException $error) {
            self::assertSame('WRITE_MANUAL_MODIFICATION_DETECTED', $error->errorCode);
            $diffFile = $error->details['diff_file'] ?? null;
            self::assertIsString($diffFile);
            self::assertFileExists($diffFile);
            $report = file_get_contents($diffFile);
            self::assertIsString($report);
            self::assertStringContainsString('human edit', $report);
            self::assertStringContainsString('不要强制覆盖', $report);
        }
        self::assertSame("<?php\n// human edit\n", file_get_contents($root . '/' . $path));
    }

    public function testModificationBetweenRegistrationAndWriteAborts(): void
    {
        [$root, $state] = $this->fixture();
        $guard = new DevWriteGuard($root, $state);
        $path = 'server/plugin/sandadmin/src/Contract/Generated/ExampleRegistry.php';
        mkdir(dirname($root . '/' . $path), 0775, true);
        file_put_contents($root . '/' . $path, "<?php\n// original generated\n");
        $registration = $guard->registerExecution('bp-race', [$path], 'tester');
        file_put_contents($root . '/' . $path, "<?php\n// modified by human\n");

        try {
            $guard->writeFile($registration['execution_id'], $path, "<?php\n// replacement\n");
            self::fail('登记后修改应中止覆盖');
        } catch (WriteGuardException $error) {
            self::assertSame('WRITE_MANUAL_MODIFICATION_DETECTED', $error->errorCode);
            self::assertArrayHasKey('diff_file', $error->details);
        }
    }

    public function testExistingMigrationIsImmutableAndNewMigrationUsesNamespaceLock(): void
    {
        [$root, $state] = $this->fixture();
        $guard = new DevWriteGuard($root, $state);
        $migration = 'server/plugin/sandadmin/database/migrations/0001_create_example.sql';
        mkdir(dirname($root . '/' . $migration), 0775, true);
        file_put_contents($root . '/' . $migration, "CREATE TABLE example (id int);\n");
        $registration = $guard->registerExecution('bp-migration', [$migration], 'tester');

        try {
            $guard->writeFile($registration['execution_id'], $migration, "CREATE TABLE changed (id int);\n");
            self::fail('已有迁移不可覆盖');
        } catch (WriteGuardException $error) {
            self::assertSame('WRITE_MIGRATION_IMMUTABLE', $error->errorCode);
        }

        $nextMigration = 'server/plugin/sandadmin/database/migrations/0002_create_example.sql';
        $nextRegistration = $guard->registerExecution('bp-migration-new', [$nextMigration], 'tester');
        $result = $guard->writeFile($nextRegistration['execution_id'], $nextMigration, "CREATE TABLE example (id int);\n");
        self::assertSame($nextMigration, $result['path']);
    }

    /** @return array{0: string, 1: string} */
    private function fixture(): array
    {
        $root = $this->temporaryDirectory();
        $state = $root . '/.sand-dev-mcp';

        return [$root, $state];
    }

    private function temporaryDirectory(): string
    {
        $directory = sys_get_temp_dir() . '/sand-dev-guard-test-' . bin2hex(random_bytes(6));
        mkdir($directory, 0775, true);
        $this->temporaryDirectories[] = $directory;

        return $directory;
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($directory);
    }
}
