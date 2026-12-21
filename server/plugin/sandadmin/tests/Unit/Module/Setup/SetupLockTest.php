<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Setup;

use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Setup\SetupLock;

final class SetupLockTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sand-setup-lock-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/runtime', 0775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/runtime/*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->root . '/runtime')) {
            rmdir($this->root . '/runtime');
        }
        if (is_dir($this->root)) {
            rmdir($this->root);
        }
    }

    public function testInstallingLockRejectsConcurrentInstallUntilReleased(): void
    {
        $first = SetupLock::acquireInstalling($this->root);
        self::assertNotNull($first);

        self::assertNull(SetupLock::acquireInstalling($this->root));

        SetupLock::releaseInstalling($first);
    }

    public function testWriteCompletionUsesPrivateJsonLock(): void
    {
        SetupLock::writeCompletion($this->root, 7);
        $path = SetupLock::completionPath($this->root);

        self::assertTrue(SetupLock::completionExists($this->root));
        self::assertSame(0600, fileperms($path) & 0777);
        $payload = json_decode((string) file_get_contents($path), true);
        self::assertIsArray($payload);
        self::assertSame(7, $payload['admin_user_id'] ?? null);
        self::assertSame('1.0.0', $payload['host_version'] ?? null);
    }
}
