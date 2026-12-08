<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Security;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Security\GuardPhase;
use Sandadmin\Domain\Security\GuardPolicy;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Security\DatabaseGuardStore;

/** 数据库防爆破真实库验证：原子递增、冷却/锁定推进、窗口重置与清理。 */
final class DatabaseGuardStoreTest extends TestCase
{
    public function testAtomicFailuresResetAndClear(): void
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
            $store = new DatabaseGuardStore($connection, 3);
            $policy = new GuardPolicy(2, 3, 10, 40, 100, 60);
            $start = time() - 120;

            // 两次记账使用同一时间，模拟两个 worker 同时失败；upsert 必须各加一次。
            $first = $store->recordFailure('pair', $subject, $policy, true, $start, $start + 3600);
            $second = $store->recordFailure('pair', $subject, $policy, true, $start, $start + 3600);
            self::assertSame(1, $first->failures);
            self::assertSame(2, $second->failures);
            self::assertSame(GuardPhase::Cooling, $second->phase);
            self::assertSame($start + 10, $second->blockedUntil);

            $third = $store->recordFailure('pair', $subject, $policy, true, $start + 1, $start + 3600);
            self::assertSame(3, $third->failures);
            self::assertSame(GuardPhase::Locked, $third->phase);
            self::assertSame($start + 101, $third->blockedUntil);

            $resetAt = $start + 121;
            $reset = $store->recordFailure('pair', $subject, $policy, true, $resetAt, $resetAt + 3600);
            self::assertSame(1, $reset->failures);
            self::assertSame(0, $reset->blockedUntil);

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
