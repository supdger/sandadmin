<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Log;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Log\StdoutLogCap;

/** Workerman stdout 容量修剪：超过上限后保留尾部并把文件截回上限内。 */
final class StdoutLogCapTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/stdout-cap-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($this->dir);
    }

    public function testOversizedFileKeepsTailWithinLimit(): void
    {
        $path = $this->dir . '/stdout.log';
        $line = str_repeat('x', 900) . "\n";
        file_put_contents($path, str_repeat($line, 4));

        self::assertTrue(StdoutLogCap::trimIfOversized($path, 1024));
        $size = filesize($path);
        self::assertIsInt($size);
        self::assertLessThanOrEqual(1024, $size);
        $content = file_get_contents($path);
        self::assertIsString($content);
        self::assertStringEndsWith("\n", $content);
    }

    public function testFileWithinLimitIsUntouched(): void
    {
        $path = $this->dir . '/stdout.log';
        file_put_contents($path, "short\n");

        self::assertFalse(StdoutLogCap::trimIfOversized($path, 1024));
        self::assertSame("short\n", file_get_contents($path));
    }

    public function testHugeSingleLineIsStillBoundedWithoutBeingErased(): void
    {
        $path = $this->dir . '/stdout.log';
        file_put_contents($path, str_repeat('x', 3 * 1024 * 1024));

        self::assertTrue(StdoutLogCap::trimIfOversized($path, 2 * 1024 * 1024));
        $size = filesize($path);
        self::assertIsInt($size);
        self::assertGreaterThan(0, $size);
        self::assertLessThanOrEqual(1024 * 1024, $size);
    }

    public function testIoChunkSizeIsExplicitlyBounded(): void
    {
        $constant = new \ReflectionClassConstant(StdoutLogCap::class, 'IO_CHUNK_BYTES');

        self::assertSame(1048576, $constant->getValue());
    }
}
