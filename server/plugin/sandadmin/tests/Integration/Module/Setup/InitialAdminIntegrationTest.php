<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Setup;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PDO;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Module\Setup\InitialAdmin;

/** 初始管理员真实双库写入：网页安装与命令行安装共用同一套幂等语义。 */
final class InitialAdminIntegrationTest extends TestCase
{
    private Connection $conn;

    protected function setUp(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::fail('需要 SAND_TEST_DB_URL 指向已迁移测试库');
        }
        $this->conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        $this->conn->executeStatement('DELETE FROM sand_system_lifecycle_request');
        $this->conn->executeStatement('DELETE FROM sand_system_task_run');
        $this->conn->executeStatement('DELETE FROM sand_system_role_dept');
        $this->conn->executeStatement('DELETE FROM sand_system_user_role');
        $this->conn->executeStatement('UPDATE sand_system_dept SET parent_id = NULL, leader_id = NULL');
        $this->conn->executeStatement('DELETE FROM sand_system_installation');
        $this->conn->executeStatement('DELETE FROM sand_system_user');
        $this->conn->executeStatement('DELETE FROM sand_system_dept');
    }

    protected function tearDown(): void
    {
        if (isset($this->conn)) {
            $this->conn->close();
        }
    }

    public function testCreatesAdminOnceAndMarksInstallationComplete(): void
    {
        $pdo = $this->pdo();
        $password = 'Aa1' . bin2hex(random_bytes(6));

        $created = InitialAdmin::create($pdo, 'admin', '13900001111', '管理员', $password);
        self::assertSame('created', $created['state']);
        self::assertGreaterThan(0, $created['user_id']);

        $hash = $this->conn->fetchOne('SELECT password_hash FROM sand_system_user WHERE id = ?', [$created['user_id']]);
        self::assertIsString($hash);
        self::assertTrue(password_verify($password, $hash));
        self::assertSame('completed', $this->conn->fetchOne('SELECT setup_state FROM sand_system_installation WHERE id = 1'));

        $repeated = InitialAdmin::create($pdo, 'admin', '13900001111', '管理员', 'Bb2' . bin2hex(random_bytes(6)));
        self::assertSame('skipped', $repeated['state']);
        self::assertSame($created['user_id'], $repeated['user_id']);
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM sand_system_user'));
        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM sand_system_dept'));
    }

    public function testWeakPasswordIsRejectedBeforeAnyWrite(): void
    {
        try {
            InitialAdmin::create($this->pdo(), 'admin', '13900001111', '管理员', 'short');
            self::fail('弱密码必须被拒绝');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM sand_system_user'));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM sand_system_dept'));
    }

    private function countRows(string $sql): int
    {
        $count = $this->conn->fetchOne($sql);
        self::assertIsNumeric($count);

        return (int) $count;
    }

    private function pdo(): PDO
    {
        $native = $this->conn->getNativeConnection();
        self::assertInstanceOf(PDO::class, $native);

        return $native;
    }
}
