<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Mcp;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Mcp\McpGate;

$root = dirname(__DIR__, 7);
require_once $root . '/tools/dev-manifest.php';

/** 生产剔除清单：机器可读、与 dev-only 清单同步、运行态硬关闭口径一致。 */
final class McpProductionStripTest extends TestCase
{
    public function testStripManifestIsMachineReadable(): void
    {
        $strip = self::stripSection();
        self::assertSame('1.0.0', self::manifest()['schema_version']);
        self::assertSame('sandadmin-dev-mcp-production-strip', self::manifest()['kind']);
        self::listAt($strip, 'remove_paths');
        self::listAt($strip, 'strip_sentinel_paths');
        $expected = self::arrayAt($strip, 'expected_after_strip');
        self::assertSame(0, $expected['dev_mcp_routes']);
        self::assertSame(0, $expected['dev_mcp_callable_tools']);
        self::assertSame(0, $expected['dev_crud_entrypoints']);
        self::assertSame(0, $expected['dev_config_residue']);
        self::assertFalse($expected['env_re_enable_possible']);
    }

    public function testStripPathsExistAndSync(): void
    {
        $root = self::repoRoot();
        $strip = self::stripSection();
        $dev = parseDevManifest($root . '/tools/dev-only-paths.txt');
        foreach (self::listAt($strip, 'remove_paths') as $path) {
            self::assertFileExists($root . '/' . $path, $path);
            self::assertTrue(matchAnyDevPath($dev['rm'], $path), $path . ' 未同步进 dev-only-paths.txt');
        }
        foreach (self::listAt($strip, 'strip_sentinel_paths') as $path) {
            self::assertFileExists($root . '/' . $path, $path);
            self::assertContains($path, $dev['strip'], $path . ' 未登记哨兵剔除');
        }
    }

    public function testRouteSentinelRemovesEndpoint(): void
    {
        $path = self::repoRoot() . '/server/plugin/sandadmin/config/route.php';
        $raw = file_get_contents($path);
        self::assertNotFalse($raw);
        $stripped = stripDevBlocks($raw, 'server/plugin/sandadmin/config/route.php');
        self::assertStringNotContainsString('/api/admin/mcp', $stripped);
        self::assertStringNotContainsString('McpController', $stripped);
    }

    public function testRuntimeHardCloseMatchesConfig(): void
    {
        $root = self::repoRoot();
        $config = require $root . '/server/plugin/sandadmin/config/mcp.php';
        self::assertIsArray($config);
        $dev = $config['dev'] ?? null;
        self::assertIsArray($dev);
        self::assertSame(['prod', 'production'], $dev['deny_envs']);
        $close = self::arrayAt(self::manifest(), 'runtime_hard_close');
        self::assertSame(['prod', 'production'], $close['deny_envs']);
        self::assertSame(404, $close['closed_response']);
        self::assertTrue($close['requires_dev_build_marker']);
        self::assertTrue($close['requires_loopback_peer']);
        self::assertTrue($close['rejects_forwarded_headers']);
        self::assertFalse(McpGate::envAllowed('prod', $dev['deny_envs']));
        self::assertFalse(McpGate::envAllowed('production', $dev['deny_envs']));
    }

    public function testMcpRuntimeHasNoSandAiReference(): void
    {
        $files = [];
        foreach (['Application/Mcp', 'Domain/Mcp', 'Infra/Mcp'] as $dir) {
            $root = self::repoRoot() . '/server/plugin/sandadmin/src/' . $dir;
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }
        $base = self::repoRoot() . '/server/plugin/sandadmin';
        $files[] = $base . '/src/Http/McpController.php';
        $files[] = $base . '/config/mcp.php';
        $forbidden = ['sandadmin\\module\\ai', 'sandadmin\\infra\\ai', 'sandadmin\\domain\\ai', 'sand_ai', 'sandai'];
        foreach ($files as $file) {
            $content = file_get_contents($file);
            self::assertNotFalse($content, $file);
            $lower = strtolower($content);
            foreach ($forbidden as $needle) {
                self::assertStringNotContainsString($needle, $lower, $file . ' 强引用 SandAI');
            }
        }
    }

    /** @return array<string, mixed> */
    private static function manifest(): array
    {
        $path = self::repoRoot() . '/server/plugin/sandadmin/config/mcp-prod-strip.json';
        $raw = file_get_contents($path);
        self::assertNotFalse($raw);
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            self::fail('生产剔除清单必须是 JSON 对象');
        }

        return self::stringKeyed($decoded);
    }

    /** @return array<string, mixed> */
    private static function stripSection(): array
    {
        return self::arrayAt(self::manifest(), 'production_strip');
    }

    /**
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    private static function arrayAt(array $source, string $key): array
    {
        $value = $source[$key] ?? null;
        if (!is_array($value)) {
            self::fail($key . ' 必须是 JSON 对象');
        }

        return self::stringKeyed($value);
    }

    /**
     * @param array<string, mixed> $source
     * @return list<string>
     */
    private static function listAt(array $source, string $key): array
    {
        $value = $source[$key] ?? null;
        if (!is_array($value) || !array_is_list($value)) {
            self::fail($key . ' 必须是字符串数组');
        }
        $items = [];
        foreach ($value as $item) {
            if (!is_string($item)) {
                self::fail($key . ' 必须是字符串数组');
            }
            $items[] = $item;
        }

        return $items;
    }

    /**
     * @param array<mixed> $source
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $source): array
    {
        $typed = [];
        foreach ($source as $key => $value) {
            if (!is_string($key)) {
                self::fail('JSON 对象键必须是字符串');
            }
            $typed[$key] = $value;
        }

        return $typed;
    }

    private static function repoRoot(): string
    {
        return dirname(__DIR__, 7);
    }
}
