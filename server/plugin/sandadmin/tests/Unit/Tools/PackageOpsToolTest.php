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
    }

    public function testRecoverUsesRealRegistryWhenDbConfigured(): void
    {
        $root = dirname(__DIR__, 6);
        $source = file_get_contents($root . '/tools/package-ops');
        self::assertIsString($source);
        // recover 在库有配置时必须接真账本（空账本会把真插件误判成孤儿）；
        // 只有建不了连接参数时才允许占位账本，有日志时由执行器保留现场
        $fallback = "} elseif (\$command === 'recover' && probePackageDbParams() === null) {";
        self::assertSame(1, substr_count($source, $fallback));
        self::assertStringContainsString('$registry = new DbalPluginRegistry($dbConn, $leasePort);', $source);
    }

    /** 回归：recover 必须先核对驱动再挂载编号策略——leased 首启会写激活记录，
     * 顺序颠倒时驱动不符的退出已经在异库留下了写入。 */
    public function testRecoverValidatesDriverBeforeMountingIdPolicy(): void
    {
        $root = dirname(__DIR__, 6);
        $source = file_get_contents($root . '/tools/package-ops');
        self::assertIsString($source);
        // recover 与其它写操作共用同一段开库代码，开库时不得顺手挂载
        $branchPos = strpos($source, '$dbConn = openPackageDb(true, false);');
        self::assertNotFalse($branchPos);
        $branch = substr($source, $branchPos);
        $assertPos = strpos($branch, 'assertRequestedDriver($dbConn, $requestedDriver);');
        $mountPos = strpos($branch, 'mountPackageIdPolicy($dbConn);');
        self::assertNotFalse($assertPos, 'recover 分支缺少驱动核对');
        self::assertNotFalse($mountPos, 'recover 分支缺少编号策略挂载');
        self::assertLessThan($mountPos, $assertPos, '驱动核对必须先于编号策略挂载');
    }
}
