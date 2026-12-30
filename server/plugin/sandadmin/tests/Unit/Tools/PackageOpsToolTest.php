<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;

/** tools/package-ops 的只读检查边界证据。
 * behavior-test-gate: static-rule
 */
final class PackageOpsToolTest extends TestCase
{
    public function testCheckDoesNotMountLegacyWriterPolicy(): void
    {
        $root = dirname(__DIR__, 6);
        $tool = $root . '/tools/package-ops';
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($tool) . ' 2>&1', $output, $code);
        self::assertSame(0, $code, implode("\n", $output));
        $source = file_get_contents($tool);
        self::assertIsString($source);
        self::assertStringContainsString('function openPackageDb(bool $memoryHint, bool $mountLegacyPolicy = true): Connection', $source);
        self::assertStringContainsString('$connection = openPackageDb(false, false);', $source);
        self::assertStringContainsString('$connection = openPackageDb(true);', $source);
    }

    public function testRecoverUsesLazyRealRegistryWhenDbConfigured(): void
    {
        $root = dirname(__DIR__, 6);
        $source = file_get_contents($root . '/tools/package-ops');
        self::assertIsString($source);
        // recover 在库有配置时必须接真账本（空账本会把真插件误判成孤儿）；
        // 连接是惰性的：库连不上不拦纯文件恢复，结案失败才如实报告
        self::assertStringContainsString('probePackageDbParams', $source);
        self::assertStringContainsString('库连不上不拦恢复', $source);
        self::assertStringContainsString('new DbalPluginRegistry($connection)', $source);
        // 建不了连接（未配置或配置有误）且没有 journal 时才允许内存账本做纯文件恢复
        self::assertStringContainsString('if ($params === null)', $source);
    }
}
