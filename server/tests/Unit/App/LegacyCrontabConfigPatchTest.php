<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\App;

use app\support\LegacyCrontabConfigPatch;
use PHPUnit\Framework\TestCase;

final class LegacyCrontabConfigPatchTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/legacy-crontab-patch-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/plugin/sandadmin/config', 0o700, true);
    }

    protected function tearDown(): void
    {
        $path = $this->root . '/plugin/sandadmin/config/process.php';
        if (is_file($path)) {
            unlink($path);
        }
        if (is_dir($this->root . '/plugin/sandadmin/config')) {
            rmdir($this->root . '/plugin/sandadmin/config');
        }
        if (is_dir($this->root . '/plugin/sandadmin')) {
            rmdir($this->root . '/plugin/sandadmin');
        }
        if (is_dir($this->root . '/plugin')) {
            rmdir($this->root . '/plugin');
        }
        if (is_dir($this->root)) {
            rmdir($this->root);
        }
    }

    public function testPatchReplacesOnlyPublishedDefaultHandler(): void
    {
        $path = $this->root . '/plugin/sandadmin/config/process.php';
        file_put_contents($path, "<?php\nreturn ['task' => [\n    'handler' => plugin\\sandadmin\\process\\Task::class,\n]];\n");

        self::assertTrue(LegacyCrontabConfigPatch::patch($this->root));
        $patched = file_get_contents($path);
        self::assertIsString($patched);
        self::assertStringContainsString("'handler' => app\\process\\LegacyCrontabWorker::class", $patched);
        self::assertStringNotContainsString("'handler' => plugin\\sandadmin\\process\\Task::class", $patched);
        self::assertFalse(LegacyCrontabConfigPatch::patch($this->root));
    }

    public function testPatchKeepsCustomizedConfigUntouched(): void
    {
        $path = $this->root . '/plugin/sandadmin/config/process.php';
        $custom = "<?php\nreturn [];\n";
        file_put_contents($path, $custom);

        self::assertFalse(LegacyCrontabConfigPatch::patch($this->root));
        self::assertSame($custom, file_get_contents($path));
    }
}
