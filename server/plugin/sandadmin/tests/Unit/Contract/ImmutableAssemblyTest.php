<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Contract;

use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Build\AssemblyBuilder;
use Sandadmin\Contract\Build\AssemblyConfig;
use Sandadmin\Contract\Build\AssemblyManifest;
use Sandadmin\Contract\Build\AssemblyPublisher;
use Sandadmin\Contract\Build\AssemblyStageObserver;
use Sandadmin\Contract\Build\ContractBuild;
use Sandadmin\Contract\GeneratedIntegrity;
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
        mkdir($this->workRoot . '/server/plugin', 0o700, true);
        copy(self::repoRoot() . '/contract/openapi.yaml', $this->workRoot . '/contract/openapi.yaml');
    }

    protected function tearDown(): void
    {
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

        $beforeSnap = self::snapshotDir($pluginDir);
        $assemblyRoot = $this->workRoot . '/assembly';
        $config = new AssemblyConfig(
            releaseId: 'rel_alpha',
            managedPlugins: ['sand-hello'],
            signingSecret: 'unit-secret-key',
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

        $pointerFile = $this->workRoot . '/server/config/plugin/sandadmin/assembly.php';
        $pointer = AssemblyPublisher::activate(
            $candidateDir,
            $assemblyRoot,
            $pointerFile,
            null,
            'unit-secret-key',
            true,
        );
        $this->assertSame('rel_alpha', $pointer['release_id']);

        $verified = GeneratedIntegrity::assertAssembly(
            $pointerFile,
            'unit-secret-key',
            ['sand-hello'],
            true,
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

        $pointerFile = $this->workRoot . '/assembly/active.json';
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

        $pointerFile = $this->workRoot . '/assembly/active.json';
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('额外 PHP 执行载荷');
        AssemblyPublisher::activate($built['candidate_dir'], $assemblyRoot, $pointerFile);
    }

    public function testInterruptedBuildPreservesActive(): void
    {
        $assemblyRoot = $this->workRoot . '/assembly';
        $pointerFile = $this->workRoot . '/server/config/plugin/sandadmin/assembly.php';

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
        $pointerFile = $this->workRoot . '/server/config/plugin/sandadmin/assembly.php';

        $first = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $assemblyRoot,
            new AssemblyConfig(releaseId: 'rel_base', managedPlugins: []),
        );
        AssemblyPublisher::activate($first['candidate_dir'], $assemblyRoot, $pointerFile);

        self::copyTree(self::fixtureDir('sand-hello'), $this->workRoot . '/server/plugin/sand-hello');
        $second = AssemblyBuilder::buildCandidate(
            $this->workRoot,
            $assemblyRoot,
            new AssemblyConfig(releaseId: 'rel_next', managedPlugins: ['sand-hello']),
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

        $rolled = AssemblyPublisher::rollback($assemblyRoot, $pointerFile);
        $this->assertSame('rel_base', $rolled['release_id']);
        $verified = GeneratedIntegrity::assertAssembly($pointerFile, null, []);
        $this->assertSame('rel_base', $verified['release_id']);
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
