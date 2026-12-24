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
}
