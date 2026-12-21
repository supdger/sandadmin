<?php

declare(strict_types=1);

namespace Sandadmin\CrudMcp\Tests\Tx;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Sandadmin\CrudMcp\Contract\CandidateFile;
use Sandadmin\CrudMcp\Contract\CandidatePlan;
use Sandadmin\CrudMcp\Contract\CandidateTree;
use Sandadmin\CrudMcp\Contract\CrudMcpException;
use Sandadmin\CrudMcp\Contract\ErrorCode;
use Sandadmin\CrudMcp\Contract\PlannedFile;
use Sandadmin\CrudMcp\Contract\RollbackResult;
use Sandadmin\CrudMcp\Contract\RunManifest;
use Sandadmin\CrudMcp\Security\PathGuard;
use Sandadmin\CrudMcp\Security\PathPolicy;
use Sandadmin\CrudMcp\Tx\AtomicWriter;
use Sandadmin\CrudMcp\Tx\CandidateWorkspace;
use Sandadmin\CrudMcp\Tx\ContractRunner;
use Sandadmin\CrudMcp\Tx\ContractRunnerInterface;
use Sandadmin\CrudMcp\Tx\FailureHookInterface;
use Sandadmin\CrudMcp\Tx\ManifestStore;
use Sandadmin\CrudMcp\Tx\NullFailureHook;
use Sandadmin\CrudMcp\Tx\TransactionEngine;
use Sandadmin\CrudMcp\Workspace\WorkspaceBaseline;
use Sandadmin\CrudMcp\Workspace\WriteLock;
use SplFileInfo;

final class TransactionEngineTest extends TestCase
{
    private string $repoDir;
    private string $stateDir;
    private string $fixtureScript;

    protected function setUp(): void
    {
        $suffix = bin2hex(random_bytes(6));
        $this->repoDir = sys_get_temp_dir() . '/crud-mcp-tx-repo-' . $suffix;
        $this->stateDir = sys_get_temp_dir() . '/crud-mcp-tx-state-' . $suffix;
        $this->fixtureScript = dirname(__DIR__) . '/fixtures/transaction/fake-contract-build.php';

        mkdir($this->repoDir . '/server/plugin/sandadmin/src/Demo', 0755, true);
        mkdir($this->repoDir . '/server/plugin/sandadmin/database/migrations', 0755, true);
        mkdir($this->stateDir, 0755, true);

        file_put_contents(
            $this->repoDir . '/server/plugin/sandadmin/src/Demo/Existing.php',
            "<?php\n// original\n",
        );
        file_put_contents(
            $this->repoDir . '/server/plugin/sandadmin/src/Demo/KeepMe.php',
            "<?php\n// keep\n",
        );
        file_put_contents(
            $this->repoDir . '/server/plugin/sandadmin/database/migrations/20260101_init.sql',
            "-- published\n",
        );

        $this->git(['init', '-b', 'main']);
        $this->git(['config', 'user.email', 'test@sandadmin.local']);
        $this->git(['config', 'user.name', 'Test Runner']);
        $this->git(['add', '.']);
        $this->git(['commit', '-m', 'init']);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->repoDir);
        $this->removeDir($this->stateDir);
    }

    public function testFrozenSchemasAreValidJson(): void
    {
        $schemaDir = dirname(__DIR__, 2) . '/schema';
        $expected = [
            'inspect_project.schema.json',
            'plan_crud.schema.json',
            'apply_crud.schema.json',
            'verify_crud.schema.json',
            'rollback_crud.schema.json',
        ];

        foreach ($expected as $name) {
            $file = $schemaDir . '/' . $name;
            self::assertFileExists($file);
            $decoded = json_decode((string) file_get_contents($file), true);
            self::assertIsArray($decoded);
            self::assertArrayHasKey('properties', $decoded);
            self::assertIsArray($decoded['properties']);
            self::assertArrayHasKey('input', $decoded['properties']);
            self::assertArrayHasKey('output', $decoded['properties']);
        }
    }

    public function testApplyWithContractBuildAndIdempotentRepeat(): void
    {
        $runner = new ContractRunner([PHP_BINARY, $this->fixtureScript, 'ok']);
        $engine = $this->createEngine($runner);

        $plan = $this->buildStandardPlan(runContractBuild: true);
        $tree = $this->buildStandardTree();

        $first = $engine->apply($plan, $tree);
        self::assertFalse($first->idempotent);
        self::assertSame(RunManifest::STATUS_APPLIED, $first->status);
        self::assertFileExists($first->manifestPath);
        self::assertSame(
            "<?php\n// updated\n",
            file_get_contents($this->repoDir . '/server/plugin/sandadmin/src/Demo/Existing.php'),
        );
        self::assertSame(
            "<?php\n// created\n",
            file_get_contents($this->repoDir . '/server/plugin/sandadmin/src/Demo/Created.php'),
        );
        self::assertSame(
            "export interface DemoItem { id: number; }\n",
            file_get_contents($this->repoDir . '/admin-web/src/api/generated/demo.ts'),
        );

        // 重复 apply 必须幂等：返回相同 runId、idempotent=true、不产生额外文件
        $second = $engine->apply($plan, $tree);
        self::assertTrue($second->idempotent);
        self::assertSame($first->runId, $second->runId);
        self::assertCount(3, $second->appliedFiles);
    }


    public function testDefaultContractRunnerUsesHostToolAndVendorReadOnly(): void
    {
        if (!is_dir($this->repoDir . '/tools') && !mkdir($this->repoDir . '/tools', 0755, true)) {
            self::fail('无法创建测试 tools 目录');
        }
        if (!is_dir($this->repoDir . '/server/vendor') && !mkdir($this->repoDir . '/server/vendor', 0755, true)) {
            self::fail('无法创建测试 vendor 目录');
        }
        file_put_contents(
            $this->repoDir . '/server/vendor/autoload.php',
            "<?php\ndefine('HOST_AUTOLOAD_OK', true);\n",
        );
        $tool = <<<'PHP'
<?php

declare(strict_types=1);

require __DIR__ . '/../server/vendor/autoload.php';

if (!defined('HOST_AUTOLOAD_OK')) {
    fwrite(STDERR, "host vendor autoload missing\n");
    exit(3);
}
$cwd = getcwd();
if (!is_string($cwd)) {
    exit(2);
}
$file = $cwd . '/admin-web/src/api/generated/demo.ts';
if (!is_dir(dirname($file))) {
    mkdir(dirname($file), 0755, true);
}
file_put_contents($file, "export interface DemoItem { id: number; }\n");
$report = null;
foreach ($_SERVER['argv'] as $index => $arg) {
    if ($arg === '--report') {
        $report = $_SERVER['argv'][$index + 1] ?? null;
    }
}
if (is_string($report)) {
    file_put_contents($report, json_encode(['result' => 'ok']) . "\n");
}
PHP;
        file_put_contents($this->repoDir . '/tools/contract-build', $tool);

        $engine = $this->createEngine(new ContractRunner());
        $result = $engine->apply($this->buildStandardPlan(true), $this->buildStandardTree());

        self::assertSame(RunManifest::STATUS_APPLIED, $result->status);
        self::assertSame(
            "export interface DemoItem { id: number; }\n",
            file_get_contents($this->repoDir . '/admin-web/src/api/generated/demo.ts'),
        );
        self::assertFileDoesNotExist($this->repoDir . '/server/vendor/autoload.php.orig');
    }

    /**
     * @return array<string, array{string, ErrorCode}>
     */
    public static function provideContractViolations(): array
    {
        return [
            'unexpected_write' => ['unexpected_write', ErrorCode::TX_UNEXPECTED_WRITE],
            'plugin_change' => ['plugin_touch', ErrorCode::TX_PLUGIN_CHANGE_DENIED],
            'published_migration' => ['migration_touch', ErrorCode::TX_MIGRATION_IMMUTABLE],
            'unauthorized_delete' => ['unauthorized_delete', ErrorCode::TX_UNAUTHORIZED_DELETE],
        ];
    }

    #[DataProvider('provideContractViolations')]
    public function testRejectsContractBuildViolations(string $mode, ErrorCode $expected): void
    {
        $runner = new ContractRunner([PHP_BINARY, $this->fixtureScript, $mode]);
        $engine = $this->createEngine($runner);

        $plan = $this->buildStandardPlan(runContractBuild: true, extraReadPaths: [
            'server/plugin/sandadmin/src/Demo/KeepMe.php',
        ]);
        $tree = $this->buildStandardTree();

        try {
            $engine->apply($plan, $tree);
            self::fail('Expected violation error for mode: ' . $mode);
        } catch (CrudMcpException $error) {
            self::assertSame($expected, $error->errorCode);
        }

        // 仓库文件必须保持完全未改动
        self::assertSame(
            "<?php\n// original\n",
            file_get_contents($this->repoDir . '/server/plugin/sandadmin/src/Demo/Existing.php'),
        );
        self::assertFileDoesNotExist($this->repoDir . '/server/plugin/sandadmin/src/Demo/Created.php');
    }

    public function testCompensatesOnMidWriteFailure(): void
    {
        $hook = new class () implements FailureHookInterface {
            public function beforeWrite(string $relativePath, int $index): void
            {
                if ($index === 1) {
                    throw new RuntimeException('disk full simulated');
                }
            }

            public function afterWrite(string $relativePath, int $index): void
            {
            }

            public function beforeCompensate(string $relativePath): void
            {
            }
        };

        $engine = $this->createEngine(null, $hook);
        $plan = $this->buildStandardPlan(runContractBuild: false);
        $tree = $this->buildStandardTree();

        try {
            $engine->apply($plan, $tree);
            self::fail('Expected TX_APPLY_FAILED');
        } catch (CrudMcpException $error) {
            self::assertSame(ErrorCode::TX_APPLY_FAILED, $error->errorCode);
            $runId = $error->context['run_id'] ?? null;
            self::assertIsString($runId);
            $manifest = $engine->loadManifest($runId);
            self::assertNotNull($manifest);
            self::assertSame(RunManifest::STATUS_FAILED, $manifest->status);
        }

        // 第 1 个文件写入必须已被自动补偿回退
        self::assertFileDoesNotExist($this->repoDir . '/server/plugin/sandadmin/src/Demo/Created.php');
        self::assertSame(
            "<?php\n// original\n",
            file_get_contents($this->repoDir . '/server/plugin/sandadmin/src/Demo/Existing.php'),
        );
    }

    public function testMarksRecoveryRequiredAndRecoversSafely(): void
    {
        $hook = new class () implements FailureHookInterface {
            public function beforeWrite(string $relativePath, int $index): void
            {
                if ($index === 1) {
                    throw new RuntimeException('io failure');
                }
            }

            public function afterWrite(string $relativePath, int $index): void
            {
            }

            public function beforeCompensate(string $relativePath): void
            {
                throw new RuntimeException('process interrupted during compensate');
            }
        };

        $engine = $this->createEngine(null, $hook);
        $plan = $this->buildStandardPlan(runContractBuild: false);
        $tree = $this->buildStandardTree();

        $runId = '';
        try {
            $engine->apply($plan, $tree);
            self::fail('Expected TX_RECOVERY_REQUIRED');
        } catch (CrudMcpException $error) {
            self::assertSame(ErrorCode::TX_RECOVERY_REQUIRED, $error->errorCode);
            $ctxRunId = $error->context['run_id'] ?? null;
            self::assertIsString($ctxRunId);
            $runId = $ctxRunId;
        }

        $broken = $engine->loadManifest($runId);
        self::assertNotNull($broken);
        self::assertSame(RunManifest::STATUS_RECOVERY_REQUIRED, $broken->status);
        self::assertFileExists($this->repoDir . '/server/plugin/sandadmin/src/Demo/Created.php');

        // 使用干净引擎执行 recover：应安全清理部分写入并标记 rolled_back
        $cleanEngine = $this->createEngine();
        $recovered = $cleanEngine->recover($runId);
        self::assertSame(RunManifest::STATUS_ROLLED_BACK, $recovered->status);
        self::assertFileDoesNotExist($this->repoDir . '/server/plugin/sandadmin/src/Demo/Created.php');
        self::assertSame(
            "<?php\n// original\n",
            file_get_contents($this->repoDir . '/server/plugin/sandadmin/src/Demo/Existing.php'),
        );
    }

    public function testRollbackRejectsManualEditWithZeroBytesModified(): void
    {
        $engine = $this->createEngine();
        $plan = $this->buildStandardPlan(runContractBuild: false);
        $tree = $this->buildStandardTree();

        $applied = $engine->apply($plan, $tree);

        // 人工修改其中一个文件
        $manualContent = "<?php\n// manual user edit\n";
        file_put_contents($this->repoDir . '/server/plugin/sandadmin/src/Demo/Existing.php', $manualContent);

        $result = $engine->rollback($applied->runId);
        self::assertSame(RollbackResult::STATUS_REJECTED, $result->status);
        self::assertSame(ErrorCode::ROLLBACK_MANUAL_EDIT, $result->errorCode);
        self::assertSame(['server/plugin/sandadmin/src/Demo/Existing.php'], $result->conflicts);
        self::assertSame([], $result->restoredFiles);
        self::assertSame([], $result->removedFiles);

        // 0 字节覆盖/删除：不仅人工修改的文件未动，同批次其他新建文件也未删除
        self::assertSame(
            $manualContent,
            file_get_contents($this->repoDir . '/server/plugin/sandadmin/src/Demo/Existing.php'),
        );
        self::assertSame(
            "<?php\n// created\n",
            file_get_contents($this->repoDir . '/server/plugin/sandadmin/src/Demo/Created.php'),
        );
    }

    public function testRollbackSucceedsAndRepeatRollbackIsZeroWrite(): void
    {
        $engine = $this->createEngine();
        $plan = $this->buildStandardPlan(runContractBuild: false);
        $tree = $this->buildStandardTree();

        $applied = $engine->apply($plan, $tree);

        $firstRollback = $engine->rollback($applied->runId);
        self::assertSame(RollbackResult::STATUS_ROLLED_BACK, $firstRollback->status);
        self::assertNull($firstRollback->errorCode);
        self::assertSame(['server/plugin/sandadmin/src/Demo/Existing.php'], $firstRollback->restoredFiles);
        self::assertSame(['server/plugin/sandadmin/src/Demo/Created.php'], $firstRollback->removedFiles);
        self::assertFileDoesNotExist($this->repoDir . '/server/plugin/sandadmin/src/Demo/Created.php');
        self::assertSame(
            "<?php\n// original\n",
            file_get_contents($this->repoDir . '/server/plugin/sandadmin/src/Demo/Existing.php'),
        );

        // 重复 rollback 零写入
        $secondRollback = $engine->rollback($applied->runId);
        self::assertSame(RollbackResult::STATUS_ALREADY_DONE, $secondRollback->status);
        self::assertSame([], $secondRollback->restoredFiles);
        self::assertSame([], $secondRollback->removedFiles);
    }

    public function testRollbackRejectsCommittedChanges(): void
    {
        $engine = $this->createEngine();
        $plan = $this->buildStandardPlan(runContractBuild: false);
        $tree = $this->buildStandardTree();

        $applied = $engine->apply($plan, $tree);

        // 将本次变更提交到 git 历史
        $this->git(['add', 'server/plugin/sandadmin/src/Demo/Created.php', 'server/plugin/sandadmin/src/Demo/Existing.php']);
        $this->git(['commit', '-m', 'feat: commit generated crud']);

        $result = $engine->rollback($applied->runId);
        self::assertSame(RollbackResult::STATUS_REJECTED, $result->status);
        self::assertSame(ErrorCode::ROLLBACK_COMMITTED_DENIED, $result->errorCode);
        self::assertSame([], $result->restoredFiles);
        self::assertSame([], $result->removedFiles);
        self::assertFileExists($this->repoDir . '/server/plugin/sandadmin/src/Demo/Created.php');
    }

    private function createEngine(
        ?ContractRunnerInterface $runner = null,
        FailureHookInterface $hook = new NullFailureHook(),
    ): TransactionEngine {
        $policy = new PathPolicy(
            repoRoot: $this->repoDir,
            publishedMigrations: ['server/plugin/sandadmin/database/migrations/20260101_init.sql'],
        );
        $guard = new PathGuard($policy);
        $baseline = new WorkspaceBaseline($guard);
        $lock = new WriteLock($this->stateDir . '/write.lock');
        $writer = new AtomicWriter();
        $store = new ManifestStore($this->stateDir, $writer);
        $workspace = new CandidateWorkspace($guard, $writer);

        return new TransactionEngine(
            pathGuard: $guard,
            baseline: $baseline,
            writeLock: $lock,
            manifestStore: $store,
            workspace: $workspace,
            writer: $writer,
            contractRunner: $runner,
            failureHook: $hook,
        );
    }

    /**
     * @param list<string> $extraReadPaths
     */
    private function buildStandardPlan(bool $runContractBuild, array $extraReadPaths = []): CandidatePlan
    {
        $guard = new PathGuard(new PathPolicy($this->repoDir));
        $baseline = new WorkspaceBaseline($guard);
        $readPaths = array_merge(['server/plugin/sandadmin/src/Demo/Existing.php'], $extraReadPaths);
        $snapshot = $baseline->capture($readPaths);

        $writeSet = [
            'server/plugin/sandadmin/src/Demo/Created.php',
            'server/plugin/sandadmin/src/Demo/Existing.php',
        ];
        $files = [
            new PlannedFile('server/plugin/sandadmin/src/Demo/Created.php', PlannedFile::ACTION_CREATE, false, 'new'),
            new PlannedFile('server/plugin/sandadmin/src/Demo/Existing.php', PlannedFile::ACTION_UPDATE, false, 'mod'),
        ];

        if ($runContractBuild) {
            $writeSet[] = 'admin-web/src/api/generated/demo.ts';
            $files[] = new PlannedFile(
                'admin-web/src/api/generated/demo.ts',
                PlannedFile::ACTION_CREATE,
                true,
                'contract-build',
            );
        }

        return new CandidatePlan(
            planId: 'plan-demo-001',
            module: 'demo',
            resource: 'item',
            baseHead: $snapshot->headCommit,
            readSet: $snapshot->fileDigests,
            writeSet: $writeSet,
            files: $files,
            runContractBuild: $runContractBuild,
        );
    }

    private function buildStandardTree(): CandidateTree
    {
        $created = "<?php\n// created\n";
        $modifiedBody = "<?php\n// updated\n";

        return new CandidateTree(
            planId: 'plan-demo-001',
            rootDir: '',
            files: [
                new CandidateFile(
                    path: 'server/plugin/sandadmin/src/Demo/Created.php',
                    action: PlannedFile::ACTION_CREATE,
                    content: $created,
                    sha256: hash('sha256', $created),
                    bytes: strlen($created),
                ),
                new CandidateFile(
                    path: 'server/plugin/sandadmin/src/Demo/Existing.php',
                    action: PlannedFile::ACTION_UPDATE,
                    content: $modifiedBody,
                    sha256: hash('sha256', $modifiedBody),
                    bytes: strlen($modifiedBody),
                ),
            ],
        );
    }

    /**
     * @param list<string> $args
     */
    private function git(array $args): void
    {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open(array_merge(['git', '-C', $this->repoDir], $args), $descriptors, $pipes);
        self::assertIsResource($proc);
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        self::assertSame(0, $code, 'git failed: ' . (string) $stderr);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        /** @var SplFileInfo $item */
        foreach ($iterator as $item) {
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
