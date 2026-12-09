<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db;

use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Db\SqlDialect;

final class SqlDialectTest extends TestCase
{
    public function testFromConnectionIdentifiesPlatforms(): void
    {
        self::assertTrue($this->createMysql()->isMysql());
        self::assertFalse($this->createMysql()->isPostgresql());
        self::assertTrue($this->createPostgresql()->isPostgresql());
        self::assertFalse($this->createPostgresql()->isMysql());
    }

    public function testFromPdoIdentifiesPlatforms(): void
    {
        $mysql = SqlDialect::fromPdo(new FakePdo('mysql', '8.4.0'));
        $postgresql = SqlDialect::fromPdo(new FakePdo('pgsql', '15.3'));

        self::assertTrue($mysql->isMysql());
        self::assertTrue($postgresql->isPostgresql());
    }

    /**
     * @return iterable<string, array{driver: 'pdo_mysql'|'pdo_pgsql'|'pdo_sqlite', version: string}>
     */
    public static function unsupportedConnectionCases(): iterable
    {
        yield 'MySQL 低于 8.4' => ['driver' => 'pdo_mysql', 'version' => '8.0.40'];
        yield 'MariaDB 不按 MySQL 接受' => ['driver' => 'pdo_mysql', 'version' => '10.11.2-MariaDB'];
        yield 'PostgreSQL 低于 15' => ['driver' => 'pdo_pgsql', 'version' => '14.9'];
        yield 'SQLite 不在支持面' => ['driver' => 'pdo_sqlite', 'version' => '3.40.0'];
    }

    /** @param 'pdo_mysql'|'pdo_pgsql'|'pdo_sqlite' $driver */
    #[DataProvider('unsupportedConnectionCases')]
    public function testUnsupportedConnectionRejected(string $driver, string $version): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SqlDialect::fromConnection(DriverManager::getConnection([
            'driver' => $driver,
            'serverVersion' => $version,
        ]));
    }

    /**
     * @return iterable<string, array{driver: string, version: string}>
     */
    public static function unsupportedPdoCases(): iterable
    {
        yield 'MySQL 低于 8.4' => ['driver' => 'mysql', 'version' => '8.0.40'];
        yield 'MariaDB 不按 MySQL 接受' => ['driver' => 'mysql', 'version' => '10.11.2-MariaDB'];
        yield 'PostgreSQL 低于 15' => ['driver' => 'pgsql', 'version' => '14.9'];
        yield 'SQLite 不在支持面' => ['driver' => 'sqlite', 'version' => '3.40.0'];
    }

    #[DataProvider('unsupportedPdoCases')]
    public function testUnsupportedPdoRejected(string $driver, string $version): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SqlDialect::fromPdo(new FakePdo($driver, $version));
    }

    public function testIdentifierQuotesEachPart(): void
    {
        self::assertSame('"user"."key"', $this->createPostgresql()->identifier('user.key'));
        self::assertSame('`user`.`key`', $this->createMysql()->identifier('user.key'));
        self::assertSame('`key`', $this->createMysql()->identifier('key'));
    }

    /**
     * @return iterable<string, array{name: string}>
     */
    public static function invalidIdentifierCases(): iterable
    {
        yield '空标识符' => ['name' => ''];
        yield '数字开头' => ['name' => '1name'];
        yield '连字符' => ['name' => 'user-name'];
        yield '空分段' => ['name' => 'user..id'];
        yield '注入字符' => ['name' => 'id;DROP'];
    }

    #[DataProvider('invalidIdentifierCases')]
    public function testInvalidIdentifierRejected(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->createMysql()->identifier($name);
    }

    public function testLikeInsensitiveGoldenSql(): void
    {
        self::assertSame(
            "n.name ILIKE :needle ESCAPE '!'",
            $this->createPostgresql()->likeInsensitive('n.name', ':needle'),
        );
        self::assertSame(
            "LOWER(n.name) LIKE LOWER(:needle) ESCAPE '!'",
            $this->createMysql()->likeInsensitive('n.name', ':needle'),
        );
        self::assertSame(
            "\"n\".\"name\" ILIKE :needle ESCAPE '!'",
            $this->createPostgresql()->likeInsensitive('"n"."name"', ':needle'),
        );
        self::assertSame(
            "LOWER(`n`.`name`) LIKE LOWER(:needle) ESCAPE '!'",
            $this->createMysql()->likeInsensitive('`n`.`name`', ':needle'),
        );
    }

    public function testEscapeLikeEscapesWildcardsAndEscapeChar(): void
    {
        self::assertSame("!!!%!_", $this->createMysql()->escapeLike("!%_"));
    }

    public function testUpsertClauseGoldenSql(): void
    {
        $updates = ['name' => null, 'update_time' => 'CURRENT_TIMESTAMP'];

        self::assertSame(
            'ON CONFLICT ("tenant_id", "code") DO UPDATE SET "name" = EXCLUDED."name", "update_time" = CURRENT_TIMESTAMP',
            $this->createPostgresql()->upsertClause(['tenant_id', 'code'], $updates),
        );
        self::assertSame(
            'AS new ON DUPLICATE KEY UPDATE `name` = new.`name`, `update_time` = CURRENT_TIMESTAMP',
            $this->createMysql()->upsertClause(['tenant_id', 'code'], $updates),
        );
    }

    public function testUpsertClauseRejectsUnsafeExpression(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->createMysql()->upsertClause(['id'], ['name' => "x';DROP"]);
    }

    public function testUpsertClauseRejectsInvalidColumns(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->createMysql()->upsertClause(['id;DROP'], ['name' => null]);
    }

    public function testUpsertNothingClauseGoldenSql(): void
    {
        self::assertSame(
            'ON CONFLICT ("tenant_id", "code") DO NOTHING',
            $this->createPostgresql()->upsertNothingClause(['tenant_id', 'code']),
        );
        self::assertSame(
            'ON DUPLICATE KEY UPDATE `tenant_id` = `tenant_id`',
            $this->createMysql()->upsertNothingClause(['tenant_id', 'code']),
        );
    }

    public function testJsonUuidAndTextExpressions(): void
    {
        $postgresql = $this->createPostgresql();
        $mysql = $this->createMysql();

        self::assertSame('CAST(:payload AS jsonb)', $postgresql->jsonParameter(':payload'));
        self::assertSame(':payload', $mysql->jsonParameter(':payload'));
        self::assertSame('CAST(:uuid AS uuid)', $postgresql->uuidParameter(':uuid'));
        self::assertSame(':uuid', $mysql->uuidParameter(':uuid'));
        self::assertSame('n.id::text', $postgresql->textExpression('n.id'));
        self::assertSame('CAST(n.id AS CHAR)', $mysql->textExpression('n.id'));
        self::assertSame('"n"."id"::text', $postgresql->textExpression('"n"."id"'));
        self::assertSame('CAST(`n`.`id` AS CHAR)', $mysql->textExpression('`n`.`id`'));
    }

    public function testUnsafePlaceholderRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->createMysql()->jsonParameter(':payload OR 1=1');
    }

    public function testUnsafeTextExpressionRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->createPostgresql()->textExpression('n.id;DROP');
    }

    public function testUnsafeLikeColumnRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->createMysql()->likeInsensitive('name OR 1=1', ':needle');
    }

    public function testFormatTimeOutputByPlatform(): void
    {
        $time = new \DateTimeImmutable('2026-01-02 03:04:05 +08:00');

        self::assertSame('2026-01-01 19:04:05+00:00', $this->createPostgresql()->formatTime($time));
        self::assertSame('2026-01-01 19:04:05', $this->createMysql()->formatTime($time));
    }

    public function testIntervalExpressionGoldenSql(): void
    {
        self::assertSame("INTERVAL '25 hours'", $this->createPostgresql()->intervalExpression(25, 'hour'));
        self::assertSame('INTERVAL 25 HOUR', $this->createMysql()->intervalExpression(25, 'hour'));
        self::assertSame('INTERVAL 3 DAY', $this->createMysql()->intervalExpression(3, 'days'));
    }

    /**
     * @return iterable<string, array{unit: string}>
     */
    public static function invalidIntervalUnits(): iterable
    {
        yield '非白名单单位' => ['unit' => 'fortnight'];
        yield '复数尾巴不裁剪' => ['unit' => 'hourss'];
    }

    #[DataProvider('invalidIntervalUnits')]
    public function testInvalidIntervalUnitRejected(string $unit): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->createMysql()->intervalExpression(1, $unit);
    }

    public function testLockBooleanAndSessionStatements(): void
    {
        $postgresql = $this->createPostgresql();
        $mysql = $this->createMysql();

        self::assertSame('FOR UPDATE SKIP LOCKED', $postgresql->forUpdateSkipLocked());
        self::assertSame('FOR UPDATE SKIP LOCKED', $mysql->forUpdateSkipLocked());
        self::assertTrue($postgresql->booleanValue(true));
        self::assertSame(1, $mysql->booleanValue(true));
        self::assertSame(0, $mysql->booleanValue(false));
        self::assertSame(
            [
                "SET SESSION client_encoding = 'UTF8'",
                'SET TIME ZONE UTC',
                'SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL READ COMMITTED',
                'SET SESSION lock_timeout = 5000',
                'SET SESSION statement_timeout = 5000',
                'SET SESSION idle_in_transaction_session_timeout = 10000',
            ],
            $postgresql->sessionStatements(),
        );
        self::assertSame(
            [
                "SET SESSION client_encoding = 'UTF8'",
                'SET TIME ZONE UTC',
                'SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL READ COMMITTED',
                'SET SESSION lock_timeout = 5000',
                'SET SESSION statement_timeout = 300000',
            ],
            $postgresql->sessionStatements(\Sandadmin\Infra\Db\DatabaseSession::PURPOSE_MIGRATION),
        );
        self::assertSame(
            [
                "SET SESSION time_zone = '+00:00'",
                "SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'",
                "SET SESSION transaction_isolation = 'READ-COMMITTED'",
                'SET SESSION max_execution_time = 5000',
                'SET SESSION innodb_lock_wait_timeout = 5',
                'SET SESSION lock_wait_timeout = 5',
            ],
            $mysql->sessionStatements(),
        );
    }

    private function createMysql(): SqlDialect
    {
        return SqlDialect::fromConnection(DriverManager::getConnection([
            'driver' => 'pdo_mysql',
            'serverVersion' => '8.4.0',
        ]));
    }

    private function createPostgresql(): SqlDialect
    {
        return SqlDialect::fromConnection(DriverManager::getConnection([
            'driver' => 'pdo_pgsql',
            'serverVersion' => '15.0',
        ]));
    }
}
