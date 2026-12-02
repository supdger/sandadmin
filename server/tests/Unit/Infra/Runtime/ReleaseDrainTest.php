<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Runtime;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Runtime\ReleaseDrain;

final class ReleaseDrainTest extends TestCase
{
    private string $directory = '';

    protected function tearDown(): void
    {
        if ($this->directory !== '' && is_dir($this->directory)) {
            foreach (glob($this->directory . '/*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($this->directory);
        }
    }

    public function testActivateWritesAtomicFlagWithTightPermissions(): void
    {
        $drain = $this->drain();
        $id = 'abcdef1234567890';
        $expiresEpochSeconds = $drain->activate($id, 120);

        self::assertTrue($drain->isDraining());
        self::assertGreaterThan(time(), $expiresEpochSeconds);
        $row = json_decode((string) file_get_contents($drain->path()), true);
        self::assertIsArray($row);
        self::assertSame(1, $row['version'] ?? null);
        self::assertSame($id, $row['drain_id'] ?? null);
        self::assertIsInt($row['created_epoch_seconds'] ?? null);
        self::assertIsInt($row['expires_epoch_seconds'] ?? null);
        self::assertSame(['version', 'drain_id', 'created_epoch_seconds', 'expires_epoch_seconds'], array_keys($row));
        self::assertSame(0600, fileperms($drain->path()) & 0777);
        self::assertSame(0700, fileperms(dirname($drain->path())) & 0777);
    }

    public function testActivateRejectsSecondUnexpiredFlag(): void
    {
        $drain = $this->drain();
        $drain->activate('abcdef1234567890', 120);

        $this->expectException(\RuntimeException::class);
        $drain->activate('1234567890abcdef', 120);
    }

    public function testExpiredFlagCountsAsMissing(): void
    {
        $drain = $this->drain();
        $this->writeFlag([
            'version' => 1,
            'drain_id' => 'abcdef1234567890',
            'created_epoch_seconds' => time() - 200,
            'expires_epoch_seconds' => time() - 1,
        ]);

        self::assertFalse($drain->isDraining());
        $drain->activate('1234567890abcdef', 120);
        self::assertTrue($drain->isDraining());
    }

    public function testUnreadableShapeFailsClosed(): void
    {
        $drain = $this->drain();
        if (!is_dir(dirname($drain->path()))) {
            mkdir(dirname($drain->path()), 0700, true);
        }
        file_put_contents($drain->path(), '{bad json');

        self::assertTrue($drain->isDraining());
    }

    public function testUnexpiredInvalidIdFailsClosed(): void
    {
        $drain = $this->drain();
        $this->writeFlag([
            'version' => 1,
            'drain_id' => 'NOT-HEX',
            'created_epoch_seconds' => time(),
            'expires_epoch_seconds' => time() + 60,
        ]);

        self::assertTrue($drain->isDraining());
    }

    public function testClearRequiresSameDrainId(): void
    {
        $drain = $this->drain();
        $id = 'abcdef1234567890';
        $drain->activate($id, 120);

        self::assertFalse($drain->clear('1234567890abcdef'));
        self::assertFileExists($drain->path());
        self::assertTrue($drain->clear($id));
        self::assertFileDoesNotExist($drain->path());
        self::assertFalse($drain->isDraining());
    }

    public function testActivateRejectsBadIdAndTtl(): void
    {
        $drain = $this->drain();
        try {
            $drain->activate('ABC', 120);
            self::fail('非法 drain_id 未被拒绝');
        } catch (\InvalidArgumentException) {
        }
        $this->expectException(\InvalidArgumentException::class);
        $drain->activate('abcdef1234567890', 0);
    }

    private function drain(): ReleaseDrain
    {
        if ($this->directory === '') {
            $this->directory = sys_get_temp_dir() . '/release-drain-test-' . bin2hex(random_bytes(6));
        }

        return new ReleaseDrain($this->directory . '/drain.json');
    }

    /** @param array<string, mixed> $row */
    private function writeFlag(array $row): void
    {
        $drain = $this->drain();
        if (!is_dir(dirname($drain->path()))) {
            mkdir(dirname($drain->path()), 0700, true);
        }
        file_put_contents($drain->path(), json_encode($row, JSON_THROW_ON_ERROR));
    }
}
