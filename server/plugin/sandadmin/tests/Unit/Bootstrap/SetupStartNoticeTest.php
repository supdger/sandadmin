<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Bootstrap;

use PHPUnit\Framework\TestCase;
use Sandadmin\Bootstrap\SetupStartNotice;
use Sandadmin\Module\Setup\SetupToken;

final class SetupStartNoticeTest extends TestCase
{
    private string $root = '';

    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sand-start-notice-test-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0775, true);
        $this->envBackup = [];
        foreach (['DB_HOST', 'DB_URL', 'SAND_CRYPTO_KEY'] as $key) {
            $this->envBackup[$key] = getenv($key);
            putenv($key);
            unset($_ENV[$key]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            if ($value === false) {
                putenv($key);
                unset($_ENV[$key]);
            } else {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
            }
        }
        if (is_file($this->root . '/.env')) {
            unlink($this->root . '/.env');
        }
        foreach (glob($this->root . '/runtime/*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->root . '/runtime')) {
            rmdir($this->root . '/runtime');
        }
        rmdir($this->root);
    }

    public function testFreshStartPrintsTokenBeforeDaemonMode(): void
    {
        $lines = SetupStartNotice::linesIfFresh($this->root, ['start.php', 'start', '-d']);

        $token = SetupToken::read($this->root);
        self::assertNotNull($token);
        self::assertSame(0600, fileperms(SetupToken::path($this->root)) & 0777);
        self::assertCount(3, $lines);
        self::assertStringContainsString('http://127.0.0.1:8791/install', $lines[0]);
        self::assertStringContainsString($token, $lines[1]);
    }

    public function testNonStartCommandDoesNotCreateToken(): void
    {
        SetupStartNotice::emitIfFresh($this->root, ['start.php', 'status']);

        self::assertNull(SetupToken::read($this->root));
    }

    public function testExistingConfigDoesNotPrintOrRotateToken(): void
    {
        file_put_contents($this->root . '/.env', "DB_TYPE=pgsql\nDB_HOST=127.0.0.1\n");
        $lines = SetupStartNotice::linesIfFresh($this->root, ['start.php', 'start', '-d']);

        self::assertSame([], $lines);
        self::assertNull(SetupToken::read($this->root));
    }
}
