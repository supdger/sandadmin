<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\App\Command;

use app\command\InstallAdmin;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\DatabaseConfig;

/** 初始管理员写入的真实双库回归；无 SAND_TEST_DB_URL 时跳过。 */
final class InstallAdminTest extends TestCase
{
    public function testCreateIsIdempotentAndMarksInstallComplete(): void
    {
        $pdo = $this->connect();
        if (!$pdo instanceof \PDO) {
            self::markTestSkipped('需要 SAND_TEST_DB_URL 指向已应用迁移的 PostgreSQL 或 MySQL');
        }
        try {
            $pdo->query('SELECT 1 FROM sand_system_user LIMIT 1');
            $pdo->query('SELECT 1 FROM sand_system_installation LIMIT 1');
        } catch (\PDOException) {
            self::markTestSkipped('测试库尚未应用宿主迁移');
        }

        $suffix = str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
        $phone = '139' . $suffix;
        $username = 'it' . bin2hex(random_bytes(5));
        $password = 'It' . bin2hex(random_bytes(8)) . '9';

        $first = InstallAdmin::create($pdo, $username, $phone, '安装测试', $password);
        self::assertSame('created', $first['state']);
        self::assertGreaterThan(0, $first['user_id']);
        $hash = $pdo->query('SELECT password_hash FROM sand_system_user WHERE id = ' . $first['user_id']);
        $firstHash = $hash === false ? false : $hash->fetchColumn();
        self::assertIsString($firstHash);
        self::assertTrue(password_verify($password, $firstHash));

        $second = InstallAdmin::create($pdo, $username, $phone, '安装测试', 'Changed123');
        self::assertSame('skipped', $second['state']);
        self::assertSame($first['user_id'], $second['user_id']);
        $hash = $pdo->query('SELECT password_hash FROM sand_system_user WHERE id = ' . $first['user_id']);
        self::assertSame($firstHash, $hash === false ? false : $hash->fetchColumn());

        $state = $pdo->query('SELECT setup_state FROM sand_system_installation WHERE id = 1');
        self::assertSame('completed', $state === false ? false : $state->fetchColumn());
    }

    private function connect(): ?\PDO
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            return null;
        }
        try {
            $config = DatabaseConfig::normalize(['url' => $url]);
        } catch (\InvalidArgumentException) {
            return null;
        }
        try {
            return new \PDO(
                DatabaseConfig::buildPdoDsn($config),
                $config['user'],
                $config['password'],
                [
                    \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                ],
            );
        } catch (\PDOException) {
            return null;
        }
    }
}
