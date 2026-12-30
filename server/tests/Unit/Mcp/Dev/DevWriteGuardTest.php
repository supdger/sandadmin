<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Tests\Unit\Mcp\Dev;

use App\Mcp\Dev\DevWriteGuard;
use App\Mcp\Dev\FileLockStore;
use App\Mcp\Dev\WriteGuardException;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Migration\MigrationCatalog;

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

    public function testHostRetiredMigrationNumberCannotBeWrittenThroughPgsqlDirectory(): void
    {
        [$root, $state] = $this->fixture();
        $guard = new DevWriteGuard($root, $state);
        foreach ([
            'server/plugin/sandadmin/database/migrations/pgsql/0015_create_ai_usage.sql',
            'server/plugin/sandadmin/database/migrations/pgsql/0015_create_ai_usage.down.sql',
        ] as $index => $path) {
            try {
                $guard->registerExecution('bp-host-retired-nested-' . $index, [$path], 'tester');
                self::fail('宿主冻结迁移号段不能借 pgsql 子目录复用：' . $path);
            } catch (WriteGuardException $error) {
                self::assertSame('WRITE_OUTSIDE_GENERATED_ZONE', $error->errorCode);
                self::assertSame($path, $error->details['path'] ?? null);
            }
            self::assertFileDoesNotExist($root . '/' . $path);
        }
    }

    public function testDeeplyNestedMigrationDirectoriesAreRejected(): void
    {
        [$root, $state] = $this->fixture();
        $guard = new DevWriteGuard($root, $state);
        foreach ([
            'server/plugin/sandadmin/database/migrations/mysql/pgsql/0041_create_example.sql',
            'server/plugin/sandadmin/database/migrations/pgsql/extra/0041_create_example.down.sql',
            'server/plugin/sand-probe/database/migrations/mysql/pgsql/0001_create_record.sql',
            'server/plugin/sand-probe/database/migrations/pgsql/extra/0001_create_record.down.sql',
        ] as $index => $path) {
            try {
                $guard->registerExecution('bp-deep-nested-migration-' . $index, [$path], 'tester');
                self::fail('深层嵌套迁移目录应被拒绝：' . $path);
            } catch (WriteGuardException $error) {
                self::assertSame('WRITE_OUTSIDE_GENERATED_ZONE', $error->errorCode);
                self::assertSame($path, $error->details['path'] ?? null);
            }
            self::assertFileDoesNotExist($root . '/' . $path);
        }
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

    public function testTrackedFileCanBeUpdatedWithShorterAndEmptyContent(): void
    {
        [$root, $state] = $this->fixture();
        $guard = new DevWriteGuard($root, $state);
        $path = 'server/plugin/sandadmin/src/Contract/Generated/Updated.php';
        foreach (["<?php\n// long generated content\n", "<?php\n", ''] as $index => $content) {
            $registration = $guard->registerExecution('bp-update-' . $index, [$path], 'tester');
            $result = $guard->writeFile($registration['execution_id'], $path, $content);
            self::assertSame(strlen($content), $result['bytes']);
            self::assertSame($content, file_get_contents($root . '/' . $path));
        }
        self::assertSame([], glob(dirname($root . '/' . $path) . '/.sand-dev-write-*'));
    }

    public function testHumanSaveAfterCommitReviewIsNotOverwritten(): void
    {
        foreach (['save', 'replace'] as $action) {
            [$root, $state, $path, $executionId] = $this->registeredUpdate();
            $result = $this->runInterleavedWrite($root, $state, $path, $executionId, $action);
            self::assertSame('WRITE_MANUAL_MODIFICATION_DETECTED', $result);
            self::assertSame('human saved content', file_get_contents($root . '/' . $path));
            $this->assertOriginalLedger($state, $path);
        }
    }

    public function testHumanDeletionAfterCommitReviewDoesNotRecreateTarget(): void
    {
        [$root, $state, $path, $executionId] = $this->registeredUpdate();
        self::assertSame(
            'WRITE_MANUAL_MODIFICATION_DETECTED',
            $this->runInterleavedWrite($root, $state, $path, $executionId, 'delete'),
        );
        self::assertFileDoesNotExist($root . '/' . $path);
        $this->assertOriginalLedger($state, $path);
    }

    public function testParentReplacementAfterCommitReviewDoesNotWriteEitherDirectory(): void
    {
        [$root, $state, $path, $executionId] = $this->registeredUpdate();
        self::assertSame(
            'WRITE_PATH_BOUNDARY_CHANGED',
            $this->runInterleavedWrite($root, $state, $path, $executionId, 'parent'),
        );
        self::assertSame('human saved content', file_get_contents($root . '/' . $path));
        self::assertSame('original generated content', file_get_contents(dirname($root . '/' . $path) . '-moved/' . basename($path)));
        $this->assertOriginalLedger($state, $path);
    }

    public function testParentMoveOrReplacementDuringFinalCommitReviewDoesNotPublishTargetAnywhere(): void
    {
        foreach (['parent-move-final', 'parent-replace-final'] as $action) {
            [$root, $state, $path, $executionId] = $this->registeredUpdate();
            self::assertSame(
                'WRITE_PATH_BOUNDARY_CHANGED',
                $this->runInterleavedWrite($root, $state, $path, $executionId, $action),
            );

            $parent = dirname($root . '/' . $path);
            $movedParent = $parent . '-moved';
            $file = basename($path);
            self::assertFileDoesNotExist($parent . '/' . $file);
            self::assertSame('original generated content', file_get_contents($movedParent . '/' . $file));
            $this->assertOriginalLedger($state, $path);
        }
    }

    public function testHumanSaveOrReplacementDuringFinalCommitReviewIsRestoredAndNeverOverwritten(): void
    {
        foreach (['save-final', 'replace-final'] as $action) {
            [$root, $state, $path, $executionId] = $this->registeredUpdate();
            self::assertSame(
                'WRITE_MANUAL_MODIFICATION_DETECTED',
                $this->runInterleavedWrite($root, $state, $path, $executionId, $action),
            );
            self::assertSame('human final content', file_get_contents($root . '/' . $path));
            self::assertSame([], glob(dirname($root . '/' . $path) . '/.sand-dev-write-*'));
            $this->assertOriginalLedger($state, $path);
        }
    }

    public function testTargetCreatedInsidePublicationGapIsNeverOverwrittenAndOriginalIsPreserved(): void
    {
        [$root, $state, $path, $executionId] = $this->registeredUpdate();
        self::assertSame(
            'WRITE_MANUAL_MODIFICATION_DETECTED',
            $this->runInterleavedWrite($root, $state, $path, $executionId, 'publish-conflict'),
        );
        self::assertSame('human concurrent content', file_get_contents($root . '/' . $path));
        $preserved = glob(dirname($root . '/' . $path) . '/.sand-dev-write-backup-*/target');
        self::assertIsArray($preserved);
        self::assertCount(1, $preserved);
        self::assertSame('original generated content', file_get_contents($preserved[0]));
        $this->assertOriginalLedger($state, $path);
    }

    public function testDirectoryReplacementDuringFinalCommitReviewIsMovedBackWithoutOverwriting(): void
    {
        [$root, $state, $path, $executionId] = $this->registeredUpdate();
        self::assertSame(
            'WRITE_MANUAL_MODIFICATION_DETECTED',
            $this->runInterleavedWrite($root, $state, $path, $executionId, 'directory-final'),
        );
        self::assertDirectoryExists($root . '/' . $path);
        self::assertSame([], glob(dirname($root . '/' . $path) . '/.sand-dev-write-*'));
        $this->assertOriginalLedger($state, $path);
    }

    public function testTemporaryDisappearingAfterPublicationDoesNotMakeLedgerStale(): void
    {
        [$root, $state, $path, $executionId] = $this->registeredUpdate();
        self::assertSame(
            'ok',
            $this->runInterleavedWrite($root, $state, $path, $executionId, 'cleanup-vanish'),
        );
        self::assertSame('candidate content', file_get_contents($root . '/' . $path));
        $ledger = json_decode((string) file_get_contents($state . '/write-ledger.json'), true);
        self::assertIsArray($ledger);
        $files = $ledger['files'] ?? null;
        self::assertIsArray($files);
        $entry = $files[$path] ?? null;
        self::assertIsArray($entry);
        self::assertSame(hash('sha256', 'candidate content'), $entry['sha256'] ?? null);
    }

    public function testHardLinkedExistingTargetIsNeverModified(): void
    {
        [$root, $state, $path, $executionId] = $this->registeredUpdate();
        self::assertTrue(link($root . '/' . $path, $root . '/human-owned-copy.php'));
        $guard = new DevWriteGuard($root, $state);
        try {
            $guard->writeFile($executionId, $path, 'candidate content');
            self::fail('硬链接目标不得原地修改');
        } catch (WriteGuardException $error) {
            self::assertSame('WRITE_TARGET_UNWRITABLE', $error->errorCode);
        }
        self::assertSame('original generated content', file_get_contents($root . '/human-owned-copy.php'));
        $this->assertOriginalLedger($state, $path);
    }

    public function testShortWriteRestoresOriginalContentWithoutUpdatingLedger(): void
    {
        [$root, $state, $path, $executionId] = $this->registeredUpdate();
        self::assertSame(
            'WRITE_TARGET_UNWRITABLE',
            $this->runInterleavedWrite($root, $state, $path, $executionId, 'short-write'),
        );
        self::assertSame('original generated content', file_get_contents($root . '/' . $path));
        $this->assertOriginalLedger($state, $path);
    }

    public function testExclusiveCreationNeverFallsBackToRename(): void
    {
        foreach (['link-failure', 'new-conflict'] as $action) {
            [$root, $state] = $this->fixture();
            $path = 'server/plugin/sandadmin/src/Contract/Generated/New.php';
            $guard = new DevWriteGuard($root, $state);
            $registration = $guard->registerExecution('bp-exclusive-' . $action, [$path], 'tester');
            self::assertSame(
                $action === 'new-conflict' ? 'WRITE_UNTRACKED_EXISTING_FILE' : 'WRITE_TARGET_UNWRITABLE',
                $this->runInterleavedWrite($root, $state, $path, $registration['execution_id'], $action),
            );
            if ($action === 'new-conflict') {
                self::assertSame('human saved content', file_get_contents($root . '/' . $path));
            } else {
                self::assertFileDoesNotExist($root . '/' . $path);
            }
            self::assertFileDoesNotExist($state . '/write-ledger.json');
            self::assertSame([], glob(dirname($root . '/' . $path) . '/.sand-dev-write-*'));
        }
    }

    public function testTemporaryCollisionOrReplacementIsNeverWrittenOrCleanedAsOwned(): void
    {
        foreach (['temporary-collision', 'temporary-replaced'] as $action) {
            [$root, $state] = $this->fixture();
            $path = 'server/plugin/sandadmin/src/Contract/Generated/New.php';
            $guard = new DevWriteGuard($root, $state);
            $registration = $guard->registerExecution('bp-temporary-' . $action, [$path], 'tester');
            self::assertSame(
                'WRITE_TARGET_UNWRITABLE',
                $this->runInterleavedWrite($root, $state, $path, $registration['execution_id'], $action),
            );
            self::assertFileDoesNotExist($root . '/' . $path);
            self::assertFileDoesNotExist($state . '/write-ledger.json');
            $foreignFiles = glob(dirname($root . '/' . $path) . '/.sand-dev-write-*.tmp');
            self::assertIsArray($foreignFiles);
            self::assertCount(1, $foreignFiles);
            self::assertSame('human temporary content', file_get_contents($foreignFiles[0]));
            if ($action === 'temporary-replaced') {
                self::assertSame('', file_get_contents($foreignFiles[0] . '.moved'));
            }
        }
    }

    public function testParentReplacementImmediatelyBeforeLinkDoesNotPublishInEitherDirectory(): void
    {
        foreach (['parent-link', 'symlink-link'] as $action) {
            [$root, $state] = $this->fixture();
            $path = 'server/plugin/sandadmin/src/Contract/Generated/New.php';
            $guard = new DevWriteGuard($root, $state);
            $registration = $guard->registerExecution('bp-link-parent-' . $action, [$path], 'tester');
            self::assertSame(
                $action === 'parent-link' ? 'WRITE_PATH_BOUNDARY_CHANGED' : 'WRITE_PATH_INVALID',
                $this->runInterleavedWrite($root, $state, $path, $registration['execution_id'], $action),
            );
            self::assertFileDoesNotExist($root . '/' . $path);
            $movedParent = dirname($root . '/' . $path) . '-moved';
            self::assertFileDoesNotExist($movedParent . '/' . basename($path));
            self::assertFileDoesNotExist($state . '/write-ledger.json');
            $retained = glob($movedParent . '/.sand-dev-write-*');
            self::assertIsArray($retained);
            self::assertCount(1, $retained);
            self::assertSame('candidate content', file_get_contents($retained[0]));
        }
    }

    public function testBracketedRepositoryPathStillAllowsOnlyOneMigrationVersion(): void
    {
        [$fixture] = $this->fixture();
        $root = $fixture . '/repo[one]';
        mkdir($root);
        $state = $root . '/.sand-dev-mcp';
        $guard = new DevWriteGuard($root, $state);
        $writes = [];
        foreach (['alpha', 'beta'] as $name) {
            $path = 'server/plugin/sandadmin/database/migrations/0001_create_' . $name . '.sql';
            $registration = $guard->registerExecution('bp-brackets-' . $name, [$path], 'tester');
            $writes[] = ['execution_id' => $registration['execution_id'], 'path' => $path, 'content' => '-- ' . $name];
        }
        $results = $this->runConcurrentWrites($root, $state, $writes);
        self::assertSame(1, count(array_filter($results, static fn (array $result): bool => $result['ok'])));
        foreach ($results as $result) {
            if (!$result['ok']) {
                self::assertSame('WRITE_MIGRATION_VERSION_CONFLICT', $result['code']);
            }
        }
        $entries = scandir($root . '/server/plugin/sandadmin/database/migrations');
        self::assertIsArray($entries);
        $migrations = array_values(array_filter($entries, static fn (string $entry): bool => str_ends_with($entry, '.sql')));
        self::assertCount(1, $migrations);
        foreach ($writes as $index => $write) {
            if ($results[$index]['ok']) {
                self::assertSame($write['content'], file_get_contents($root . '/' . $write['path']));
            } else {
                self::assertFileDoesNotExist($root . '/' . $write['path']);
            }
        }
    }

    public function testMigrationEnumerationFailureRefusesWrite(): void
    {
        [$root, $state] = $this->fixture();
        $path = 'server/plugin/sandadmin/database/migrations/0001_create_example.sql';
        mkdir(dirname($root . '/' . $path), 0775, true);
        $guard = new DevWriteGuard($root, $state);
        $registration = $guard->registerExecution('bp-scan-failure', [$path], 'tester');
        self::assertSame(
            'WRITE_TARGET_UNREADABLE',
            $this->runInterleavedWrite($root, $state, $path, $registration['execution_id'], 'scan-failure'),
        );
        self::assertFileDoesNotExist($root . '/' . $path);
    }

    public function testNewFileRollsBackWhenLedgerWriteFailsAndRetryRecovers(): void
    {
        [$root, $state] = $this->fixture();
        $path = 'server/plugin/sandadmin/src/Contract/Generated/LedgerRollbackNew.php';
        $guard = new DevWriteGuard($root, $state);
        $registration = $guard->registerExecution('bp-ledger-fail-new', [$path], 'tester');

        self::assertSame(
            'WRITE_STATE_UNWRITABLE',
            $this->runInterleavedWrite($root, $state, $path, $registration['execution_id'], 'ledger-write-failure'),
        );
        self::assertFileDoesNotExist($root . '/' . $path);
        self::assertDirectoryDoesNotExist(dirname($root . '/' . $path));
        self::assertFileDoesNotExist($state . '/write-ledger.json');

        $recovered = $guard->writeFile($registration['execution_id'], $path, 'candidate content');
        self::assertSame($path, $recovered['path']);
        self::assertSame('candidate content', file_get_contents($root . '/' . $path));
        $ledger = json_decode((string) file_get_contents($state . '/write-ledger.json'), true);
        self::assertIsArray($ledger);
        $files = $ledger['files'] ?? null;
        self::assertIsArray($files);
        $entry = $files[$path] ?? null;
        self::assertIsArray($entry);
        self::assertSame(hash('sha256', 'candidate content'), $entry['sha256'] ?? null);
    }

    public function testExistingFileRestoresOriginalWhenLedgerWriteFailsAndRetryRecovers(): void
    {
        [$root, $state, $path, $executionId] = $this->registeredUpdate();
        self::assertSame(
            'WRITE_STATE_UNWRITABLE',
            $this->runInterleavedWrite($root, $state, $path, $executionId, 'ledger-write-failure'),
        );
        self::assertSame('original generated content', file_get_contents($root . '/' . $path));
        self::assertSame([], glob(dirname($root . '/' . $path) . '/.sand-dev-write-*'));
        $this->assertOriginalLedger($state, $path);

        $guard = new DevWriteGuard($root, $state);
        $recovered = $guard->writeFile($executionId, $path, 'candidate content');
        self::assertSame($path, $recovered['path']);
        self::assertSame('candidate content', file_get_contents($root . '/' . $path));
        $ledger = json_decode((string) file_get_contents($state . '/write-ledger.json'), true);
        self::assertIsArray($ledger);
        $files = $ledger['files'] ?? null;
        self::assertIsArray($files);
        $entry = $files[$path] ?? null;
        self::assertIsArray($entry);
        self::assertSame(hash('sha256', 'candidate content'), $entry['sha256'] ?? null);
    }

    public function testManualSaveDuringExistingFileRollbackIsNeverErased(): void
    {
        foreach (['rollback-save', 'rollback-replace'] as $action) {
            [$root, $state, $path, $executionId] = $this->registeredUpdate();
            self::assertSame(
                'WRITE_STATE_UNWRITABLE',
                $this->runInterleavedWrite($root, $state, $path, $executionId, $action),
            );
            self::assertSame('human rollback content', file_get_contents($root . '/' . $path));
            $preserved = glob(dirname($root . '/' . $path) . '/.sand-dev-write-backup-*/target');
            self::assertIsArray($preserved);
            self::assertCount(1, $preserved);
            self::assertSame('original generated content', file_get_contents($preserved[0]));
            $this->assertOriginalLedger($state, $path);
        }
    }

    public function testManualSaveDuringNewFileRollbackIsNeverErased(): void
    {
        foreach (['rollback-save', 'rollback-replace'] as $action) {
            [$root, $state] = $this->fixture();
            $path = 'server/plugin/sandadmin/src/Contract/Generated/RollbackRaceNew.php';
            $guard = new DevWriteGuard($root, $state);
            $registration = $guard->registerExecution('bp-rollback-race-new-' . $action, [$path], 'tester');
            self::assertSame(
                'WRITE_STATE_UNWRITABLE',
                $this->runInterleavedWrite($root, $state, $path, $registration['execution_id'], $action),
            );
            self::assertSame('human rollback content', file_get_contents($root . '/' . $path));
            self::assertSame([], glob(dirname($root . '/' . $path) . '/.sand-dev-write-*'));
            self::assertFileDoesNotExist($state . '/write-ledger.json');
        }
    }

    public function testSameVersionMigrationRollbackBlocksCompetingStemAndKeepsCatalogValid(): void
    {
        [$root, $state] = $this->fixture();
        $guard = new DevWriteGuard($root, $state);
        $alphaUp = 'server/plugin/sandadmin/database/migrations/0001_create_alpha.sql';
        $alphaDown = 'server/plugin/sandadmin/database/migrations/0001_create_alpha.down.sql';
        $betaUp = 'server/plugin/sandadmin/database/migrations/0001_create_beta.sql';
        $betaDown = 'server/plugin/sandadmin/database/migrations/0001_create_beta.down.sql';

        $alphaReg = $guard->registerExecution('bp-alpha', [$alphaUp, $alphaDown], 'tester');
        $betaReg = $guard->registerExecution('bp-beta', [$betaUp, $betaDown], 'tester');

        $guard->writeFile($alphaReg['execution_id'], $alphaDown, "DROP TABLE alpha;\n");

        foreach ([$betaUp, $betaDown] as $competingPath) {
            try {
                $guard->writeFile($betaReg['execution_id'], $competingPath, "-- beta\n");
                self::fail('同版本已落盘回退文件时应拒绝不同 stem 的竞争写入');
            } catch (WriteGuardException $error) {
                self::assertSame('WRITE_MIGRATION_VERSION_CONFLICT', $error->errorCode);
            }
            self::assertFileDoesNotExist($root . '/' . $competingPath);
        }

        $guard->writeFile($alphaReg['execution_id'], $alphaUp, "CREATE TABLE alpha (id int);\n");

        $catalog = MigrationCatalog::load([
            'sandadmin' => $root . '/server/plugin/sandadmin/database/migrations',
        ]);
        $migrations = $catalog->forNamespace('sandadmin');
        self::assertCount(1, $migrations);
        self::assertSame('0001', $migrations[0]->version);
        self::assertTrue($migrations[0]->hasDown());
    }

    public function testConcurrentSameVersionMigrationDownAndCompetingUpNeverLeavesOrphanDown(): void
    {
        [$root, $state] = $this->fixture();
        $guard = new DevWriteGuard($root, $state);
        $alphaUp = 'server/plugin/sandadmin/database/migrations/0001_create_alpha.sql';
        $alphaDown = 'server/plugin/sandadmin/database/migrations/0001_create_alpha.down.sql';
        $betaUp = 'server/plugin/sandadmin/database/migrations/0001_create_beta.sql';
        $betaDown = 'server/plugin/sandadmin/database/migrations/0001_create_beta.down.sql';

        $alphaReg = $guard->registerExecution('bp-concurrent-alpha', [$alphaUp, $alphaDown], 'tester');
        $betaReg = $guard->registerExecution('bp-concurrent-beta', [$betaUp, $betaDown], 'tester');

        $results = $this->runConcurrentWrites($root, $state, [
            [
                'execution_id' => $alphaReg['execution_id'],
                'path' => $alphaDown,
                'content' => "DROP TABLE alpha;\n",
            ],
            [
                'execution_id' => $betaReg['execution_id'],
                'path' => $betaUp,
                'content' => "CREATE TABLE beta (id int);\n",
            ],
        ]);

        $winners = [];
        foreach ($results as $index => $result) {
            if ($result['ok']) {
                $winners[] = $index;
            } else {
                self::assertSame('WRITE_MIGRATION_VERSION_CONFLICT', $result['code']);
            }
        }
        self::assertCount(1, $winners);

        if ($winners[0] === 0) {
            $guard->writeFile($alphaReg['execution_id'], $alphaUp, "CREATE TABLE alpha (id int);\n");
            self::assertFileDoesNotExist($root . '/' . $betaUp);
        } else {
            $guard->writeFile($betaReg['execution_id'], $betaDown, "DROP TABLE beta;\n");
            self::assertFileDoesNotExist($root . '/' . $alphaDown);
        }

        $catalog = MigrationCatalog::load([
            'sandadmin' => $root . '/server/plugin/sandadmin/database/migrations',
        ]);
        $migrations = $catalog->forNamespace('sandadmin');
        self::assertCount(1, $migrations);
        self::assertTrue($migrations[0]->hasDown());
    }

    public function testSamePlanMixedSameVersionMigrationStemsAreRejected(): void
    {
        [$root, $state] = $this->fixture();
        $guard = new DevWriteGuard($root, $state);
        $alphaUp = 'server/plugin/sandadmin/database/migrations/0001_create_alpha.sql';
        $betaDown = 'server/plugin/sandadmin/database/migrations/0001_create_beta.down.sql';
        $registration = $guard->registerExecution('bp-mixed-plan', [$alphaUp, $betaDown], 'tester');

        try {
            $guard->writeFile($registration['execution_id'], $alphaUp, "CREATE TABLE alpha (id int);\n");
            self::fail('同计划内同版本号不同 stem 的升级与回退文件应被拒绝');
        } catch (WriteGuardException $error) {
            self::assertSame('WRITE_MIGRATION_VERSION_CONFLICT', $error->errorCode);
        }
        self::assertFileDoesNotExist($root . '/' . $alphaUp);
    }

    /** @return array{string, string, string, string} */
    private function registeredUpdate(): array
    {
        [$root, $state] = $this->fixture();
        $path = 'server/plugin/sandadmin/src/Contract/Generated/Interleaved.php';
        $guard = new DevWriteGuard($root, $state);
        $first = $guard->registerExecution('bp-original', [$path], 'tester');
        $guard->writeFile($first['execution_id'], $path, 'original generated content');
        $update = $guard->registerExecution('bp-update', [$path], 'tester');

        return [$root, $state, $path, $update['execution_id']];
    }

    private function assertOriginalLedger(string $state, string $path): void
    {
        $ledger = json_decode((string) file_get_contents($state . '/write-ledger.json'), true);
        self::assertIsArray($ledger);
        $files = $ledger['files'] ?? null;
        self::assertIsArray($files);
        $entry = $files[$path] ?? null;
        self::assertIsArray($entry);
        self::assertSame(hash('sha256', 'original generated content'), $entry['sha256'] ?? null);
    }

    private function runInterleavedWrite(string $root, string $state, string $path, string $executionId, string $action): string
    {
        // 子进程内覆盖原生函数边界，不给生产类增加测试回调或绕过入口。
        $worker = $root . '/.interleaved-worker.php';
        $script = <<<'PHP'
<?php
declare(strict_types=1);
namespace App\Mcp\Dev;

function fopen(string $file, string $mode)
{
    $action = $GLOBALS['argv'][6];
    if ($mode === 'x+b' && $action === 'temporary-collision') {
        file_put_contents($file, 'human temporary content');
        return false;
    }
    $handle = \fopen($file, $mode);
    if ($mode === 'x+b' && $action === 'temporary-replaced' && is_resource($handle)) {
        rename($file, $file . '.moved');
        file_put_contents($file, 'human temporary content');
    }
    return $handle;
}

function flock($handle, int $operation): bool
{
    $locked = \flock($handle, $operation);
    $arguments = $GLOBALS['argv'];
    if (!$locked || ($operation & LOCK_EX) === 0 || stream_get_meta_data($handle)['uri'] !== $arguments[2] . '/' . $arguments[5]) {
        return $locked;
    }
    // 此处在 commitFile 的复核之后、原文件句柄锁取得之时。
    $target = $arguments[2] . '/' . $arguments[5];
    switch ($arguments[6]) {
        case 'save':
            file_put_contents($target, 'human saved content');
            break;
        case 'replace':
            file_put_contents($target . '.human', 'human saved content');
            rename($target . '.human', $target);
            break;
        case 'delete':
            unlink($target);
            break;
        case 'parent':
            rename(dirname($target), dirname($target) . '-moved');
            mkdir(dirname($target));
            file_put_contents($target, 'human saved content');
            break;
    }
    return $locked;
}

function fstat($handle): array|false
{
    $stat = \fstat($handle);
    $arguments = $GLOBALS['argv'];
    $target = $arguments[2] . '/' . $arguments[5];
    $parent = dirname($target);
    static $parentChecks = 0;
    static $mutated = false;
    if (stream_get_meta_data($handle)['uri'] === $parent) {
        $parentChecks++;
    }
    if (
        !$mutated
        && stream_get_meta_data($handle)['uri'] === $parent
        && $parentChecks === 7
    ) {
        // 第七次父目录句柄复核正是原子替换前最后一次路径绑定检查。
        if (in_array($arguments[6], ['parent-move-final', 'parent-replace-final'], true)) {
            $mutated = true;
            rename($parent, $parent . '-moved');
            if ($arguments[6] === 'parent-replace-final') {
                mkdir($parent);
            }
        }
        if ($arguments[6] === 'save-final') {
            $mutated = true;
            file_put_contents($target, 'human final content');
        }
        if ($arguments[6] === 'replace-final') {
            $mutated = true;
            file_put_contents($target . '.human', 'human final content');
            rename($target . '.human', $target);
        }
        if ($arguments[6] === 'directory-final') {
            $mutated = true;
            unlink($target);
            mkdir($target);
        }
    }
    return $stat;
}

function fwrite($handle, string $data): int|false
{
    $arguments = $GLOBALS['argv'];
    if ($arguments[6] === 'short-write' && $data === 'candidate content' && str_contains(stream_get_meta_data($handle)['uri'], '/.sand-dev-write-')) {
        return \fwrite($handle, substr($data, 0, 3));
    }
    return \fwrite($handle, $data);
}

function link(string $from, string $to): bool
{
    $arguments = $GLOBALS['argv'];
    $target = $arguments[2] . '/' . $arguments[5];
    if ($arguments[6] === 'publish-conflict' && $to === $target && str_ends_with($from, '.tmp')) {
        file_put_contents($to, 'human concurrent content');
        return false;
    }
    if ($arguments[6] === 'cleanup-vanish' && $to === $target && str_ends_with($from, '.tmp')) {
        $linked = \link($from, $to);
        if ($linked) {
            unlink($from);
        }
        return $linked;
    }
    if ($arguments[6] === 'parent-link' || $arguments[6] === 'symlink-link') {
        $parent = dirname($to);
        rename($parent, $parent . '-moved');
        if ($arguments[6] === 'symlink-link') {
            mkdir($arguments[2] . '/outside-generated');
            symlink($arguments[2] . '/outside-generated', $parent);
        } else {
            mkdir($parent);
        }
    }
    if ($arguments[6] === 'new-conflict') {
        file_put_contents($to, 'human saved content');
        return false;
    }
    if ($arguments[6] === 'link-failure') {
        return false;
    }
    return \link($from, $to);
}

function scandir(string $directory): array|false
{
    return $GLOBALS['argv'][6] === 'scan-failure' ? false : \scandir($directory);
}

function rename(string $from, string $to): bool
{
    $arguments = $GLOBALS['argv'];
    $rollbackActions = ['ledger-write-failure', 'rollback-save', 'rollback-replace'];
    if (in_array($arguments[6], $rollbackActions, true) && $to === $arguments[3] . '/write-ledger.json') {
        return false;
    }
    $target = $arguments[2] . '/' . $arguments[5];
    if (
        in_array($arguments[6], ['rollback-save', 'rollback-replace'], true)
        && $from === $target
        && str_ends_with($to, '/published')
    ) {
        if ($arguments[6] === 'rollback-save') {
            file_put_contents($target, 'human rollback content');
        } else {
            file_put_contents($target . '.human', 'human rollback content');
            \rename($target . '.human', $target);
        }
    }
    return \rename($from, $to);
}

require $argv[1];
try {
    (new DevWriteGuard($argv[2], $argv[3]))->writeFile($argv[4], $argv[5], 'candidate content');
    echo 'ok';
} catch (WriteGuardException $error) {
    echo $error->errorCode;
}
PHP;
        file_put_contents($worker, $script);
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, $worker, dirname(__DIR__, 4) . '/vendor/autoload.php', $root, $state, $executionId, $path, $action],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!is_resource($process) || !isset($pipes[1], $pipes[2])) {
            self::fail('无法启动确定性交错写入子进程');
        }
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), is_string($stderr) ? $stderr : '');
        self::assertSame('', $stderr);
        self::assertIsString($stdout);

        return $stdout;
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
