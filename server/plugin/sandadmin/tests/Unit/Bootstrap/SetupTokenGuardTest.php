<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Bootstrap;

use PDO;
use PHPUnit\Framework\TestCase;
use Sandadmin\Bootstrap\SetupTokenGuard;
use Sandadmin\Module\Setup\SetupService;
use Sandadmin\Module\Setup\SetupToken;

final class SetupTokenGuardTest extends TestCase
{
    private string $root = '';

    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sand-token-guard-test-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/runtime', 0775, true);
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
        if (is_dir($this->root)) {
            rmdir($this->root);
        }
    }

    public function testFreshInstanceEnsuresSetupToken(): void
    {
        SetupTokenGuard::start((object) ['id' => 1], $this->root, new SetupService($this->root));

        self::assertNotNull(SetupToken::read($this->root));
    }

    public function testInstallLockDestroysSetupTokenWithoutProbingDatabase(): void
    {
        SetupToken::ensure($this->root);
        file_put_contents($this->root . '/runtime/install.lock', "{}\n");
        $probed = false;
        $setup = new SetupService(
            $this->root,
            connectDatabase: static function () use (&$probed): PDO {
                $probed = true;
                throw new \RuntimeException('不应探库');
            },
        );

        SetupTokenGuard::start((object) ['id' => 1], $this->root, $setup);

        self::assertNull(SetupToken::read($this->root));
        self::assertFalse($probed);
    }

    public function testInterruptedInstallPreservesAndEnsuresSetupToken(): void
    {
        $existingToken = SetupToken::ensure($this->root);
        file_put_contents($this->root . '/.env', "DB_TYPE=pgsql\nDB_HOST=127.0.0.1\n");
        $pdo = $this->sqliteWithTables(adminCount: 0, completed: false);
        $setup = new SetupService($this->root, connectDatabase: static fn (): PDO => $pdo);

        SetupTokenGuard::start((object) ['id' => 1], $this->root, $setup);

        self::assertSame($existingToken, SetupToken::read($this->root));
    }

    public function testCompletedDatabaseWithoutLockDestroysSetupToken(): void
    {
        SetupToken::ensure($this->root);
        file_put_contents($this->root . '/.env', "DB_TYPE=pgsql\nDB_HOST=127.0.0.1\n");
        $pdo = $this->sqliteWithTables(adminCount: 1, completed: true);
        $setup = new SetupService($this->root, connectDatabase: static fn (): PDO => $pdo);

        SetupTokenGuard::start((object) ['id' => 1], $this->root, $setup);

        self::assertNull(SetupToken::read($this->root));
    }

    public function testConfiguredWithUnreachableDatabaseFailsClosedWithoutDestroyingExistingToken(): void
    {
        $existingToken = SetupToken::ensure($this->root);
        file_put_contents($this->root . '/.env', "DB_TYPE=pgsql\nDB_HOST=127.0.0.1\n");
        $setup = new SetupService(
            $this->root,
            connectDatabase: static function (): PDO {
                throw new \RuntimeException('connection refused');
            },
        );

        SetupTokenGuard::start((object) ['id' => 1], $this->root, $setup);

        self::assertSame($existingToken, SetupToken::read($this->root));
    }

    private function sqliteWithTables(int $adminCount, bool $completed): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE sand_system_user (id INTEGER PRIMARY KEY, is_super INTEGER NOT NULL, delete_time TEXT NULL)');
        $pdo->exec('CREATE TABLE sand_system_installation (id INTEGER PRIMARY KEY, setup_state TEXT NOT NULL)');
        for ($i = 1; $i <= $adminCount; $i++) {
            $pdo->exec("INSERT INTO sand_system_user (id, is_super, delete_time) VALUES ({$i}, 1, NULL)");
        }
        if ($completed) {
            $pdo->exec("INSERT INTO sand_system_installation (id, setup_state) VALUES (1, 'completed')");
        }

        return $pdo;
    }
}
