<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Migration;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQL84Platform;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Migration\Exception\MigrationException;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationRunner;
use Sandadmin\Infra\Migration\ManualRecoveryPoint;

/**
 * MySQL 迁移会话开关门禁：严格模式、autocommit 与约束检查开关缺一项都必须拒绝。
 */
final class MigrationMysqlSessionTest extends TestCase
{
    public function testValidMysql84SessionPassesPlatformGate(): void
    {
        self::assertNull($this->invokePlatformGate(new FakeMysqlConnection()));
    }

    public function testStrictAllAccepted(): void
    {
        $sqlMode = str_replace(
            'STRICT_TRANS_TABLES',
            'STRICT_ALL_TABLES',
            MigrationDialect::mysqlRequiredSqlMode(),
        );

        self::assertNull($this->invokePlatformGate(new FakeMysqlConnection(override: ['sqlMode' => $sqlMode])));
    }

    /**
     * @dataProvider invalidSessions
     * @param array<string, mixed> $override
     */
    public function testMysqlSessionRejectsMissingSafetySwitch(array $override, string $message): void
    {
        $conn = new FakeMysqlConnection(override: $override);

        try {
            $this->invokePlatformGate($conn);
            self::fail('缺失安全开关的 MySQL 会话必须拒绝迁移');
        } catch (MigrationException $exception) {
            self::assertStringContainsString($message, $exception->getMessage());
        }
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidSessions(): iterable
    {
        yield '关闭独立提交' => [['autocommit' => 0], 'autocommit'];
        yield '缺少零日期严格约束' => [[
            'sqlMode' => 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION',
        ], 'NO_ZERO_DATE'];
        foreach (['ANSI_QUOTES', 'NO_BACKSLASH_ESCAPES'] as $mode) {
            yield '词法模式 ' . $mode => [['sqlMode' => MigrationDialect::mysqlRequiredSqlMode() . ',' . $mode], $mode];
        }
        yield '关闭外键检查' => [['foreignKeyChecks' => 0], 'foreign_key_checks'];
        yield '关闭唯一约束检查' => [['uniqueChecks' => 0], 'unique_checks'];
    }

    private function invokePlatformGate(FakeMysqlConnection $conn): mixed
    {
        $runner = new MigrationRunner(
            $conn,
            MigrationCatalog::load(['host' => __DIR__ . '/fixtures/migrations']),
            new ManualRecoveryPoint('unit-recovery-point'),
            'phpunit',
        );
        $method = new \ReflectionMethod(MigrationRunner::class, 'assertSupportedPlatform');
        $method->setAccessible(true);

        return $method->invoke($runner);
    }
}

/** 只提供 MySQL 会话门禁查询的最小内存连接；不模拟迁移执行。 */
final class FakeMysqlConnection extends Connection
{
    private readonly int $autocommit;
    private readonly string $sqlMode;
    private readonly int $foreignKeyChecks;
    private readonly int $uniqueChecks;

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $override
     */
    public function __construct(
        array $params = [],
        ?Driver $driver = null,
        ?Configuration $config = null,
        array $override = [],
    ) {
        if ($params !== [] || $driver instanceof Driver || $config instanceof Configuration) {
            throw new \InvalidArgumentException('内存 MySQL 会话连接不接受 DBAL 连接参数');
        }
        $this->autocommit = is_int($override['autocommit'] ?? null) ? $override['autocommit'] : 1;
        $this->sqlMode = is_string($override['sqlMode'] ?? null)
            ? $override['sqlMode']
            : MigrationDialect::mysqlRequiredSqlMode();
        $this->foreignKeyChecks = is_int($override['foreignKeyChecks'] ?? null) ? $override['foreignKeyChecks'] : 1;
        $this->uniqueChecks = is_int($override['uniqueChecks'] ?? null) ? $override['uniqueChecks'] : 1;
    }

    public function getDatabasePlatform(): AbstractPlatform
    {
        return new MySQL84Platform();
    }

    public function getDatabase(): string
    {
        return 'fake_mysql_migration_test';
    }

    /** @param array<string, mixed> $params */
    public function executeStatement(string $sql, array $params = [], array $types = []): int
    {
        return 0;
    }

    /** @param array<string, mixed> $params */
    public function fetchOne(string $query, array $params = [], array $types = []): mixed
    {
        if (str_contains($query, 'VERSION()')) {
            return '8.4.7';
        }
        if (str_contains($query, 'DATABASE()')) {
            return 'fake_mysql_migration_test';
        }
        if (str_contains($query, '@@autocommit')) {
            return $this->autocommit;
        }
        if (str_contains($query, '@@sql_mode')) {
            return $this->sqlMode;
        }

        return false;
    }

    /** @param array<string, mixed> $params */
    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        if (str_contains($query, '@@foreign_key_checks')) {
            return [
                'foreign_key_checks' => $this->foreignKeyChecks,
                'unique_checks' => $this->uniqueChecks,
            ];
        }

        return false;
    }
}
