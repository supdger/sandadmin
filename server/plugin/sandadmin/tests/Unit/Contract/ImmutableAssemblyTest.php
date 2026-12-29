<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Contract;

use PHPUnit\Framework\TestCase;
use Sandadmin\Application\Plugin\PluginExecutionCatalog;
use Sandadmin\Contract\AssemblyRuntime;
use Sandadmin\Contract\Build\AssemblyBuilder;
use Sandadmin\Contract\Build\AssemblyConfig;
use Sandadmin\Contract\Build\AssemblyManifest;
use Sandadmin\Contract\Build\AssemblyPluginSetProvider;
use Sandadmin\Contract\Build\AssemblyPublisher;
use Sandadmin\Contract\Build\AssemblyStageObserver;
use Sandadmin\Contract\Build\AssemblyVerification;
use Sandadmin\Contract\Build\ConflictCheck;
use Sandadmin\Contract\Build\ContractBuild;
use Sandadmin\Contract\Build\RuntimeArtifactBackup;
use Sandadmin\Contract\GeneratedIntegrity;
use Sandadmin\Http\ReadinessProbe;
use Sandadmin\Infra\Health\ReadinessReport;
use Sandadmin\Contract\SourceHash;

/**
 * 不可变 assembly 契约构建、全量摘要校验、原子发布与失败恢复测试。
 */
final class ImmutableAssemblyTest extends TestCase
{
    private string $workRoot = '';

    protected function setUp(): void
    {
        $this->workRoot = sys_get_temp_dir() . '/n05-assembly-' . bin2hex(random_bytes(6));
        mkdir($this->workRoot . '/contract', 0o700, true);
        mkdir($this->workRoot . '/server/plugin/sandadmin/config', 0o700, true);
        copy(self::repoRoot() . '/contract/openapi.yaml', $this->workRoot . '/contract/openapi.yaml');
        file_put_contents(
            $this->workRoot . '/server/plugin/sandadmin/config/route.php',
            <<<'PHP'
<?php

declare(strict_types=1);

use Sandadmin\Http\HealthController;
use support\Request;
use Webman\Route;

Route::get('/health/ready', static function (Request $request) {
    return (new HealthController())->ready($request);
});

PHP,
        );
        mkdir($this->workRoot . '/server/config', 0o700, true);
        file_put_contents(
            $this->workRoot . '/server/config/app.php',
            "<?php\n\ndeclare(strict_types=1);\n\nreturn ['enable' => true];\n",
        );
        file_put_contents(
            $this->workRoot . '/server/config/translation.php',
            "<?php\n\ndeclare(strict_types=1);\n\nreturn ['locale' => 'zh_CN', 'fallback_locale' => ['zh_CN']];\n",
        );
    }

    protected function tearDown(): void
    {
        AssemblyRuntime::resetForTest();
        AssemblyBuilder::removeTree($this->workRoot);
    }

    public function testBuildAggregatesAndPreservesPlugin(): void
    {
        $pluginDir = $this->workRoot . '/server/plugin/sand-hello';
        self::copyTree(self::fixtureDir('sand-hello'), $pluginDir);
        // 额外放置未受管插件，验证严格按受管插件集合收集（不扫描兜底）
        $ignoredDir = $this->workRoot . '/server/plugin/sand-ignored';
        mkdir($ignoredDir . '/config', 0o700, true);
        file_put_contents($ignoredDir . '/config/route.php', "<?php\nreturn [];\n");

        $this->refreshRuntimeArtifacts(['sand-hello']);
        $beforeSnap = self::snapshotDir($pluginDir);
        $assemblyRoot = $this->workRoot . '/assembly';
        [$signingKey, $trustFile] = self::ed25519TrustFixture($this->workRoot);
        $config = new AssemblyConfig(
            releaseId: 'rel_alpha',
            managedPlugins: ['sand-hello'],
            signingKey: $signingKey,
            signingKeyId: 'unit-assembly-v1',
            trustFile: $trustFile,
        );

        $built = AssemblyBuilder::buildCandidate($this->workRoot, $assemblyRoot, $config);
        $this->assertSame('ok', $built['result']);
        $this->assertSame([], $built['problems']);
        $this->assertSame([], $built['conflicts']);

        // 绝不修改第三方插件包源码
        $this->assertSame($beforeSnap, self::snapshotDir($pluginDir));

        $candidateDir = $built['candidate_dir'];
        foreach (AssemblyManifest::REQUIRED_MEMBERS as $member) {
            $this->assertFileExists($candidateDir . '/' . $member);
        }
        $manifest = self::readJson($candidateDir . '/assembly-manifest.json');
        $hostFiles = $manifest['host_file_sha256'] ?? [];
        $this->assertIsArray($hostFiles);
        $this->assertArrayHasKey('plugin/sand-hello/src/autoload.php', $hostFiles);

        $permissions = self::readJson($candidateDir . '/permissions.json');
        $permMap = $permissions['permissions'] ?? [];
        $this->assertIsArray($permMap);
        $this->assertArrayHasKey('sand_hello:page:read', $permMap);

        $errors = self::readJson($candidateDir . '/errors.json');
        $errorMap = $errors['errors'] ?? [];
        $this->assertIsArray($errorMap);
        $this->assertArrayHasKey('SAND_HELLO_NOTE_NOT_FOUND', $errorMap);

        $budget = self::readJson($candidateDir . '/connection-budget.json');
        $this->assertSame(4, $budget['host_per_process']);
        $this->assertSame(3, $budget['plugin_per_process']);
        $this->assertSame(7, $budget['total_per_process']);

        $invoker = (string) file_get_contents($candidateDir . '/PluginHttpInvoker.php');
        $handlers = AssemblyManifest::parseInvokerHandlers($invoker);
        $this->assertContains('plugin\\sandhello\\app\\controller\\NoteController::index', $handlers);
        $this->assertContains('plugin\\sandhello\\app\\controller\\NoteController::show', $handlers);

        $pointerFile = AssemblyPublisher::pointerFile($assemblyRoot);
        $pointer = AssemblyPublisher::activate(
            $candidateDir,
            $assemblyRoot,
            $pointerFile,
            '',
            $config->verification($this->workRoot . '/server'),
        );
        $this->assertSame('rel_alpha', $pointer['release_id']);

        $verified = GeneratedIntegrity::assertAssembly(
            $pointerFile,
            $config->verification($this->workRoot . '/server'),
        );
        $this->assertSame('rel_alpha', $verified['release_id']);
    }

    public function testLegacyRouteFallbackRemoved(): void
    {
        $legacyDir = $this->workRoot . '/server/plugin/sand-legacy/config';
        mkdir($legacyDir, 0o700, true);
        file_put_contents($legacyDir . '/route.php', "<?php\nreturn [];\n");

        $report = ContractBuild::build($this->workRoot, write: false);
        $this->assertSame('failed', $report['result']);
        $this->assertNotEmpty($report['problems']);
        $this->assertStringContainsString('禁止走旧机制', implode("\n", $report['problems']));
    }

    public function testTamperedMemberBlocksActivation(): void
    {
        $assemblyRoot = $this->workRoot . '/assembly';
        $config = new AssemblyConfig(releaseId: 'rel_tamper', managedPlugins: []);
        $built = AssemblyBuilder::buildCandidate($this->workRoot, $assemblyRoot, $config);
        $this->assertSame('ok', $built['result']);

        // 篡改翻译文件一字节
        file_put_contents(
            $built['candidate_dir'] . '/translations/zh_CN/error.php',
            "\n// tampered\n",
            FILE_APPEND,
        );

        $pointerFile = AssemblyPublisher::pointerFile($assemblyRoot);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ASSEMBLY_INTEGRITY_FAILED');
        AssemblyPublisher::activate($built['candidate_dir'], $assemblyRoot, $pointerFile);
    }

    public function testExtraPhpPayloadBlocksActivation(): void
    {
        $assemblyRoot = $this->workRoot . '/assembly';
        $config = new AssemblyConfig(releaseId: 'rel_extra', managedPlugins: []);
        $built = AssemblyBuilder::buildCandidate($this->workRoot, $assemblyRoot, $config);
        $this->assertSame('ok', $built['result']);

        file_put_contents($built['candidate_dir'] . '/rogue.php', "<?php\nreturn 1;\n");

        $pointerFile = AssemblyPublisher::pointerFile($assemblyRoot);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('未登记的装配文件');
        AssemblyPublisher::activate($built['candidate_dir'], $assemblyRoot, $pointerFile);
    }

    public function testInterruptedBuildPreservesActive(): void
    {
        $assemblyRoot = $this->workRoot . '/assembly';
        $pointerFile = AssemblyPublisher::pointerFile($assemblyRoot);

        $first = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $assemblyRoot,
            new AssemblyConfig(releaseId: 'rel_first', managedPlugins: []),
        );
        AssemblyPublisher::activate($first['candidate_dir'], $assemblyRoot, $pointerFile);

        try {
            $observer = new class implements AssemblyStageObserver {
                public function onMemberWritten(string $member): void
                {
                    if ($member === 'errors.json') {
                        throw new \RuntimeException('模拟构建中途断电');
                    }
                }
            };
            AssemblyBuilder::buildCandidate(
                $this->workRoot,
                $assemblyRoot,
                new AssemblyConfig(releaseId: 'rel_abort', managedPlugins: []),
                $observer,
            );
            $this->fail('预期构建中断抛出异常');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('模拟构建中途断电', $error->getMessage());
        }

        // 暂存目录已清理且现役指针未受污染
        $leftovers = glob($assemblyRoot . '/candidates/rel_abort*') ?: [];
        $this->assertSame([], $leftovers);
        $active = AssemblyPublisher::readPointer($pointerFile);
        $this->assertNotNull($active);
        $this->assertSame('rel_first', $active['release_id']);
        GeneratedIntegrity::assertAssembly($pointerFile);
    }

    public function testAtomicSwitchAndRollback(): void
    {
        $assemblyRoot = $this->workRoot . '/assembly';
        $pointerFile = AssemblyPublisher::pointerFile($assemblyRoot);

        $baseBackup = $this->refreshRuntimeArtifacts([]);
        $first = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $assemblyRoot,
            new AssemblyConfig(releaseId: 'rel_base', managedPlugins: [], runtimeBackup: $baseBackup),
        );
        AssemblyPublisher::activate($first['candidate_dir'], $assemblyRoot, $pointerFile);

        self::copyTree(self::fixtureDir('sand-hello'), $this->workRoot . '/server/plugin/sand-hello');
        $runtimeBackup = $this->refreshRuntimeArtifacts(['sand-hello']);
        $second = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $assemblyRoot,
            new AssemblyConfig(releaseId: 'rel_next', managedPlugins: ['sand-hello'], runtimeBackup: $runtimeBackup),
        );

        // 错误的前置代次被硬拦截
        try {
            AssemblyPublisher::activate($second['candidate_dir'], $assemblyRoot, $pointerFile, 'rel_wrong');
            $this->fail('预期前置代次不匹配报错');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('ASSEMBLY_MISMATCH', $error->getMessage());
        }

        $switched = AssemblyPublisher::activate($second['candidate_dir'], $assemblyRoot, $pointerFile, 'rel_base');
        $this->assertSame('rel_next', $switched['release_id']);
        $this->assertSame('rel_base', $switched['previous_release_id']);
        $this->assertDirectoryExists($assemblyRoot . '/releases/rel_base');

        $rollbackVerification = new AssemblyVerification(expectedPlugins: [], serverRoot: $this->workRoot . '/server');
        $rolled = AssemblyPublisher::rollback($assemblyRoot, $pointerFile, verification: $rollbackVerification);
        $this->assertSame('rel_base', $rolled['release_id']);
        $verified = GeneratedIntegrity::assertAssembly($pointerFile, $rollbackVerification);
        $this->assertSame('rel_base', $verified['release_id']);
    }

    public function testRollbackRestoresSelectedGenerationRuntimeArtifacts(): void
    {
        self::copyTree(self::fixtureDir('sand-hello'), $this->workRoot . '/server/plugin/sand-hello');
        $assemblyRoot = $this->workRoot . '/assembly';
        $pointerFile = AssemblyPublisher::pointerFile($assemblyRoot);
        $verification = new AssemblyVerification(
            expectedPlugins: ['sand-hello'],
            serverRoot: $this->workRoot . '/server',
        );

        $baseBackup = $this->refreshRuntimeArtifacts(['sand-hello']);
        $base = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $assemblyRoot,
            new AssemblyConfig(releaseId: 'rel_chain_base', managedPlugins: ['sand-hello'], runtimeBackup: $baseBackup),
        );
        AssemblyPublisher::activate($base['candidate_dir'], $assemblyRoot, $pointerFile, '');
        $routeFile = $this->workRoot . '/server/plugin/sandadmin/config/route.generated.php';
        $baseRouteBytes = file_get_contents($routeFile);
        $baseContractBytes = file_get_contents($this->workRoot . '/contract/openapi.yaml');
        $this->assertIsString($baseRouteBytes);
        $this->assertIsString($baseContractBytes);

        file_put_contents($this->workRoot . '/contract/openapi.yaml', "\n# chain second\n", FILE_APPEND);
        $secondBackup = $this->refreshRuntimeArtifacts(['sand-hello']);
        $second = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $assemblyRoot,
            new AssemblyConfig(releaseId: 'rel_chain_second', managedPlugins: ['sand-hello'], runtimeBackup: $secondBackup),
        );
        AssemblyPublisher::activate($second['candidate_dir'], $assemblyRoot, $pointerFile, 'rel_chain_base');

        file_put_contents($this->workRoot . '/contract/openapi.yaml', "\n# chain third\n", FILE_APPEND);
        $thirdBackup = $this->refreshRuntimeArtifacts(['sand-hello']);
        $third = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $assemblyRoot,
            new AssemblyConfig(releaseId: 'rel_chain_third', managedPlugins: ['sand-hello'], runtimeBackup: $thirdBackup),
        );
        AssemblyPublisher::activate($third['candidate_dir'], $assemblyRoot, $pointerFile, 'rel_chain_second');
        $thirdRouteBytes = file_get_contents($routeFile);
        $this->assertIsString($thirdRouteBytes);
        $this->assertNotSame($baseRouteBytes, $thirdRouteBytes);

        // 装配回退发生在宿主制品已回退到目标代次之后；仓内契约源由制品回退负责，
        // 装配层负责恢复随目标代次签名封入的运行期生成物。
        file_put_contents($this->workRoot . '/contract/openapi.yaml', $baseContractBytes);
        $rolled = AssemblyPublisher::rollback($assemblyRoot, $pointerFile, 'rel_chain_base', $verification);
        $this->assertSame('rel_chain_base', $rolled['release_id']);
        $this->assertSame($baseRouteBytes, file_get_contents($routeFile));
        $verified = GeneratedIntegrity::assertAssembly($pointerFile, $verification);
        $this->assertSame('rel_chain_base', $verified['release_id']);
    }

    public function testPluginConflictsBlockedBeforeRelease(): void
    {
        self::copyTree(self::fixtureDir('sand-hello'), $this->workRoot . '/server/plugin/sand-hello');
        $badDir = $this->workRoot . '/server/plugin/sand-rogue/contract';
        mkdir($badDir, 0o700, true);
        file_put_contents($badDir . '/openapi.yaml', <<<'YAML'
openapi: 3.1.0
info: {title: rogue, version: "0.1"}
x-error-catalog:
  WRONG_PREFIX_ERR: {http_status: 400, summary: 越界错误码}
x-connections:
  - name: hello_pg
    connections_per_process: 2
    ledger: per_connection
    outbox: none
    audit_sink: none
paths:
  /api/admin/v1/plugin/sand-rogue/items:
    get:
      operationId: sandHelloNotesIndex
      summary: 冲突操作
      x-handler: 'plugin\sandrogue\Http\RogueController::index'
      x-permission: sand_rogue:item:read
      responses: {'200': {description: ok}}
YAML);

        $assemblyRoot = $this->workRoot . '/assembly';
        $built = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $assemblyRoot,
            new AssemblyConfig(releaseId: 'rel_conflict', managedPlugins: ['sand-hello', 'sand-rogue']),
        );
        $this->assertSame('failed', $built['result']);
        $joined = implode("\n", $built['conflicts']);
        $this->assertStringContainsString('operationId sandHelloNotesIndex 冲突', $joined);
        $this->assertStringContainsString('命名连接 hello_pg 冲突', $joined);
        $this->assertStringContainsString('SAND_ROGUE_', $joined);
        $this->assertDirectoryDoesNotExist($assemblyRoot . '/candidates/rel_conflict');
    }

    public function testForeignRoutePrefixBlockedBeforeRelease(): void
    {
        $badDir = $this->workRoot . '/server/plugin/sand-rogue/contract';
        mkdir($badDir, 0o700, true);
        file_put_contents($badDir . '/openapi.yaml', <<<'YAML'
openapi: 3.1.0
info: {title: rogue, version: "0.1"}
paths:
  /api/admin/v1/system/hijack:
    get:
      operationId: rogueHijack
      summary: 越界路由
      x-handler: 'plugin\sandrogue\Http\RogueController::index'
      x-permission: sand_rogue:item:read
      responses: {'200': {description: ok}}
YAML);

        $assemblyRoot = $this->workRoot . '/assembly';
        $built = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $assemblyRoot,
            new AssemblyConfig(releaseId: 'rel_hijack', managedPlugins: ['sand-rogue']),
        );
        $this->assertSame('failed', $built['result']);
        $this->assertStringContainsString('/api/admin/v1/plugin/sand-rogue/', implode("\n", $built['problems']));
        $this->assertDirectoryDoesNotExist($assemblyRoot . '/candidates/rel_hijack');
    }

    public function testConnectionBudgetLimitBlocked(): void
    {
        self::copyTree(self::fixtureDir('sand-hello'), $this->workRoot . '/server/plugin/sand-hello');
        $assemblyRoot = $this->workRoot . '/assembly';
        $built = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $assemblyRoot,
            new AssemblyConfig(
                releaseId: 'rel_budget',
                managedPlugins: ['sand-hello'],
                maxConnections: 6,
            ),
        );
        $this->assertSame('failed', $built['result']);
        $this->assertStringContainsString('CONNECTION_BUDGET_EXCEEDED', implode("\n", $built['conflicts']));
    }

    public function testBuildConnectionLimitSurvivesWorkerCountChange(): void
    {
        self::copyTree(self::fixtureDir('sand-hello'), $this->workRoot . '/server/plugin/sand-hello');
        $this->refreshRuntimeArtifacts(['sand-hello']);
        $built = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $this->workRoot . '/assembly',
            new AssemblyConfig(
                releaseId: 'rel_budget_embedded',
                managedPlugins: ['sand-hello'],
                maxConnections: 8,
                workerProcesses: 1,
            ),
        );
        $this->assertSame('ok', $built['result']);

        $oneWorker = AssemblyManifest::verifyDirectory(
            $built['candidate_dir'],
            new AssemblyVerification(workerProcesses: 1),
        );
        $this->assertSame(8, $oneWorker['max_connections'] ?? null);

        try {
            AssemblyManifest::verifyDirectory(
                $built['candidate_dir'],
                new AssemblyVerification(workerProcesses: 2),
            );
            $this->fail('扩容到两个进程后仍必须按构建封入容量复核连接预算');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('多进程连接预算 14 超出数据库容量 8', $error->getMessage());
        }
    }

    public function testInvalidReleaseIdRejectedBeforeCandidateCreation(): void
    {
        $assemblyRoot = $this->workRoot . '/assembly';
        try {
            AssemblyBuilder::buildCandidate(
                $this->workRoot,
                $assemblyRoot,
                new AssemblyConfig(releaseId: '_staging', managedPlugins: []),
            );
            $this->fail('以下划线开头的代次标识必须在构建前拒绝');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('装配代次标识格式非法', $error->getMessage());
        }
        $this->assertDirectoryDoesNotExist($assemblyRoot . '/candidates/_staging');
    }

    public function testOverlappingPluginTablePrefixesBlocked(): void
    {
        foreach (
            [
                ['sand-foo' => 'foo', 'sand-foo-ext' => 'foo_ext'],
                ['sand-foo-ext' => 'foo_ext', 'sand-foo' => 'foo'],
            ] as $stems
        ) {
            $conflicts = ConflictCheck::check([], $stems);
            $this->assertStringContainsString('表前缀 sand_foo_ 与 sand_foo_ext_ 存在包含关系', implode("\n", $conflicts));
        }

        $this->assertSame([], ConflictCheck::check([], ['sand-foo' => 'foo', 'sand-foobar' => 'foobar']));
    }

    public function testManagedSourceHashIgnoresUnmanaged(): void
    {
        self::copyTree(self::fixtureDir('sand-hello'), $this->workRoot . '/server/plugin/sand-hello');
        $sources = SourceHash::sourcesOf($this->workRoot, $this->workRoot . '/server', []);
        $this->assertSame(['contract/openapi.yaml'], array_keys($sources));

        $withHello = SourceHash::sourcesOf($this->workRoot, $this->workRoot . '/server', ['sand-hello']);
        $this->assertSame(
            ['contract/openapi.yaml', 'server/plugin/sand-hello/contract/openapi.yaml'],
            array_keys($withHello),
        );
    }

    public function testFirstPublishUsesUnifiedCurrentJson(): void
    {
        $assemblyRoot = $this->workRoot . '/assembly';
        $built = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $assemblyRoot,
            new AssemblyConfig(releaseId: 'rel_first_publish', managedPlugins: []),
        );
        $pointerFile = AssemblyPublisher::pointerFile($assemblyRoot);
        $pointer = AssemblyPublisher::activate($built['candidate_dir'], $assemblyRoot, $pointerFile, '');

        $this->assertSame('current.json', basename($pointerFile));
        $this->assertFileExists($pointerFile);
        $this->assertSame('rel_first_publish', $pointer['release_id']);
        $this->assertArrayNotHasKey('release_dir', $pointer);
        $this->assertDirectoryExists($assemblyRoot . '/releases/rel_first_publish');
        $verified = GeneratedIntegrity::assertAssembly($pointerFile);
        $this->assertSame('rel_first_publish', $verified['release_id']);
    }

    public function testSamePreviousDoublePublishOnlyOneWins(): void
    {
        $assemblyRoot = $this->workRoot . '/assembly';
        $pointerFile = AssemblyPublisher::pointerFile($assemblyRoot);
        $base = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $assemblyRoot,
            new AssemblyConfig(releaseId: 'rel_race_base', managedPlugins: []),
        );
        AssemblyPublisher::activate($base['candidate_dir'], $assemblyRoot, $pointerFile, '');
        $a = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $assemblyRoot,
            new AssemblyConfig(releaseId: 'rel_race_a', managedPlugins: []),
        );
        $b = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $assemblyRoot,
            new AssemblyConfig(releaseId: 'rel_race_b', managedPlugins: []),
        );

        $pidA = pcntl_fork();
        if ($pidA === 0) {
            try {
                AssemblyPublisher::activate($a['candidate_dir'], $assemblyRoot, $pointerFile, 'rel_race_base');
                exit(0);
            } catch (\Throwable) {
                exit(1);
            }
        }
        $pidB = pcntl_fork();
        if ($pidB === 0) {
            try {
                AssemblyPublisher::activate($b['candidate_dir'], $assemblyRoot, $pointerFile, 'rel_race_base');
                exit(0);
            } catch (\Throwable) {
                exit(1);
            }
        }
        $statusA = 0;
        $statusB = 0;
        pcntl_waitpid($pidA, $statusA);
        pcntl_waitpid($pidB, $statusB);
        if (!is_int($statusA) || !is_int($statusB)) {
            $this->fail('并发子进程状态不可读');
        }
        $results = [pcntl_wexitstatus($statusA), pcntl_wexitstatus($statusB)];
        sort($results);

        $this->assertSame([0, 1], $results);
        $active = AssemblyPublisher::readPointer($pointerFile);
        $this->assertNotNull($active);
        $this->assertContains($active['release_id'], ['rel_race_a', 'rel_race_b']);
        $this->assertSame('rel_race_base', $active['previous_release_id']);
        GeneratedIntegrity::assertAssembly($pointerFile);
    }

    public function testPublishRollbackRaceLeavesAValidGeneration(): void
    {
        $assemblyRoot = $this->workRoot . '/assembly';
        $pointerFile = AssemblyPublisher::pointerFile($assemblyRoot);
        $base = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $assemblyRoot,
            new AssemblyConfig(releaseId: 'rel_pr_base', managedPlugins: []),
        );
        AssemblyPublisher::activate($base['candidate_dir'], $assemblyRoot, $pointerFile, '');
        $next = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $assemblyRoot,
            new AssemblyConfig(releaseId: 'rel_pr_next', managedPlugins: []),
        );
        AssemblyPublisher::activate($next['candidate_dir'], $assemblyRoot, $pointerFile, 'rel_pr_base');
        $publish = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $assemblyRoot,
            new AssemblyConfig(releaseId: 'rel_pr_publish', managedPlugins: []),
        );

        $pidPublish = pcntl_fork();
        if ($pidPublish === 0) {
            try {
                AssemblyPublisher::activate($publish['candidate_dir'], $assemblyRoot, $pointerFile, 'rel_pr_next');
                exit(0);
            } catch (\Throwable) {
                exit(1);
            }
        }
        $pidRollback = pcntl_fork();
        if ($pidRollback === 0) {
            try {
                AssemblyPublisher::rollback($assemblyRoot, $pointerFile, 'rel_pr_base');
                exit(0);
            } catch (\Throwable) {
                exit(1);
            }
        }
        $publishStatus = 0;
        $rollbackStatus = 0;
        pcntl_waitpid($pidPublish, $publishStatus);
        pcntl_waitpid($pidRollback, $rollbackStatus);
        if (!is_int($publishStatus) || !is_int($rollbackStatus)) {
            $this->fail('并发子进程状态不可读');
        }

        $this->assertContains(pcntl_wexitstatus($rollbackStatus), [0, 1]);
        $active = AssemblyPublisher::readPointer($pointerFile);
        $this->assertNotNull($active);
        $this->assertContains($active['release_id'], ['rel_pr_base', 'rel_pr_publish']);
        if ($active['release_id'] === 'rel_pr_base') {
            $this->assertSame(0, pcntl_wexitstatus($rollbackStatus));
        } else {
            $this->assertSame(0, pcntl_wexitstatus($publishStatus));
        }
        $verified = GeneratedIntegrity::assertAssembly($pointerFile);
        $this->assertSame($active['release_id'], $verified['release_id']);
    }

    public function testStaleLeaseCannotCommitAfterHigherFenceTakesOver(): void
    {
        $assemblyRoot = $this->workRoot . '/assembly';
        $pointerFile = AssemblyPublisher::pointerFile($assemblyRoot);
        $built = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $assemblyRoot,
            new AssemblyConfig(releaseId: 'rel_stale_lease', managedPlugins: []),
        );

        $stale = \Sandadmin\Contract\Build\AssemblyPublishLease::acquire($assemblyRoot, 0.05);
        usleep(120000);
        $current = \Sandadmin\Contract\Build\AssemblyPublishLease::acquire($assemblyRoot, 5.0);
        $this->assertSame($stale->fenceToken + 1, $current->fenceToken);

        try {
            AssemblyPublisher::activate(
                $built['candidate_dir'],
                $assemblyRoot,
                $pointerFile,
                '',
                null,
                $stale,
            );
            $this->fail('失效租约不应继续提交');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('ASSEMBLY_LEASE_LOST', $error->getMessage());
        }
        $this->assertDirectoryExists($built['candidate_dir']);
        $this->assertFileDoesNotExist($pointerFile);

        $pointer = AssemblyPublisher::activate(
            $built['candidate_dir'],
            $assemblyRoot,
            $pointerFile,
            '',
            null,
            $current,
        );
        $this->assertSame('rel_stale_lease', $pointer['release_id']);
        $current->release();
    }

    public function testAssemblyRootOutsideConfigTreeIsNeverScannedForPhp(): void
    {
        $serverRoot = $this->workRoot . '/server';
        $assemblyRoot = AssemblyPublisher::defaultRoot($serverRoot);
        $this->assertSame($serverRoot . '/assembly', $assemblyRoot);
        $this->assertFalse(str_starts_with($assemblyRoot . '/', $serverRoot . '/config/'));

        $marker = $this->workRoot . '/rogue-executed';
        $rogueDir = $assemblyRoot . '/candidates/rel_rogue';
        mkdir($rogueDir, 0o700, true);
        $payload = '<?php file_put_contents(' . var_export($marker, true) . ', "executed"); return ["enable" => true];' . "\n";
        file_put_contents($rogueDir . '/app.php', $payload);
        file_put_contents($rogueDir . '/route.generated.php', $payload);

        \Webman\Config::clear();
        \Webman\Config::load($serverRoot . '/config', ['route', 'container']);

        $this->assertFileDoesNotExist($marker);
    }

    public function testFreshDeploymentDoesNotRejectSignedInstancePluginsBeforeLedgerExists(): void
    {
        $method = new \ReflectionMethod(\Sandadmin\Bootstrap\ContractIntegrityGuard::class, 'expectedPlugins');

        $this->assertNull($method->invoke(null, $this->workRoot . '/server'));

        file_put_contents($this->workRoot . '/server/.env', "DB_HOST=127.0.0.1\nDB_PORT=1\n");
        $this->assertNull($method->invoke(null, $this->workRoot . '/server'));
    }

    public function testHostBaselineRequiresInstanceRebuildForInstalledPlugins(): void
    {
        $assemblyRoot = $this->workRoot . '/assembly';
        $baseline = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $assemblyRoot,
            new AssemblyConfig(
                releaseId: 'rel_host_baseline',
                managedPlugins: [],
                pluginSetMode: 'host_baseline',
            ),
        );
        $this->assertSame('ok', $baseline['result']);
        $manifest = AssemblyManifest::verifyDirectory(
            $baseline['candidate_dir'],
            new AssemblyVerification(expectedPlugins: []),
        );
        $this->assertSame('host_baseline', $manifest['plugin_set_mode']);

        try {
            AssemblyManifest::verifyDirectory(
                $baseline['candidate_dir'],
                new AssemblyVerification(expectedPlugins: ['sand-hello']),
            );
            $this->fail('已安装插件的实例不得直接启动干净宿主发行基线');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('干净宿主发行基线', $error->getMessage());
            $this->assertStringContainsString('upgrade-assembly.sh', $error->getMessage());
        }

        self::copyTree(self::fixtureDir('sand-hello'), $this->workRoot . '/server/plugin/sand-hello');
        $this->refreshRuntimeArtifacts(['sand-hello']);
        $instance = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $assemblyRoot,
            new AssemblyConfig(
                releaseId: 'rel_instance_upgrade',
                managedPlugins: ['sand-hello'],
                pluginSetMode: 'instance',
            ),
        );
        $this->assertSame('ok', $instance['result']);
        $upgraded = AssemblyManifest::verifyDirectory(
            $instance['candidate_dir'],
            new AssemblyVerification(expectedPlugins: ['sand-hello'], serverRoot: $this->workRoot . '/server'),
        );
        $this->assertSame('instance', $upgraded['plugin_set_mode']);
        $this->assertIsArray($upgraded['plugin_versions']);
        $this->assertArrayHasKey('sand-hello', $upgraded['plugin_versions']);
    }

    public function testRuntimeRefreshRebuildsOnlyGeneratedPluginFiles(): void
    {
        $pluginDir = $this->workRoot . '/server/plugin/sand-hello';
        self::copyTree(self::fixtureDir('sand-hello'), $pluginDir);
        $contractBytes = file_get_contents($pluginDir . '/contract/openapi.yaml');
        $manifestBytes = file_get_contents($pluginDir . '/manifest.json');
        $this->assertIsString($contractBytes);
        $this->assertIsString($manifestBytes);
        file_put_contents($pluginDir . '/config/route.generated.php', "<?php\n// stale\n");
        file_put_contents($pluginDir . '/config/route.php', "<?php\n// stale\n");

        $report = ContractBuild::build(
            $this->workRoot,
            write: true,
            managedPlugins: ['sand-hello'],
            runtimeOnly: true,
        );

        $this->assertSame('ok', $report['result'], implode("\n", array_merge($report['problems'], $report['conflicts'])));
        $generated = file_get_contents($pluginDir . '/config/route.generated.php');
        $shell = file_get_contents($pluginDir . '/config/route.php');
        $this->assertIsString($generated);
        $this->assertIsString($shell);
        $this->assertStringContainsString((string) $report['source_hash'], $generated);
        $this->assertStringContainsString('route.generated.php', $shell);
        $this->assertSame($contractBytes, file_get_contents($pluginDir . '/contract/openapi.yaml'));
        $this->assertSame($manifestBytes, file_get_contents($pluginDir . '/manifest.json'));
        $this->assertFileExists($this->workRoot . '/server/plugin/sandadmin/config/plugin-routes.generated.json');
        $this->assertFileDoesNotExist($this->workRoot . '/admin-web/src/api/v1/contract.generated.ts');
        $this->assertDirectoryDoesNotExist($this->workRoot . '/server/plugin/sandadmin/tests/Contract/Generated');
    }

    public function testAssemblyRuntimeIgnoresUnmanagedPluginContracts(): void
    {
        $pluginDir = $this->workRoot . '/server/plugin/sand-hello';
        self::copyTree(self::fixtureDir('sand-hello'), $pluginDir);
        $refresh = ContractBuild::build(
            $this->workRoot,
            write: true,
            managedPlugins: ['sand-hello'],
            runtimeOnly: true,
        );
        $this->assertSame('ok', $refresh['result'], implode("\n", array_merge($refresh['problems'], $refresh['conflicts'])));

        $assemblyRoot = $this->workRoot . '/assembly';
        $config = new AssemblyConfig(releaseId: 'rel_managed_hash', managedPlugins: ['sand-hello']);
        $built = AssemblyBuilder::buildCandidate($this->workRoot, $assemblyRoot, $config);
        $this->assertSame('ok', $built['result']);
        $pointerFile = AssemblyPublisher::pointerFile($assemblyRoot);
        AssemblyPublisher::activate(
            $built['candidate_dir'],
            $assemblyRoot,
            $pointerFile,
            '',
            $config->verification($this->workRoot . '/server'),
        );
        AssemblyRuntime::mount($pointerFile, $config->verification($this->workRoot . '/server'));

        self::copyTree(self::fixtureDir('sand-hello'), $this->workRoot . '/server/plugin/sand-ignored');
        GeneratedIntegrity::assert($this->workRoot . '/server');
        $this->addToAssertionCount(1);
    }

    public function testRuntimeArtifactBackupRestoresChangedAndMissingFiles(): void
    {
        $refresh = ContractBuild::build(
            $this->workRoot,
            write: true,
            managedPlugins: [],
            runtimeOnly: true,
        );
        $this->assertSame('ok', $refresh['result'], implode("\n", array_merge($refresh['problems'], $refresh['conflicts'])));
        $routeRel = 'server/plugin/sandadmin/config/route.generated.php';
        $budgetRel = 'server/plugin/sandadmin/config/connection-budget.generated.json';
        $routeFile = $this->workRoot . '/' . $routeRel;
        $budgetFile = $this->workRoot . '/' . $budgetRel;
        $routeBytes = file_get_contents($routeFile);
        $budgetBytes = file_get_contents($budgetFile);
        $this->assertIsString($routeBytes);
        $this->assertIsString($budgetBytes);

        $backup = RuntimeArtifactBackup::capture($this->workRoot, ContractBuild::runtimeArtifactPaths());
        file_put_contents($routeFile, "<?php\n// broken\n");
        unlink($budgetFile);
        $backup->restore();

        $this->assertSame($routeBytes, file_get_contents($routeFile));
        $this->assertSame($budgetBytes, file_get_contents($budgetFile));
    }

    public function testFailedActivatedRefreshRestoresHostArtifacts(): void
    {
        $refresh = ContractBuild::build(
            $this->workRoot,
            write: true,
            managedPlugins: [],
            runtimeOnly: true,
        );
        $this->assertSame('ok', $refresh['result'], implode("\n", array_merge($refresh['problems'], $refresh['conflicts'])));
        [$signingKey, $trustFile] = self::ed25519TrustFixture($this->workRoot);
        $assemblyRoot = $this->workRoot . '/assembly';
        $baseConfig = new AssemblyConfig(
            releaseId: 'rel_base',
            managedPlugins: [],
            buildKind: 'compiled',
            signingKey: $signingKey,
            signingKeyId: 'unit-assembly-v1',
            trustFile: $trustFile,
            pluginSetMode: 'host_baseline',
        );
        $baseline = AssemblyBuilder::buildCandidate($this->workRoot, $assemblyRoot, $baseConfig);
        $this->assertSame('ok', $baseline['result']);
        $pointerFile = AssemblyPublisher::pointerFile($assemblyRoot);
        AssemblyPublisher::activate(
            $baseline['candidate_dir'],
            $assemblyRoot,
            $pointerFile,
            '',
            $baseConfig->verification($this->workRoot . '/server'),
        );
        $routeFile = $this->workRoot . '/server/plugin/sandadmin/config/route.generated.php';
        $invokerFile = $this->workRoot . '/server/plugin/sandadmin/src/Contract/Generated/PluginHttpInvoker.php';
        $routeBytes = file_get_contents($routeFile);
        $invokerBytes = file_get_contents($invokerFile);
        $this->assertIsString($routeBytes);
        $this->assertIsString($invokerBytes);

        self::copyTree(self::fixtureDir('sand-hello'), $this->workRoot . '/server/plugin/sand-hello');
        mkdir($this->workRoot . '/server/vendor', 0o755, true);
        file_put_contents(
            $this->workRoot . '/server/vendor/autoload.php',
            '<?php require ' . var_export(self::repoRoot() . '/server/vendor/autoload.php', true) . ";\n",
        );
        mkdir($this->workRoot . '/tools', 0o755, true);
        copy(self::repoRoot() . '/tools/contract-build', $this->workRoot . '/tools/contract-build');

        $falseBin = is_executable('/usr/bin/false') ? '/usr/bin/false' : '/bin/false';
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->workRoot . '/tools/contract-build')
            . ' --assembly ' . escapeshellarg($assemblyRoot)
            . ' --activate --build-kind compiled --plugin-set-mode instance'
            . ' --managed-plugins sand-hello --refresh-host-artifacts'
            . ' --release-id rel_failed_refresh'
            . ' --signing-command ' . escapeshellarg($falseBin) . ' --signing-key-id unit-assembly-v1'
            . ' --trust-root ' . escapeshellarg($trustFile) . ' 2>&1';
        $output = [];
        $exitCode = 0;
        exec($command, $output, $exitCode);

        $this->assertSame(1, $exitCode, implode("\n", $output));
        $this->assertStringContainsString('装配外部签名命令执行失败', implode("\n", $output));
        $this->assertSame($routeBytes, file_get_contents($routeFile));
        $this->assertSame($invokerBytes, file_get_contents($invokerFile));
        $active = GeneratedIntegrity::assertAssembly(
            $pointerFile,
            $baseConfig->verification($this->workRoot . '/server'),
        );
        $this->assertSame('rel_base', $active['release_id']);
        $this->assertDirectoryDoesNotExist($assemblyRoot . '/candidates/rel_failed_refresh');
    }

    public function testRefreshDoesNotOverwriteSharedArtifactsBeforePublishLease(): void
    {
        $refresh = ContractBuild::build(
            $this->workRoot,
            write: true,
            managedPlugins: [],
            runtimeOnly: true,
        );
        $this->assertSame('ok', $refresh['result'], implode("\n", array_merge($refresh['problems'], $refresh['conflicts'])));
        [, $trustFile] = self::ed25519TrustFixture($this->workRoot);
        $assemblyRoot = $this->workRoot . '/assembly';
        $routeFile = $this->workRoot . '/server/plugin/sandadmin/config/route.generated.php';
        $routeBytes = file_get_contents($routeFile);
        $this->assertIsString($routeBytes);

        self::copyTree(self::fixtureDir('sand-hello'), $this->workRoot . '/server/plugin/sand-hello');
        mkdir($this->workRoot . '/server/vendor', 0o755, true);
        file_put_contents(
            $this->workRoot . '/server/vendor/autoload.php',
            '<?php require ' . var_export(self::repoRoot() . '/server/vendor/autoload.php', true) . ";\n",
        );
        mkdir($this->workRoot . '/tools', 0o755, true);
        copy(self::repoRoot() . '/tools/contract-build', $this->workRoot . '/tools/contract-build');

        $lease = \Sandadmin\Contract\Build\AssemblyPublishLease::acquire($assemblyRoot, 30.0);
        try {
            $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->workRoot . '/tools/contract-build')
                . ' --assembly ' . escapeshellarg($assemblyRoot)
                . ' --activate --build-kind compiled --plugin-set-mode instance'
                . ' --managed-plugins sand-hello --refresh-host-artifacts'
                . ' --release-id rel_blocked_before_lease'
                . ' --signing-command /bin/false --signing-key-id unit-assembly-v1'
                . ' --trust-root ' . escapeshellarg($trustFile) . ' 2>&1';
            $output = [];
            $exitCode = 0;
            exec($command, $output, $exitCode);
        } finally {
            $lease->release();
        }

        $this->assertSame(1, $exitCode, implode("\n", $output));
        $this->assertStringContainsString('ASSEMBLY_LEASE_BUSY', implode("\n", $output));
        $this->assertSame($routeBytes, file_get_contents($routeFile));
    }

    public function testConcurrentUpgradeLoserDoesNotRestoreOverWinningGeneration(): void
    {
        $refresh = ContractBuild::build(
            $this->workRoot,
            write: true,
            managedPlugins: [],
            runtimeOnly: true,
        );
        $this->assertSame('ok', $refresh['result'], implode("\n", array_merge($refresh['problems'], $refresh['conflicts'])));
        [$signingKey, $trustFile] = self::ed25519TrustFixture($this->workRoot);
        $assemblyRoot = $this->workRoot . '/assembly';
        $baseConfig = new AssemblyConfig(
            releaseId: 'rel_race_base',
            managedPlugins: [],
            buildKind: 'compiled',
            signingKey: $signingKey,
            signingKeyId: 'unit-assembly-v1',
            trustFile: $trustFile,
            pluginSetMode: 'host_baseline',
        );
        $baseline = AssemblyBuilder::buildCandidate($this->workRoot, $assemblyRoot, $baseConfig);
        $this->assertSame('ok', $baseline['result']);
        $pointerFile = AssemblyPublisher::pointerFile($assemblyRoot);
        AssemblyPublisher::activate(
            $baseline['candidate_dir'],
            $assemblyRoot,
            $pointerFile,
            '',
            $baseConfig->verification($this->workRoot . '/server'),
        );

        self::copyTree(self::fixtureDir('sand-hello'), $this->workRoot . '/server/plugin/sand-hello');
        mkdir($this->workRoot . '/server/vendor', 0o755, true);
        file_put_contents(
            $this->workRoot . '/server/vendor/autoload.php',
            '<?php require ' . var_export(self::repoRoot() . '/server/vendor/autoload.php', true) . ";\n",
        );
        mkdir($this->workRoot . '/tools', 0o755, true);
        copy(self::repoRoot() . '/tools/contract-build', $this->workRoot . '/tools/contract-build');

        $gateFile = $this->workRoot . '/signer-gate';
        $writeSigner = function (string $path, bool $blocking) use ($signingKey, $gateFile): void {
            $code = <<<'PHP'
#!/usr/bin/env php
<?php

declare(strict_types=1);

if (__BLOCKING__) {
    while (!is_file(__GATE_FILE__)) {
        usleep(100000);
    }
}
$payload = file_get_contents($argv[1]);
$secret = base64_decode('__SECRET__', true);
if (!is_string($payload) || !is_string($secret)) {
    exit(2);
}
$signature = sodium_crypto_sign_detached($payload, $secret);
echo json_encode(['alg' => 'Ed25519', 'kid' => $argv[2], 'sig' => base64_encode($signature)], JSON_UNESCAPED_SLASHES);
PHP;
            $code = str_replace(
                ['__BLOCKING__', '__GATE_FILE__', '__SECRET__'],
                [$blocking ? 'true' : 'false', var_export($gateFile, true), $signingKey],
                $code,
            );
            file_put_contents($path, $code);
            chmod($path, 0o700);
        };
        $blockingSigner = $this->workRoot . '/blocking-signer.php';
        $immediateSigner = $this->workRoot . '/immediate-signer.php';
        $writeSigner($blockingSigner, true);
        $writeSigner($immediateSigner, false);

        $tool = $this->workRoot . '/tools/contract-build';
        $firstArgs = [
            PHP_BINARY,
            $tool,
            '--assembly', $assemblyRoot,
            '--activate',
            '--build-kind', 'compiled',
            '--plugin-set-mode', 'instance',
            '--managed-plugins', 'sand-hello',
            '--refresh-host-artifacts',
            '--release-id', 'rel_race_stale',
            '--expected-previous', 'rel_race_base',
            '--signing-command', $blockingSigner,
            '--signing-key-id', 'unit-assembly-v1',
            '--trust-root', $trustFile,
        ];
        $process = proc_open(
            $firstArgs,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->workRoot,
        );
        $this->assertIsResource($process);
        fclose($pipes[0]);

        $pluginRoutesFile = $this->workRoot . '/server/plugin/sandadmin/config/plugin-routes.generated.json';
        $deadline = microtime(true) + 10;
        $refreshed = false;
        while (microtime(true) < $deadline) {
            $raw = is_file($pluginRoutesFile) ? file_get_contents($pluginRoutesFile) : false;
            if (is_string($raw) && str_contains($raw, 'sand-hello') && is_file($assemblyRoot . '/.publish/lease.json')) {
                $refreshed = true;
                break;
            }
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            usleep(50000);
        }
        $this->assertTrue($refreshed, '第一位升级方未进入签名等待或未刷新宿主产物');

        $leaseFile = $assemblyRoot . '/.publish/lease.json';
        $lease = json_decode((string) file_get_contents($leaseFile), true);
        $this->assertIsArray($lease);
        $lease['expires_at'] = 0.0;
        file_put_contents($leaseFile, json_encode($lease, JSON_UNESCAPED_SLASHES));

        $secondCommand = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tool)
            . ' --assembly ' . escapeshellarg($assemblyRoot)
            . ' --activate --build-kind compiled --plugin-set-mode instance'
            . ' --managed-plugins sand-hello --refresh-host-artifacts'
            . ' --release-id rel_race_winner --expected-previous rel_race_base'
            . ' --signing-command ' . escapeshellarg($immediateSigner)
            . ' --signing-key-id unit-assembly-v1'
            . ' --trust-root ' . escapeshellarg($trustFile) . ' 2>&1';
        $secondOutput = [];
        $secondCode = 0;
        exec($secondCommand, $secondOutput, $secondCode);
        $this->assertSame(0, $secondCode, implode("\n", $secondOutput));

        file_put_contents($gateFile, 'go');
        $firstStdout = stream_get_contents($pipes[1]);
        $firstStderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $firstCode = proc_close($process);
        $firstOutput = (is_string($firstStdout) ? $firstStdout : '') . (is_string($firstStderr) ? $firstStderr : '');
        $this->assertSame(1, $firstCode, $firstOutput);
        $this->assertStringContainsString('ASSEMBLY_LEASE_LOST', $firstOutput);

        $verification = new AssemblyVerification(
            trustFile: $trustFile,
            expectedPlugins: ['sand-hello'],
            requireSignature: true,
            expectedBuildKind: 'compiled',
            serverRoot: $this->workRoot . '/server',
        );
        $active = GeneratedIntegrity::assertAssembly($pointerFile, $verification);
        $this->assertSame('rel_race_winner', $active['release_id']);
        $probe = $this->probeRouteGeneration($pointerFile, 'GET', '/api/admin/v1/plugin/sand-hello/notes');
        $this->assertSame('rel_race_winner', $probe['release_id']);
        $this->assertSame(1, $probe['route_status']);
        $this->assertSame('rel_race_winner', $probe['health_release']);
    }

    public function testHostBaselineRejectsManagedPlugins(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('干净宿主发行基线必须是零插件装配');
        new AssemblyConfig(
            releaseId: 'rel_bad_baseline',
            managedPlugins: ['sand-hello'],
            pluginSetMode: 'host_baseline',
        );
    }

    public function testPublishLeaseDirectoryIsServiceReadable(): void
    {
        $assemblyRoot = $this->workRoot . '/assembly';
        $lease = \Sandadmin\Contract\Build\AssemblyPublishLease::acquire($assemblyRoot);
        $lease->release();
        $lockDir = $assemblyRoot . '/.publish';
        clearstatcache(true, $lockDir);
        $this->assertSame('755', decoct(fileperms($lockDir) & 0o777));
    }

    public function testPublishLeaseRepairsLegacyOwnerOnlyDirectoryMode(): void
    {
        $assemblyRoot = $this->workRoot . '/assembly';
        mkdir($assemblyRoot . '/.publish', 0o700, true);
        $lease = \Sandadmin\Contract\Build\AssemblyPublishLease::acquire($assemblyRoot);
        $lease->release();
        $lockDir = $assemblyRoot . '/.publish';
        clearstatcache(true, $lockDir);
        $this->assertSame('755', decoct(fileperms($lockDir) & 0o777));
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testLedgerRebuildUsesMaintenanceConfigChannel(): void
    {
        $server = $this->workRoot . '/ledger-server';
        mkdir($server . '/config/plugin/sandadmin', 0o700, true);
        mkdir($server . '/plugin/sandadmin/src', 0o700, true);
        mkdir($server . '/plugin/sandadmin/config', 0o700, true);
        file_put_contents($server . '/plugin/sandadmin/config/assembly.php', "<?php\nreturn ['enabled' => false];\n");
        file_put_contents($server . '/config/plugin/sandadmin/assembly.php', "<?php\nreturn ['enabled' => true];\n");
        file_put_contents(
            $server . '/config/app.php',
            "<?php\n\Sandadmin\Infra\AssemblyConfig::assertMounted(" . var_export($server, true) . ");\nreturn ['enable' => true];\n",
        );
        file_put_contents(
            $server . '/config/database.php',
            <<<'PHP'
<?php

declare(strict_types=1);

return [
    'default' => 'pgsql',
    'connections' => [
        'pgsql' => [
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => 1,
            'database' => 'sand_missing',
            'username' => 'sand_missing',
            'password' => '',
            'charset' => 'utf8',
            'connect_timeout' => 1,
            'app_env' => 'test',
            'connection_mode' => 'direct',
            'allow_insecure_transport' => false,
            'insecure_transport_ref' => '',
            'tls' => ['mode' => 'disable', 'ca' => '', 'cert' => '', 'key' => ''],
        ],
    ],
];
PHP,
        );

        try {
            AssemblyPluginSetProvider::installedPluginsForServer($server);
            $this->fail('不存在的数据库不应读出插件账本');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('权威插件安装状态不可读', $error->getMessage());
            $this->assertStringNotContainsString('数据库运行配置不可读', $error->getMessage());
        }
    }

    public function testInstalledPluginLedgerIsAuthoritativeAndAcceptsEnabledAndLegacyInstalled(): void
    {
        $connection = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE sand_system_plugin (code VARCHAR(64), state VARCHAR(32))');
        foreach ([
            ['sand-zeta', 'enabled'],
            ['sand-hello', 'installed'],
            ['sand-disabled', 'disabled'],
            ['sandadmin', 'installed'],
        ] as [$code, $state]) {
            $connection->insert('sand_system_plugin', ['code' => $code, 'state' => $state]);
        }

        $this->assertSame(
            ['sand-hello', 'sand-zeta'],
            AssemblyPluginSetProvider::installedPluginsInConnection($connection),
        );
        $connection->close();
    }

    public function testEd25519TrustAndMissingSignatureFailClosed(): void
    {
        $assemblyRoot = $this->workRoot . '/assembly';
        [$signingKey, $trustFile] = self::ed25519TrustFixture($this->workRoot);
        $config = new AssemblyConfig(
            releaseId: 'rel_signed_unit',
            managedPlugins: [],
            signingKey: $signingKey,
            signingKeyId: 'unit-assembly-v1',
            trustFile: $trustFile,
        );
        $signed = AssemblyBuilder::buildCandidate($this->workRoot, $assemblyRoot, $config);
        $this->assertSame('ok', $signed['result']);
        $manifest = AssemblyManifest::verifyDirectory(
            $signed['candidate_dir'],
            new AssemblyVerification(trustFile: $trustFile, requireSignature: true),
        );
        $signature = $manifest['signature'] ?? null;
        $this->assertIsArray($signature);
        $this->assertSame('Ed25519', $signature['alg'] ?? null);
        $this->assertSame('unit-assembly-v1', $signature['kid'] ?? null);
        $this->assertArrayHasKey('host_file_sha256', $manifest);

        $wrongPair = sodium_crypto_sign_keypair();
        $wrongTrust = $this->workRoot . '/wrong-trust.json';
        file_put_contents($wrongTrust, json_encode([
            'version' => 1,
            'keys' => [[
                'alg' => 'Ed25519',
                'kid' => 'unit-assembly-v1',
                'public_key' => base64_encode(sodium_crypto_sign_publickey($wrongPair)),
            ]],
            'revoked_kids' => [],
        ]) . "\n");
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('签名校验失败');
        AssemblyManifest::verifyDirectory(
            $signed['candidate_dir'],
            new AssemblyVerification(trustFile: $wrongTrust, requireSignature: true),
        );
    }

    public function testUnsignedArtifactRejectedWhenSignatureRequired(): void
    {
        $assemblyRoot = $this->workRoot . '/assembly';
        [$signingKey, $trustFile] = self::ed25519TrustFixture($this->workRoot);
        $this->assertNotEmpty($signingKey);
        $built = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $assemblyRoot,
            new AssemblyConfig(releaseId: 'rel_unsigned_unit', managedPlugins: []),
        );
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('缺少必需签名');
        AssemblyManifest::verifyDirectory(
            $built['candidate_dir'],
            new AssemblyVerification(trustFile: $trustFile, requireSignature: true),
        );
    }

    public function testPluginPackageMetadataAndRouteEntryAreMandatory(): void
    {
        $pluginDir = $this->workRoot . '/server/plugin/sand-hello';
        self::copyTree(self::fixtureDir('sand-hello'), $pluginDir);
        unlink($pluginDir . '/manifest.json');
        $missingManifest = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $this->workRoot . '/assembly-a',
            new AssemblyConfig(releaseId: 'rel_no_manifest', managedPlugins: ['sand-hello']),
        );
        $this->assertSame('failed', $missingManifest['result']);
        $this->assertStringContainsString('manifest.json', implode("\n", $missingManifest['problems']));

        AssemblyBuilder::removeTree($pluginDir);
        self::copyTree(self::fixtureDir('sand-hello'), $pluginDir);
        unlink($pluginDir . '/config/route.generated.php');
        $missingEntry = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $this->workRoot . '/assembly-b',
            new AssemblyConfig(releaseId: 'rel_no_route_entry', managedPlugins: ['sand-hello']),
        );
        $this->assertSame('failed', $missingEntry['result']);
        $this->assertStringContainsString('缺少登记入口', implode("\n", $missingEntry['problems']));
    }

    public function testExistingCandidateIsNeverDeletedOrReused(): void
    {
        $assemblyRoot = $this->workRoot . '/assembly';
        $candidate = $assemblyRoot . '/candidates/rel_taken';
        mkdir($candidate, 0o700, true);
        file_put_contents($candidate . '/sentinel', 'keep');

        $built = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $assemblyRoot,
            new AssemblyConfig(releaseId: 'rel_taken', managedPlugins: []),
        );

        $this->assertSame('failed', $built['result']);
        $this->assertStringContainsString('ASSEMBLY_CANDIDATE_EXISTS', implode("\n", $built['problems']));
        $this->assertSame('keep', file_get_contents($candidate . '/sentinel'));
    }

    public function testMultiProcessConnectionBudgetUsesTotalCapacity(): void
    {
        self::copyTree(self::fixtureDir('sand-hello'), $this->workRoot . '/server/plugin/sand-hello');
        $built = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $this->workRoot . '/assembly',
            new AssemblyConfig(
                releaseId: 'rel_budget_multi',
                managedPlugins: ['sand-hello'],
                maxConnections: 10,
                workerProcesses: 2,
            ),
        );

        $this->assertSame('failed', $built['result']);
        $this->assertStringContainsString('2 个进程共需 14 个数据库连接', implode("\n", $built['conflicts']));
    }

    public function testAssemblyRuntimeBindsGenerationAndWorkerReleaseId(): void
    {
        self::copyTree(self::fixtureDir('sand-hello'), $this->workRoot . '/server/plugin/sand-hello');
        $this->refreshRuntimeArtifacts(['sand-hello']);
        $assemblyRoot = $this->workRoot . '/assembly';
        $config = new AssemblyConfig(releaseId: 'rel_runtime', managedPlugins: ['sand-hello']);
        $built = AssemblyBuilder::buildCandidate($this->workRoot, $assemblyRoot, $config);
        $pointerFile = AssemblyPublisher::pointerFile($assemblyRoot);
        AssemblyPublisher::activate(
            $built['candidate_dir'],
            $assemblyRoot,
            $pointerFile,
            '',
            $config->verification($this->workRoot . '/server'),
        );

        $runtime = AssemblyRuntime::mount($pointerFile, $config->verification($this->workRoot . '/server'));
        $this->assertSame('rel_runtime', $runtime->releaseId());
        $this->assertContains('plugin/sand-hello/config/route.php', $runtime->routeEntries());
        $frontend = $runtime->frontendManifest();
        $plugins = $frontend['plugins'] ?? [];
        $this->assertIsArray($plugins);
        $hello = $plugins['sand-hello'] ?? null;
        $this->assertIsArray($hello);
        $this->assertSame('0.1.0', $hello['version'] ?? null);
        $catalog = PluginExecutionCatalog::fromDefaultFile();
        $this->assertSame(
            'sand-hello',
            $catalog->pluginForHttp('GET', '/api/admin/v1/plugin/sand-hello/notes', 'plugin\\sandhello\\app\\controller\\NoteController::index'),
        );

        $response = ReadinessProbe::respond(new ReadinessReport(true, null, true, 0, 0, null, null, true), 'ready');
        $body = json_decode($response->rawBody(), true);
        $this->assertIsArray($body);
        $this->assertSame('rel_runtime', $body['release_id'] ?? null);
        $this->assertSame('rel_runtime', $response->getHeader('X-Assembly-Release'));
    }

    public function testActualRouteResolutionFollowsPublishAndRollbackGeneration(): void
    {
        self::copyTree(self::fixtureDir('sand-hello'), $this->workRoot . '/server/plugin/sand-hello');
        $assemblyRoot = $this->workRoot . '/assembly';
        $pointerFile = AssemblyPublisher::pointerFile($assemblyRoot);

        $baseBackup = $this->refreshRuntimeArtifacts([]);
        $base = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $assemblyRoot,
            new AssemblyConfig(releaseId: 'rel_route_base', managedPlugins: [], runtimeBackup: $baseBackup),
        );
        AssemblyPublisher::activate($base['candidate_dir'], $assemblyRoot, $pointerFile, '');
        $before = $this->probeRouteGeneration($pointerFile, 'GET', '/api/admin/v1/plugin/sand-hello/notes');
        $this->assertSame('rel_route_base', $before['release_id']);
        $this->assertSame(0, $before['route_status']);
        $this->assertSame(503, $before['health_status']);
        $this->assertSame('rel_route_base', $before['health_release']);
        $this->assertSame('rel_route_base', $before['body_release']);

        $runtimeBackup = $this->refreshRuntimeArtifacts(['sand-hello']);
        $next = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $assemblyRoot,
            new AssemblyConfig(releaseId: 'rel_route_next', managedPlugins: ['sand-hello'], runtimeBackup: $runtimeBackup),
        );
        AssemblyPublisher::activate($next['candidate_dir'], $assemblyRoot, $pointerFile, 'rel_route_base');
        $afterPublish = $this->probeRouteGeneration($pointerFile, 'GET', '/api/admin/v1/plugin/sand-hello/notes');
        $this->assertSame('rel_route_next', $afterPublish['release_id']);
        $this->assertSame(1, $afterPublish['route_status']);
        $this->assertSame(503, $afterPublish['health_status']);
        $this->assertSame('rel_route_next', $afterPublish['health_release']);
        $this->assertSame('rel_route_next', $afterPublish['body_release']);

        AssemblyPublisher::rollback(
            $assemblyRoot,
            $pointerFile,
            'rel_route_base',
            new AssemblyVerification(serverRoot: $this->workRoot . '/server'),
        );
        $afterRollback = $this->probeRouteGeneration($pointerFile, 'GET', '/api/admin/v1/plugin/sand-hello/notes');
        $this->assertSame('rel_route_base', $afterRollback['release_id']);
        $this->assertSame(0, $afterRollback['route_status']);
        $this->assertSame(503, $afterRollback['health_status']);
        $this->assertSame('rel_route_base', $afterRollback['health_release']);
        $this->assertSame('rel_route_base', $afterRollback['body_release']);
    }

    /**
     * 在独立 PHP 进程里挂载指定代次并让 Webman/FastRoute 做真实路由解析。
     * 独立进程模拟 worker 重载，避免 require_once 的路由表无法在同进程卸载。
     *
     * @return array{release_id: string, route_status: int, health_status: ?int, health_release: ?string, body_release: ?string}
     */
    private function probeRouteGeneration(string $pointerFile, string $method, string $path): array
    {
        $script = $this->workRoot . '/probe-route.php';
        $code = <<<'PHP'
<?php

declare(strict_types=1);

require $argv[5] . '/server/vendor/autoload.php';

use Sandadmin\Application\Plugin\PluginExecutionCatalog;
use Sandadmin\Contract\AssemblyRuntime;
use Sandadmin\Contract\Build\AssemblyVerification;
use Webman\Route;

$runtime = AssemblyRuntime::mount($argv[1], new AssemblyVerification(serverRoot: $argv[2]));
$paths = [];
foreach ($runtime->routeEntries() as $entry) {
    $dir = $argv[2] . '/' . dirname($entry);
    if (is_dir($dir) && !in_array($dir, $paths, true)) {
        $paths[] = $dir;
    }
}
defined('SAND_CONTRACT_ROUTE_LOAD') || define('SAND_CONTRACT_ROUTE_LOAD', true);
Route::load($paths);
$dispatched = Route::dispatch($argv[3], $argv[4]);
\Webman\Config::clear();
\Webman\Config::load($argv[2] . '/config');
$health = Route::dispatch('GET', '/health/ready');
$healthStatus = null;
$healthRelease = null;
$bodyRelease = null;
$healthCallback = is_array($health) && is_array($health[1] ?? null) ? ($health[1]['callback'] ?? null) : null;
if (is_array($health) && ($health[0] ?? null) === 1 && is_callable($healthCallback)) {
    $response = $healthCallback(new \support\Request("GET /health/ready HTTP/1.1\r\nHost: assembly.test\r\n\r\n"));
    if ($response instanceof \Webman\Http\Response) {
        $healthStatus = $response->getStatusCode();
        $healthRelease = $response->getHeader('X-Assembly-Release');
        $body = json_decode($response->rawBody(), true);
        $bodyRelease = is_array($body) && is_string($body['release_id'] ?? null) ? $body['release_id'] : null;
    }
}
echo json_encode([
    'release_id' => $runtime->releaseId(),
    'route_status' => is_array($dispatched) && isset($dispatched[0]) ? $dispatched[0] : -1,
    'health_status' => $healthStatus,
    'health_release' => $healthRelease,
    'body_release' => $bodyRelease,
], JSON_THROW_ON_ERROR);
PHP;
        file_put_contents($script, $code);
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script)
            . ' ' . escapeshellarg($pointerFile)
            . ' ' . escapeshellarg($this->workRoot . '/server')
            . ' ' . escapeshellarg($method)
            . ' ' . escapeshellarg($path)
            . ' ' . escapeshellarg(self::repoRoot())
            . ' 2>&1';
        $output = [];
        $exitCode = 1;
        exec($command, $output, $exitCode);
        $this->assertSame(0, $exitCode, implode("\n", $output));
        $decoded = json_decode(implode("\n", $output), true);
        $this->assertIsArray($decoded);
        $this->assertIsString($decoded['release_id'] ?? null);
        $this->assertIsInt($decoded['route_status'] ?? null);

        return [
            'release_id' => $decoded['release_id'],
            'route_status' => $decoded['route_status'],
            'health_status' => is_int($decoded['health_status'] ?? null) ? $decoded['health_status'] : null,
            'health_release' => is_string($decoded['health_release'] ?? null) ? $decoded['health_release'] : null,
            'body_release' => is_string($decoded['body_release'] ?? null) ? $decoded['body_release'] : null,
        ];
    }

    /**
     * @param list<string> $managedPlugins
     * @return array<string, mixed>
     */
    private function refreshRuntimeArtifacts(array $managedPlugins): array
    {
        $report = ContractBuild::build(
            $this->workRoot,
            write: true,
            managedPlugins: $managedPlugins,
            runtimeOnly: true,
        );
        $this->assertSame('ok', $report['result'], implode("\n", array_merge($report['problems'], $report['conflicts'])));
        $backup = RuntimeArtifactBackup::capture($this->workRoot, ContractBuild::runtimeArtifactPaths($managedPlugins));

        return $backup->toDocument();
    }

    /** @return array{0: string, 1: string} 私钥 base64、受信根文件 */
    private static function ed25519TrustFixture(string $workRoot): array
    {
        $keypair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($keypair);
        $public = sodium_crypto_sign_publickey($keypair);
        $trustFile = $workRoot . '/assembly-trust.json';
        $json = json_encode([
            'version' => 1,
            'keys' => [[
                'alg' => 'Ed25519',
                'kid' => 'unit-assembly-v1',
                'public_key' => base64_encode($public),
            ]],
            'revoked_kids' => [],
        ], JSON_UNESCAPED_SLASHES);
        self::assertIsString($json);
        file_put_contents($trustFile, $json . "\n");

        return [base64_encode($secret), $trustFile];
    }

    private static function repoRoot(): string
    {
        return dirname(__DIR__, 6);
    }

    private static function fixtureDir(string $app): string
    {
        return self::repoRoot() . '/server/plugin/sandadmin/tests/Fixtures/plugin/' . $app;
    }

    /** @return array<string, mixed> */
    private static function readJson(string $path): array
    {
        $raw = file_get_contents($path);
        self::assertIsString($raw);
        $decoded = json_decode($raw, true);
        self::assertIsArray($decoded);
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /** @return array<string, string> */
    private static function snapshotDir(string $dir): array
    {
        $hashes = [];
        $prefixLen = strlen(rtrim($dir, '/')) + 1;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                continue;
            }
            $rel = substr($file->getPathname(), $prefixLen);
            $hashes[$rel] = SourceHash::hashFile($file->getPathname());
        }
        ksort($hashes);

        return $hashes;
    }

    private static function copyTree(string $source, string $target): void
    {
        if (!is_dir($target)) {
            mkdir($target, 0o755, true);
        }
        $entries = scandir($source);
        if ($entries === false) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $from = $source . '/' . $entry;
            $to = $target . '/' . $entry;
            if (is_dir($from)) {
                self::copyTree($from, $to);
            } else {
                copy($from, $to);
            }
        }
    }
}
