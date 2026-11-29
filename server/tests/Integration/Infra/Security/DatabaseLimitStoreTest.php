<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Security;

use Doctrine\DBAL\DriverManager;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Security\DatabaseLimitStore;

/**
 * 数据库驱动的真实库验证（PostgreSQL / MySQL）：单条 upsert 计数、超限拒绝、窗口过期重置。
 * 表结构须已应用 0001 基线；测试只写带随机命名空间的 subject 行，收尾只删这些行。
 */
final class DatabaseLimitStoreTest extends TestCase
{
    public function testFixedWindowCountsRejectsAndResets(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('需要 SAND_TEST_DB_URL 指向 PostgreSQL 或 MySQL');
        }
        $conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        $subject = 'integration|' . bin2hex(random_bytes(8));
        $hash = hash('sha256', 'rate-limit|ip|' . $subject);
        try {
            if (!self::throttleTableExists($conn)) {
                self::markTestSkipped('需要已应用 0001 基线的 PostgreSQL 或 MySQL');
            }
            $store = new DatabaseLimitStore($conn);

            self::assertTrue($store->hit('ip', $subject, 2, 60)->allowed);
            self::assertTrue($store->hit('ip', $subject, 2, 60)->allowed);
            $limited = $store->hit('ip', $subject, 2, 60);
            self::assertFalse($limited->allowed);
            self::assertGreaterThan(0, $limited->retryAfterSeconds);
            self::assertSame(3, self::intValue($conn->fetchOne(
                'SELECT failed_count FROM sand_system_auth_throttle WHERE subject_kind = :kind AND subject_hash = :hash',
                ['kind' => 'ip', 'hash' => $hash],
            )));
            $storedHash = $conn->fetchOne(
                'SELECT subject_hash FROM sand_system_auth_throttle WHERE subject_kind = :kind AND subject_hash = :hash',
                ['kind' => 'ip', 'hash' => $hash],
            );
            self::assertSame($hash, $storedHash);
            self::assertStringNotContainsString($subject, (string) $storedHash);

            $params = DatabaseUrlParser::parse($url);
            $backdate = ($params['driver'] ?? '') === 'pdo_mysql'
                ? 'UPDATE sand_system_auth_throttle SET first_failed_time = NOW() - INTERVAL 2 MINUTE'
                : "UPDATE sand_system_auth_throttle SET first_failed_time = now() - INTERVAL '2 minutes'";
            $conn->executeStatement(
                $backdate . ' WHERE subject_kind = :kind AND subject_hash = :hash',
                ['kind' => 'ip', 'hash' => $hash],
            );
            $reset = $store->hit('ip', $subject, 2, 60);
            self::assertTrue($reset->allowed);
            self::assertSame(1, self::intValue($conn->fetchOne(
                'SELECT failed_count FROM sand_system_auth_throttle WHERE subject_kind = :kind AND subject_hash = :hash',
                ['kind' => 'ip', 'hash' => $hash],
            )));
        } finally {
            try {
                $conn->executeStatement(
                    'DELETE FROM sand_system_auth_throttle WHERE subject_kind = :kind AND subject_hash = :hash',
                    ['kind' => 'ip', 'hash' => $hash],
                );
            } catch (\Throwable) {
                // 收尾失败不掩盖前面的断言语义；隔离库由后续清理任务处理过期行。
            }
            $conn->close();
        }
    }


    public function testConcurrentProcessesShareOneAtomicCount(): void
    {
        if (!function_exists('pcntl_fork')) {
            self::markTestSkipped('需要 pcntl 验证跨进程共享计数');
        }
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('需要 SAND_TEST_DB_URL 指向 PostgreSQL 或 MySQL');
        }
        $subject = 'integration-concurrent|' . bin2hex(random_bytes(8));
        $hash = hash('sha256', 'rate-limit|ip|' . $subject);
        $conn = self::connect($url);
        try {
            if (!self::throttleTableExists($conn)) {
                self::markTestSkipped('需要已应用 0001 基线的 PostgreSQL 或 MySQL');
            }
        } finally {
            $conn->close();
        }

        $children = [];
        for ($worker = 0; $worker < 4; $worker++) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new \RuntimeException('pcntl_fork 失败');
            }
            if ($pid === 0) {
                try {
                    $child = self::connect($url);
                    $store = new DatabaseLimitStore($child);
                    for ($index = 0; $index < 5; $index++) {
                        $store->hit('ip', $subject, 100, 60);
                    }
                    $child->close();
                    exit(0);
                } catch (\Throwable) {
                    exit(1);
                }
            }
            $children[] = $pid;
        }
        foreach ($children as $pid) {
            $status = 0;
            pcntl_waitpid($pid, $status);
            if (!is_int($status)) {
                throw new \RuntimeException('子进程状态不是整数');
            }
            self::assertTrue(pcntl_wifexited($status));
            self::assertSame(0, pcntl_wexitstatus($status));
        }

        $conn = self::connect($url);
        try {
            self::assertSame(20, self::intValue($conn->fetchOne(
                'SELECT failed_count FROM sand_system_auth_throttle WHERE subject_kind = :kind AND subject_hash = :hash',
                ['kind' => 'ip', 'hash' => $hash],
            )));
        } finally {
            try {
                $conn->executeStatement(
                    'DELETE FROM sand_system_auth_throttle WHERE subject_kind = :kind AND subject_hash = :hash',
                    ['kind' => 'ip', 'hash' => $hash],
                );
            } catch (\Throwable) {
                // 同上：收尾失败不掩盖断言。
            }
            $conn->close();
        }
    }

    private static function connect(string $url): \Doctrine\DBAL\Connection
    {
        return DriverManager::getConnection(DatabaseUrlParser::parse($url));
    }

    private static function throttleTableExists(\Doctrine\DBAL\Connection $conn): bool
    {
        $driver = $conn->getParams()['driver'] ?? '';
        if ($driver === 'pdo_mysql') {
            $value = $conn->fetchOne(
                'SELECT COUNT(*) FROM information_schema.tables'
                . ' WHERE table_schema = DATABASE() AND table_name = ?',
                ['sand_system_auth_throttle'],
            );

            return is_numeric($value) && (int) $value > 0;
        }

        return $conn->fetchOne("SELECT to_regclass('sand_system_auth_throttle')") !== null;
    }

    private static function intValue(mixed $value): int
    {
        if (!is_numeric($value)) {
            throw new \RuntimeException('数据库计数不是数字');
        }

        return (int) $value;
    }
}
