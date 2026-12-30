<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;

$root = dirname(__DIR__, 6);
require_once $root . '/tools/dev-manifest.php';
require_once $root . '/tools/check-dev-refs.php';
require_once $root . '/tools/check-release-artifact.php';

/** 发布包 dev 剔除：清单解析、哨兵剔除与引用扫描的行为契约。 */
final class DevReleaseGateTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/devgate-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        releaseDeleteTree($this->dir);
    }

    /** @return array{rm: list<string>, strip: list<string>} */
    private function manifest(string $body): array
    {
        $path = $this->dir . '/dev-only-paths.txt';
        file_put_contents($path, $body);

        return parseDevManifest($path);
    }

    public function testParseManifestSkipsCommentsAndBlankLines(): void
    {
        $parsed = $this->manifest("# 注释\n\nrm server/plugin/sandadmin/tests\nstrip server/config/route.php\n");
        self::assertSame(['server/plugin/sandadmin/tests'], $parsed['rm']);
        self::assertSame(['server/config/route.php'], $parsed['strip']);
    }

    public function testParseManifestRejectsIllegalLine(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->manifest("delete server/plugin/sandadmin/tests\n");
    }

    public function testParseManifestRejectsUnsafePath(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->manifest("rm ../outside.php\n");
    }

    public function testMatchPathCoversFileDirAndGlob(): void
    {
        self::assertTrue(matchDevPath('server/plugin/sandadmin/tests', 'server/plugin/sandadmin/tests/bootstrap.php'));
        self::assertTrue(matchDevPath('server/plugin/sandadmin/tests', 'server/plugin/sandadmin/tests'));
        self::assertFalse(matchDevPath('server/plugin/sandadmin/tests', 'server/plugin/sandadmin/testsuite/x.php'));
        self::assertTrue(matchDevPath('admin-web/src/**/*.test.ts', 'admin-web/src/a/b/x.test.ts'));
        self::assertFalse(matchDevPath('admin-web/src/*.test.ts', 'admin-web/src/a/b/x.test.ts'));
        self::assertTrue(matchDevPath('admin-web/src/*.test.ts', 'admin-web/src/x.test.ts'));
    }

    public function testMatchDoubleStarCoversZeroSegments(): void
    {
        // 「**/」兼容零层目录：清单语义是 src 下所有测试文件，不只子目录里的
        self::assertTrue(matchDevPath('admin-web/src/**/*.test.ts', 'admin-web/src/x.test.ts'));
        self::assertTrue(matchDevPath('admin-web/src/**/*.test.ts', 'admin-web/src/a/b/x.test.ts'));
        self::assertFalse(matchDevPath('admin-web/src/**/*.test.ts', 'admin-web/src/x.test.tsx'));
        self::assertFalse(matchDevPath('admin-web/src/**/*.test.ts', 'admin-web/lib/x.test.ts'));
    }

    public function testScanFlagsUnregisteredDevBuildRef(): void
    {
        // DevBuild 是清单 rm 的开发构建标记类，未登记文件引用它必须判失败
        $files = ['a/Prod.php'];
        $manifest = ['rm' => ['server/plugin/sandadmin/src/Infra/DevBuild.php'], 'strip' => []];
        $read = static fn (string $path): string => "use Sandadmin\\Infra\\DevBuild;\nDevBuild::enabled();\n";
        $violations = scanDevRefs($files, $manifest, $read);
        self::assertNotSame([], $violations);
        self::assertSame('a/Prod.php:DevBuild@1', $violations[0]);
    }

    public function testStripDevBlocksRemovesMarkedRanges(): void
    {
        $source = "keep1\n// SAND-DEV-BEGIN\ndev line\n// SAND-DEV-END\nkeep2\n";
        self::assertSame("keep1\nkeep2\n", stripDevBlocks($source, 'x.php'));
    }

    public function testStripDevBlocksRejectsUnbalanced(): void
    {
        $this->expectException(\RuntimeException::class);
        stripDevBlocks("a\n// SAND-DEV-END\n", 'x.php');
    }

    public function testStripDevBlocksRejectsNested(): void
    {
        $this->expectException(\RuntimeException::class);
        stripDevBlocks("// SAND-DEV-BEGIN\n// SAND-DEV-BEGIN\n// SAND-DEV-END\n// SAND-DEV-END\n", 'x.php');
    }

    public function testStripDevBlocksRequiresBlockInStrictMode(): void
    {
        self::assertSame('plain', stripDevBlocks('plain', 'x.php', false));
        $this->expectException(\RuntimeException::class);
        stripDevBlocks('plain', 'x.php');
    }

    public function testScanFlagsUnregisteredDevRef(): void
    {
        $files = ['a/Prod.php'];
        $manifest = ['rm' => [], 'strip' => []];
        $read = static fn (string $path): string => "use Sandadmin\\Http\\DevPrincipal;\n";
        self::assertNotSame([], scanDevRefs($files, $manifest, $read));
    }

    public function testScanPassesCleanAndRmFiles(): void
    {
        $files = ['a/Prod.php', 'server/plugin/sandadmin/src/Http/DevPrincipal.php'];
        $manifest = ['rm' => ['server/plugin/sandadmin/src/Http/DevPrincipal.php'], 'strip' => []];
        $read = static fn (string $path): string => "use Sandadmin\\Http\\DevPrincipal;\n";
        self::assertSame(['a/Prod.php:DevPrincipal@1'], scanDevRefs($files, $manifest, $read));
    }

    public function testScanChecksStripFileAfterBlockRemoval(): void
    {
        $manifest = ['rm' => [], 'strip' => ['route.php']];
        $inside = "// SAND-DEV-BEGIN\nuse DevPrincipal;\n// SAND-DEV-END\nkeep\n";
        $outside = "// SAND-DEV-BEGIN\nuse DevPrincipal;\n// SAND-DEV-END\nuse DevLoginGate;\n";
        self::assertSame(
            [],
            scanDevRefs(['route.php'], $manifest, static fn (): string => $inside),
        );
        self::assertSame(
            ['route.php:DevLoginGate@1'],
            scanDevRefs(['route.php'], $manifest, static fn (): string => $outside),
        );
    }

    public function testScanSkipsWhitelistedFiles(): void
    {
        $files = ['server/plugin/sandadmin/src/Bootstrap/ProductionDebugGuard.php'];
        $manifest = ['rm' => [], 'strip' => []];
        $read = static fn (string $path): string => "DevBuild::enabled();\n";
        self::assertSame([], scanDevRefs($files, $manifest, $read));
    }

    public function testScanSkipsAuditMetadataButStillChecksSource(): void
    {
        $files = ['tools/error-i18n-baseline.json', 'server/plugin/sandadmin/src/Http/Prod.php'];
        $manifest = ['rm' => [], 'strip' => []];
        $read = static function (string $path): string {
            if ($path === 'tools/error-i18n-baseline.json') {
                return '{"server\/src\/Http\/McpController.php":{"' . "'凭据无效或未配置'" . '":1}}';
            }

            return "new McpController();\n";
        };

        self::assertSame(
            ['server/plugin/sandadmin/src/Http/Prod.php:McpController@1'],
            scanDevRefs($files, $manifest, $read),
        );
    }

    public function testReleaseScanWhitelistEntriesExpireAutomatically(): void
    {
        $whitelist = \RELEASE_DEV_SCAN_WHITELIST;
        self::assertNotSame([], $whitelist);
        foreach ($whitelist as $path => $expires) {
            self::assertTrue(releaseExemptionDateValid($expires), "豁免未登记合法到期日：{$path}");
            self::assertTrue($expires >= gmdate('Y-m-d'), "豁免已到期未复核：{$path}");
        }

        $path = array_key_first($whitelist);
        $expires = $whitelist[$path];
        self::assertTrue(releaseDevScanWhitelisted($path, $expires));
        self::assertFalse(releaseDevScanWhitelisted($path, (new \DateTimeImmutable($expires . ' +1 day'))->format('Y-m-d')));
    }

    public function testRealManifestAppliesCleanly(): void
    {
        $root = dirname(__DIR__, 6);
        $manifest = parseDevManifest($root . '/tools/dev-only-paths.txt');
        self::assertNotSame([], $manifest['rm']);
        self::assertNotSame([], $manifest['strip']);
        self::assertContains('server/tests', $manifest['rm'], '宿主共享测试目录未登记剔除');
        self::assertContains('tools/perf', $manifest['rm'], '压测与故障演练工具未登记剔除');
        self::assertNotContains('tools/check-production-routes.php', $manifest['rm'], '制品路由校验器必须随包发布，供部署前验证');
        foreach ($manifest['strip'] as $rel) {
            self::assertFileExists($root . '/' . $rel, "strip 登记的文件不存在：{$rel}");
        }
    }

    public function testRealManifestRemovesDevMcpDocsButKeepsProductionDocs(): void
    {
        $root = dirname(__DIR__, 6);
        $manifest = parseDevManifest($root . '/tools/dev-only-paths.txt');

        self::assertTrue(matchAnyDevPath($manifest['rm'], 'docs/mcp/crud-mcp-guide.md'));
        self::assertTrue(matchAnyDevPath($manifest['rm'], 'docs/mcp/selfhost-findings.md'));
        self::assertFalse(matchAnyDevPath($manifest['rm'], 'docs/deploy-production.md'));
        self::assertFalse(matchAnyDevPath($manifest['rm'], 'docs/install.md'));
    }

    public function testReleaseOpenArtifactExtractsReadOnlyAssemblyTree(): void
    {
        $source = $this->dir . '/source';
        $assembly = $source . '/pkg/server/assembly';
        mkdir($assembly . '/rel_test', 0755, true);
        file_put_contents($assembly . '/current.json', '{"active":"rel_test"}');
        file_put_contents($assembly . '/rel_test/manifest.json', '{"release_id":"rel_test"}');
        chmod($assembly . '/current.json', 0444);
        chmod($assembly . '/rel_test/manifest.json', 0444);
        chmod($assembly . '/rel_test', 0555);
        chmod($assembly, 0555);
        $artifact = $this->dir . '/readonly.tar.gz';
        exec('tar -czf ' . escapeshellarg($artifact) . ' -C ' . escapeshellarg($source) . ' pkg', $output, $code);
        self::assertSame(0, $code, implode("\n", $output));

        [$opened, $scratch] = releaseOpenArtifact($artifact);
        try {
            self::assertFileExists($opened . '/pkg/server/assembly/current.json');
            self::assertSame('{"active":"rel_test"}', file_get_contents($opened . '/pkg/server/assembly/current.json'));
        } finally {
            if (is_string($scratch)) {
                releaseDeleteTree($scratch);
            }
        }
    }
}
