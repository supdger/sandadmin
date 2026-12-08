<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Security;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Security\GuardPhase;
use Sandadmin\Domain\Security\GuardSubject;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Security\DatabaseGuardStore;

/** 数据库防爆破真实库验证：并发合并计数、阻断单调保留、窗口重置与清理。 */
final class DatabaseGuardStoreTest extends TestCase
{
    public function testMergedSavesResetAndClear(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('需要 SAND_TEST_DB_URL 指向 PostgreSQL 或 MySQL');
        }
        $connection = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        $subject = hash('sha256', 'login-guard|pair|integration|' . bin2hex(random_bytes(8)));
        try {
            if (!self::throttleTableExists($connection)) {
                self::markTestSkipped('需要已应用 0001 基线的 PostgreSQL 或 MySQL');
            }
            $store = new DatabaseGuardStore($connection, 4);
            $now = time();

            $first = new GuardSubject(1, $now, $now, 0, GuardPhase::Clear);
            $store->save('pair', $subject, $first, $now + 3600);
            // 模拟两个 worker 同时读到 1 次失败：两次写入都必须各加一次，不能互相覆盖。
            $store->save('pair', $subject, $first, $now + 3600);
            $merged = $store->load('pair', $subject);
            self::assertSame(2, $merged->failures);
            self::assertSame(0, $merged->blockedUntil);

            $blocked = new GuardSubject(2, $now, $now + 1, $now + 30, GuardPhase::Cooling);
            $store->save('pair', $subject, $blocked, $now + 3600);
            $blockedLoaded = $store->load('pair', $subject);
            self::assertSame($now + 30, $blockedLoaded->blockedUntil);

            $reset = new GuardSubject(1, $now + 120, $now + 120, 0, GuardPhase::Clear);
            $store->save('pair', $subject, $reset, $now + 3600);
            $resetLoaded = $store->load('pair', $subject);
            self::assertSame(1, $resetLoaded->failures);
            self::assertSame(0, $resetLoaded->blockedUntil);

            $store->clear('pair', $subject);
            self::assertSame(0, $store->load('pair', $subject)->failures);
        } finally {
            try {
                $connection->executeStatement(
                    'DELETE FROM sand_system_auth_throttle WHERE subject_kind = :kind AND subject_hash = :hash',
                    ['kind' => 'device', 'hash' => $subject],
                );
            } catch (\Throwable) {
                // 收尾失败不掩盖断言语义；隔离库由后续清理任务处理过期行。
            }
            $connection->close();
        }
    }

    private static function throttleTableExists(Connection $connection): bool
    {
        $driver = $connection->getParams()['driver'] ?? '';
        if ($driver === 'pdo_mysql') {
            $value = $connection->fetchOne(
                'SELECT COUNT(*) FROM information_schema.tables'
                . ' WHERE table_schema = DATABASE() AND table_name = ?',
                ['sand_system_auth_throttle'],
            );

            return is_numeric($value) && (int) $value > 0;
        }

        return $connection->fetchOne("SELECT to_regclass('sand_system_auth_throttle')") !== null;
    }
}
