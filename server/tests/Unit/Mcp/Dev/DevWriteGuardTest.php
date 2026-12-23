<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Tests\Unit\Mcp\Dev;

use App\Mcp\Dev\DevWriteGuard;
use App\Mcp\Dev\FileLockStore;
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

    public function testSameTargetLockContentionBacksOffWithoutWriting(): void
    {
        [$root, $state] = $this->fixture();
        $guard = new DevWriteGuard($root, $state);
        $path = 'server/plugin/sandadmin/src/Contract/Generated/LockContention.php';
        $registration = $guard->registerExecution('bp-lock-contention', [$path], 'tester');
        $blockingLock = (new FileLockStore($state . '/locks'))->acquire('target:' . $path);

        try {
            try {
                $guard->writeFile($registration['execution_id'], $path, "<?php\n// must not be written\n");
                self::fail('同目标锁争用应安全退避');
            } catch (WriteGuardException $error) {
                self::assertSame('WRITE_LOCK_BUSY', $error->errorCode);
            }
        } finally {
            $blockingLock->release();
        }
        self::assertFileDoesNotExist($root . '/' . $path);
    }

    public function testConcurrentWritesToDifferentTargetsPreserveEveryLedgerEntry(): void
    {
        [$root, $state] = $this->fixture();
        $guard = new DevWriteGuard($root, $state);
        $writes = [];
        foreach (['Alpha', 'Beta', 'Gamma', 'Delta', 'Epsilon', 'Zeta'] as $name) {
            $path = 'server/plugin/sandadmin/src/Contract/Generated/Concurrent' . $name . '.php';
            $registration = $guard->registerExecution('bp-different-' . $name, [$path], 'tester');
            $writes[] = [
                'execution_id' => $registration['execution_id'],
                'path' => $path,
                'content' => "<?php\n// generated " . $name . "\n",
            ];
        }

        $results = $this->runConcurrentWrites($root, $state, $writes);
        foreach ($results as $result) {
            self::assertTrue($result['ok'], (string) $result['code']);
        }
        $ledger = json_decode((string) file_get_contents($state . '/write-ledger.json'), true);
        self::assertIsArray($ledger);
        $files = $ledger['files'] ?? null;
        self::assertIsArray($files);
        foreach ($writes as $write) {
            self::assertArrayHasKey($write['path'], $files);
            $entry = $files[$write['path']] ?? null;
            self::assertIsArray($entry);
            self::assertSame(hash('sha256', $write['content']), $entry['sha256'] ?? null);
        }
    }

    public function testConcurrentWritesToSameTargetHaveOnlyOneWinnerAndNeverOverwrite(): void
    {
        [$root, $state] = $this->fixture();
        $guard = new DevWriteGuard($root, $state);
        $path = 'server/plugin/sandadmin/src/Contract/Generated/ConcurrentSame.php';
        $writes = [];
        foreach (range(0, 5) as $index) {
            $registration = $guard->registerExecution('bp-same-' . $index, [$path], 'tester');
            $writes[] = [
                'execution_id' => $registration['execution_id'],
                'path' => $path,
                'content' => "<?php\n// competing writer " . $index . "\n",
            ];
        }

        $results = $this->runConcurrentWrites($root, $state, $writes);
        $winnerIndexes = [];
        foreach ($results as $index => $result) {
            if ($result['ok']) {
                $winnerIndexes[] = $index;
                continue;
            }
            self::assertContains($result['code'], ['WRITE_LOCK_BUSY', 'WRITE_UNTRACKED_EXISTING_FILE']);
        }
        self::assertCount(1, $winnerIndexes);
        $winnerIndex = $winnerIndexes[0];
        self::assertSame($writes[$winnerIndex]['content'], file_get_contents($root . '/' . $path));
        $ledger = json_decode((string) file_get_contents($state . '/write-ledger.json'), true);
        self::assertIsArray($ledger);
        $files = $ledger['files'] ?? null;
        self::assertIsArray($files);
        $entry = $files[$path] ?? null;
        self::assertIsArray($entry);
        self::assertSame(hash('sha256', $writes[$winnerIndex]['content']), $entry['sha256'] ?? null);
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

    public function testExistingFileWithoutLedgerRecordIsNeverReregisteredOrOverwritten(): void
    {
        [$root, $state] = $this->fixture();
        $guard = new DevWriteGuard($root, $state);
        $path = 'server/plugin/sandadmin/src/Contract/Generated/ExampleRegistry.php';
        mkdir(dirname($root . '/' . $path), 0775, true);
        $original = "<?php\n// original human-owned file\n";
        file_put_contents($root . '/' . $path, $original);
        $registration = $guard->registerExecution('bp-missing-ledger', [$path], 'tester');

        try {
            $guard->writeFile($registration['execution_id'], $path, "<?php\n// replacement\n");
            self::fail('缺少可信账本记录的既有文件应拒写');
        } catch (WriteGuardException $error) {
            self::assertSame('WRITE_LEDGER_RECORD_MISSING', $error->errorCode);
        }
        self::assertSame($original, file_get_contents($root . '/' . $path));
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

    public function testGeneratedMarkerOutsidePublishedAllowlistIsRejectedAtRegistrationAndCommit(): void
    {
        [$root, $state] = $this->fixture();
        $guard = new DevWriteGuard($root, $state);
        $path = 'server/plugin/sandadmin/src/Service/Sneaky.generated.php';

        try {
            $guard->registerExecution('bp-outside-generated', [$path], 'tester');
            self::fail('允许清单外的生成标记文件应在登记阶段被拒绝');
        } catch (WriteGuardException $error) {
            self::assertSame('WRITE_OUTSIDE_GENERATED_ZONE', $error->errorCode);
        }

        $executionId = 'exec_20261223_000000_abcdef123456';
        mkdir($state . '/executions', 0775, true);
        $record = [
            'format_version' => 1,
            'execution_id' => $executionId,
            'planned_files' => [[
                'path' => $path,
                'kind' => 'generated',
                'preexisting_sha256' => null,
                'preexisting_device' => null,
                'preexisting_inode' => null,
                'preexisting_mtime' => null,
                'preexisting_size' => null,
            ]],
        ];
        file_put_contents($state . '/executions/' . $executionId . '.json', json_encode($record));
        try {
            $guard->writeFile($executionId, $path, "<?php\n// must not be written\n");
            self::fail('允许清单外的生成标记文件应在提交阶段被拒绝');
        } catch (WriteGuardException $error) {
            self::assertSame('WRITE_OUTSIDE_GENERATED_ZONE', $error->errorCode);
        }
        self::assertFileDoesNotExist($root . '/' . $path);
    }

    public function testPublishedGeneratedConfigAndMigrationSchemaContractRemainWritable(): void
    {
        [$root, $state] = $this->fixture();
        $guard = new DevWriteGuard($root, $state);
        $config = 'server/plugin/sandadmin/config/route.generated.php';
        $schema = 'server/plugin/sandadmin/database/migrations/mysql/schema-contract.json';
        $registration = $guard->registerExecution('bp-published-zone', [$config, $schema], 'tester');

        $guard->writeFile($registration['execution_id'], $config, "<?php\nreturn [];\n");
        $guard->writeFile($registration['execution_id'], $schema, "{\"tables\":[]}\n");

        self::assertFileExists($root . '/' . $config);
        self::assertFileExists($root . '/' . $schema);
    }

    public function testLegalMigrationUpgradeAndRollbackPairCanBeWrittenTogether(): void
    {
        [$root, $state] = $this->fixture();
        $guard = new DevWriteGuard($root, $state);
        $up = 'server/plugin/sandadmin/database/migrations/0001_create_example.sql';
        $down = 'server/plugin/sandadmin/database/migrations/0001_create_example.down.sql';
        $registration = $guard->registerExecution('bp-migration-pair', [$up, $down], 'tester');

        $guard->writeFile($registration['execution_id'], $down, "DROP TABLE example;\n");
        $guard->writeFile($registration['execution_id'], $up, "CREATE TABLE example (id int);\n");

        self::assertSame("DROP TABLE example;\n", file_get_contents($root . '/' . $down));
        self::assertSame("CREATE TABLE example (id int);\n", file_get_contents($root . '/' . $up));
    }

    public function testRollbackMigrationWithoutMatchingUpgradeIsRejected(): void
    {
        [$root, $state] = $this->fixture();
        $guard = new DevWriteGuard($root, $state);
        $down = 'server/plugin/sandadmin/database/migrations/0001_create_example.down.sql';
        $registration = $guard->registerExecution('bp-migration-orphan-down', [$down], 'tester');

        try {
            $guard->writeFile($registration['execution_id'], $down, "DROP TABLE example;\n");
            self::fail('没有配对升级文件的回退迁移应被拒绝');
        } catch (WriteGuardException $error) {
            self::assertSame('WRITE_MIGRATION_PAIR_MISSING', $error->errorCode);
        }
        self::assertFileDoesNotExist($root . '/' . $down);
    }

    public function testConcurrentSameVersionMigrationUpgradesHaveOnlyOneWinner(): void
    {
        [$root, $state] = $this->fixture();
        $guard = new DevWriteGuard($root, $state);
        $writes = [];
        foreach (['alpha', 'beta'] as $name) {
            $path = 'server/plugin/sandadmin/database/migrations/0001_create_' . $name . '.sql';
            $registration = $guard->registerExecution('bp-migration-conflict-' . $name, [$path], 'tester');
            $writes[] = [
                'execution_id' => $registration['execution_id'],
                'path' => $path,
                'content' => "CREATE TABLE " . $name . " (id int);\n",
            ];
        }

        $results = $this->runConcurrentWrites($root, $state, $writes);
        $winnerIndexes = [];
        foreach ($results as $index => $result) {
            if ($result['ok']) {
                $winnerIndexes[] = $index;
            } else {
                self::assertSame('WRITE_MIGRATION_VERSION_CONFLICT', $result['code']);
            }
        }

        self::assertCount(1, $winnerIndexes);
        $winnerIndex = $winnerIndexes[0];
        self::assertSame($writes[$winnerIndex]['content'], file_get_contents($root . '/' . $writes[$winnerIndex]['path']));
        self::assertFileDoesNotExist($root . '/' . $writes[1 - $winnerIndex]['path']);
    }

    public function testInvalidFormalMigrationNamesAreRejected(): void
    {
        [$root, $state] = $this->fixture();
        $guard = new DevWriteGuard($root, $state);
        foreach ([
            '0001create_example.sql',
            '0001_Create_example.sql',
            '0000_create_example.sql',
            '0001_create-example.sql',
            '0001_create_example.DOWN.sql',
        ] as $file) {
            $path = 'server/plugin/sandadmin/database/migrations/' . $file;
            try {
                $guard->registerExecution('bp-invalid-migration-' . $file, [$path], 'tester');
                self::fail('非法迁移命名应被拒绝：' . $file);
            } catch (WriteGuardException $error) {
                self::assertSame('WRITE_OUTSIDE_GENERATED_ZONE', $error->errorCode, $file);
            }
            self::assertFileDoesNotExist($root . '/' . $path);
        }
    }

    public function testSameContentReplacementAfterRegistrationIsDetectedByFileStat(): void
    {
        [$root, $state] = $this->fixture();
        $guard = new DevWriteGuard($root, $state);
        $path = 'server/plugin/sandadmin/src/Contract/Generated/StatGuarded.php';
        $content = "<?php\n// same bytes\n";
        $first = $guard->registerExecution('bp-stat-first', [$path], 'tester');
        $guard->writeFile($first['execution_id'], $path, $content);
        $second = $guard->registerExecution('bp-stat-second', [$path], 'tester');

        unlink($root . '/' . $path);
        file_put_contents($root . '/.inode-filler', 'filler');
        file_put_contents($root . '/' . $path, $content);
        touch($root . '/' . $path, time() + 2);
        try {
            $guard->writeFile($second['execution_id'], $path, "<?php\n// replacement\n");
            self::fail('同内容替换后的 inode/stat 变化应中止写入');
        } catch (WriteGuardException $error) {
            self::assertSame('WRITE_MANUAL_MODIFICATION_DETECTED', $error->errorCode);
            self::assertIsString($error->details['diff_file'] ?? null);
        }
        self::assertSame($content, file_get_contents($root . '/' . $path));
    }

    public function testParentDirectoryReplacementAfterRegistrationAbortsWriteWithDiff(): void
    {
        [$root, $state] = $this->fixture();
        $guard = new DevWriteGuard($root, $state);
        $path = 'server/plugin/sandadmin/src/Contract/Generated/ParentGuarded.php';
        $parent = dirname($root . '/' . $path);
        mkdir($parent, 0775, true);
        $registration = $guard->registerExecution('bp-parent-replaced', [$path], 'tester');

        rename($parent, $parent . '-moved');
        mkdir($parent, 0775, true);
        try {
            $guard->writeFile($registration['execution_id'], $path, "<?php\n// replacement\n");
            self::fail('父目录身份变化应中止写入');
        } catch (WriteGuardException $error) {
            self::assertSame('WRITE_PATH_BOUNDARY_CHANGED', $error->errorCode);
            $diffFile = $error->details['diff_file'] ?? null;
            self::assertIsString($diffFile);
            self::assertFileExists($diffFile);
        }
        self::assertFileDoesNotExist($root . '/' . $path);
    }

    public function testParentDirectoryAppearingAfterRegistrationAbortsWrite(): void
    {
        [$root, $state] = $this->fixture();
        $guard = new DevWriteGuard($root, $state);
        $path = 'server/plugin/sandadmin/src/Contract/Generated/AppearingParentGuarded.php';
        $parent = dirname($root . '/' . $path);
        $registration = $guard->registerExecution('bp-parent-appeared', [$path], 'tester');

        mkdir($parent, 0775, true);
        try {
            $guard->writeFile($registration['execution_id'], $path, "<?php\n// replacement\n");
            self::fail('登记后人工新增父目录应中止写入');
        } catch (WriteGuardException $error) {
            self::assertSame('WRITE_PATH_BOUNDARY_CHANGED', $error->errorCode);
            self::assertIsString($error->details['diff_file'] ?? null);
        }
        self::assertFileDoesNotExist($root . '/' . $path);
    }

    public function testParentDirectorySymlinkEscapeAbortsWriteWithoutTouchingOutsideTarget(): void
    {
        [$root, $state] = $this->fixture();
        $guard = new DevWriteGuard($root, $state);
        $path = 'server/plugin/sandadmin/src/Contract/Generated/SymlinkGuarded.php';
        $parent = dirname($root . '/' . $path);
        mkdir($parent, 0775, true);
        $registration = $guard->registerExecution('bp-parent-symlink', [$path], 'tester');

        $outside = $root . '/outside-generated';
        mkdir($outside, 0775, true);
        rename($parent, $parent . '-moved');
        self::assertTrue(symlink($outside, $parent));
        try {
            $guard->writeFile($registration['execution_id'], $path, "<?php\n// replacement\n");
            self::fail('父目录符号链接逃逸应中止写入');
        } catch (WriteGuardException $error) {
            self::assertSame('WRITE_PATH_INVALID', $error->errorCode);
            self::assertIsString($error->details['diff_file'] ?? null);
        }
        self::assertFileDoesNotExist($outside . '/SymlinkGuarded.php');
    }

    /**
     * @param list<array{execution_id: string, path: string, content: string}> $writes
     *
     * @return list<array{ok: bool, code: string|null}>
     */
    private function runConcurrentWrites(string $root, string $state, array $writes): array
    {
        $worker = $this->writeWorkerScript($root);
        $autoload = dirname(__DIR__, 4) . '/vendor/autoload.php';
        /** @var list<array{process: resource, stdout: resource, stderr: resource}> $running */
        $running = [];
        foreach ($writes as $index => $write) {
            $contentFile = $root . '/.write-content-' . $index . '.php';
            file_put_contents($contentFile, $write['content']);
            $pipes = [];
            $process = proc_open(
                [PHP_BINARY, $worker, $autoload, $root, $state, $write['execution_id'], $write['path'], $contentFile],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            if (!is_resource($process) || !isset($pipes[1], $pipes[2])) {
                self::fail('无法启动并发写入子进程');
            }
            $running[] = ['process' => $process, 'stdout' => $pipes[1], 'stderr' => $pipes[2]];
        }

        $results = [];
        foreach ($running as $run) {
            $stdout = stream_get_contents($run['stdout']);
            $stderr = stream_get_contents($run['stderr']);
            fclose($run['stdout']);
            fclose($run['stderr']);
            $exitCode = proc_close($run['process']);
            self::assertSame('', is_string($stderr) ? $stderr : '');
            self::assertSame(0, $exitCode, is_string($stdout) ? $stdout : '');
            $decoded = json_decode(is_string($stdout) ? $stdout : '', true);
            if (!is_array($decoded) || !is_bool($decoded['ok'] ?? null)) {
                self::fail('并发写入子进程没有返回稳定 JSON');
            }
            $code = $decoded['code'] ?? null;
            if ($code !== null && !is_string($code)) {
                self::fail('并发写入子进程错误码损坏');
            }
            $results[] = ['ok' => $decoded['ok'], 'code' => $code];
        }

        return $results;
    }

    private function writeWorkerScript(string $root): string
    {
        $worker = $root . '/.write-worker.php';
        $script = <<<'PHP'
<?php

declare(strict_types=1);

use App\Mcp\Dev\DevWriteGuard;
use App\Mcp\Dev\WriteGuardException;

require $argv[1];

try {
    $content = file_get_contents($argv[6]);
    if (!is_string($content)) {
        exit(2);
    }
    $guard = new DevWriteGuard($argv[2], $argv[3]);
    $guard->writeFile($argv[4], $argv[5], $content);
    echo (string) json_encode(['ok' => true, 'code' => null]);
    exit(0);
} catch (WriteGuardException $error) {
    echo (string) json_encode(['ok' => false, 'code' => $error->errorCode]);
    exit(0);
} catch (Throwable) {
    exit(2);
}
PHP;
        file_put_contents($worker, $script . "\n");

        return $worker;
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
            if ($item->isDir() && !$item->isLink()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($directory);
    }
}
