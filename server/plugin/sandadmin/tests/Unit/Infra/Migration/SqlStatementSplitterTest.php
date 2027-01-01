<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Migration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Migration\Exception\MigrationException;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\SqlStatementSplitter;

/**
 * MySQL 迁移文件语句拆分：分号只在语句顶层生效，
 * 引号、反引号、行注释、块注释与转义序列里的分号不切开语句。
 */
final class SqlStatementSplitterTest extends TestCase
{
    public function testSplitsPlainStatements(): void
    {
        $sql = "CREATE TABLE a (id int);\nCREATE TABLE b (id int);\n";
        $statements = SqlStatementSplitter::split($sql, MigrationDialect::Mysql);
        self::assertCount(2, $statements);
        self::assertSame('CREATE TABLE a (id int)', $statements[0]);
        self::assertSame('CREATE TABLE b (id int)', $statements[1]);
    }

    public function testSemicolonInsideSingleQuotesStays(): void
    {
        $statements = SqlStatementSplitter::split("INSERT INTO t VALUES ('a;b');\nSELECT 1;", MigrationDialect::Mysql);
        self::assertCount(2, $statements);
        self::assertStringContainsString("'a;b'", $statements[0]);
    }

    public function testSemicolonInsideDoubleQuotesStays(): void
    {
        $statements = SqlStatementSplitter::split('INSERT INTO t VALUES ("x;y");', MigrationDialect::Mysql);
        self::assertCount(1, $statements);
        self::assertStringContainsString('"x;y"', $statements[0]);
    }

    public function testSemicolonInsideBackticksStays(): void
    {
        $statements = SqlStatementSplitter::split('CREATE TABLE `weird;name` (id int);', MigrationDialect::Mysql);
        self::assertCount(1, $statements);
        self::assertStringContainsString('`weird;name`', $statements[0]);
    }

    public function testEscapedQuoteDoesNotEndString(): void
    {
        $statements = SqlStatementSplitter::split("INSERT INTO t VALUES ('it\\'s;ok');\nSELECT 2;", MigrationDialect::Mysql);
        self::assertCount(2, $statements);
        self::assertStringContainsString("it\\'s;ok", $statements[0]);
    }

    public function testDoubledQuoteDoesNotEndString(): void
    {
        $statements = SqlStatementSplitter::split("INSERT INTO t VALUES ('it''s;ok');\nSELECT 3;", MigrationDialect::Mysql);
        self::assertCount(2, $statements);
        self::assertStringContainsString("it''s;ok", $statements[0]);
    }

    public function testLineCommentSemicolonIgnored(): void
    {
        $sql = "-- 注释里有分号;不切\nCREATE TABLE a (id int); -- 尾部注释;也不切\nSELECT 1;";
        $statements = SqlStatementSplitter::split($sql, MigrationDialect::Mysql);
        self::assertCount(2, $statements);
        self::assertStringContainsString('CREATE TABLE a (id int)', $statements[0]);
    }

    public function testHashCommentSemicolonIgnored(): void
    {
        $sql = "# 注释;\nCREATE TABLE a (id int);";
        $statements = SqlStatementSplitter::split($sql, MigrationDialect::Mysql);
        self::assertCount(1, $statements);
    }

    public function testBlockCommentSemicolonIgnored(): void
    {
        $sql = "/* 块注释;分号 */\nCREATE TABLE a (id int);";
        $statements = SqlStatementSplitter::split($sql, MigrationDialect::Mysql);
        self::assertCount(1, $statements);
        self::assertStringContainsString('CREATE TABLE a (id int)', $statements[0]);
    }

    public function testCommentOnlySegmentsDropped(): void
    {
        $sql = "-- 纯注释文件头;\n-- 第二行;\n";
        self::assertSame([], SqlStatementSplitter::split($sql, MigrationDialect::Mysql));
    }

    public function testEmptyStatementsSkipped(): void
    {
        $sql = "SELECT 1;;;\n;SELECT 2;";
        $statements = SqlStatementSplitter::split($sql, MigrationDialect::Mysql);
        self::assertCount(2, $statements);
    }

    public function testTrailingStatementWithoutSemicolonKept(): void
    {
        $statements = SqlStatementSplitter::split("SELECT 1;\nSELECT 2", MigrationDialect::Mysql);
        self::assertCount(2, $statements);
        self::assertSame('SELECT 2', $statements[1]);
    }

    public function testDashWithoutSpaceIsNotComment(): void
    {
        // MySQL 要求 -- 后跟空白才是注释；1--2 是算术
        $statements = SqlStatementSplitter::split('SELECT 1--2;' . "\n" . 'SELECT 3;', MigrationDialect::Mysql);
        self::assertCount(2, $statements);
        self::assertStringContainsString('1--2', $statements[0]);
    }

    public function testDoubleHyphenCommentInsideStatement(): void
    {
        $sql = "CREATE TABLE a (\n  id int, -- 主键;注释\n  name varchar(8)\n);\nSELECT 1;";
        $statements = SqlStatementSplitter::split($sql, MigrationDialect::Mysql);
        self::assertCount(2, $statements);
        self::assertStringContainsString('name varchar(8)', $statements[0]);
    }

    public function testMysqlBaselineSplitsIntoManyStatements(): void
    {
        $path = __DIR__ . '/../../../../database/migrations/mysql/0001_baseline_1_0_0.sql';
        if (!is_file($path)) {
            self::markTestSkipped('mysql 基线文件尚不存在');
        }
        $statements = SqlStatementSplitter::split((string) file_get_contents($path), MigrationDialect::Mysql);
        // 基线含数十张表与索引，拆分结果必须是多语句且无空语句
        self::assertGreaterThan(50, count($statements));
        foreach ($statements as $statement) {
            self::assertNotSame('', $statement);
        }
        $creates = array_filter(
            $statements,
            static fn (string $statement): bool => str_contains($statement, 'CREATE TABLE sand_system_user'),
        );
        self::assertNotEmpty($creates);
    }

    /** @param list<string> $expected */
    #[DataProvider('dialectBoundaries')]
    public function testBoundariesFollowServerLexer(MigrationDialect $dialect, string $sql, array $expected): void
    {
        self::assertSame($expected, SqlStatementSplitter::split($sql, $dialect));
    }

    /** @return iterable<string, array{MigrationDialect, string, list<string>}> */
    public static function dialectBoundaries(): iterable
    {
        $postgres = MigrationDialect::Postgres;
        $mysql = MigrationDialect::Mysql;
        yield 'PG 行注释到 LF 为止' => [$postgres, "-- a\nDROP TABLE x;", ["-- a\nDROP TABLE x"]];
        yield 'PG 行注释到 CR 为止' => [$postgres, "-- a\rDROP TABLE x;", ["-- a\rDROP TABLE x"]];
        yield 'PG 行注释到 CRLF 为止' => [$postgres, "-- a\r\nDROP TABLE x;", ["-- a\r\nDROP TABLE x"]];
        yield 'MySQL 行注释不认 CR' => [$mysql, "-- a\rDROP TABLE x;", []];
        yield 'MySQL 行注释认 CRLF' => [$mysql, "-- a\r\nDROP TABLE x;", ["-- a\r\nDROP TABLE x"]];
        yield 'PG 双横线无需空白' => [$postgres, "--a;b\nSELECT 1;", ["--a;b\nSELECT 1"]];
        yield 'PG 井号不是注释' => [$postgres, "SELECT 1 # 2;\nSELECT 3;", ['SELECT 1 # 2', 'SELECT 3']];
        yield 'PG 反引号不是引号' => [$postgres, 'SELECT `;SELECT 2', ['SELECT `', 'SELECT 2']];
        yield 'PG 块注释可嵌套' => [$postgres, '/* a /* b */ ; */ SELECT 1;', ['/* a /* b */ ; */ SELECT 1']];
        yield 'MySQL 块注释不嵌套' => [$mysql, '/* a /* b */ SELECT 1; SELECT 2;', ['/* a /* b */ SELECT 1', 'SELECT 2']];
        yield 'PG 普通字符串反斜杠不转义' => [$postgres, "SELECT 'a\\'; SELECT 2;", ["SELECT 'a\\'", 'SELECT 2']];
        yield 'PG E 字符串反斜杠转义' => [$postgres, "SELECT E'a\\';b'; SELECT 2;", ["SELECT E'a\\';b'", 'SELECT 2']];
        yield 'PG 双引号内反斜杠不转义' => [$postgres, 'SELECT "a\\"; SELECT 2;', ['SELECT "a\\"', 'SELECT 2']];
        yield 'PG 美元引用' => [$postgres, 'SELECT $x$ ; $$ ; $x$; SELECT 2;', ['SELECT $x$ ; $$ ; $x$', 'SELECT 2']];
        yield 'PG 标识符内美元号' => [$postgres, 'SELECT a$b; SELECT c$b;', ['SELECT a$b', 'SELECT c$b']];
        yield 'MySQL 可执行注释算语句' => [$mysql, '/*!40101 DROP TABLE x */;', ['/*!40101 DROP TABLE x */']];
    }

    #[DataProvider('ambiguousBytes')]
    public function testAmbiguousBytesAreRejected(MigrationDialect $dialect, string $sql): void
    {
        $this->expectException(MigrationException::class);
        SqlStatementSplitter::split($sql, $dialect);
    }

    /** @return iterable<string, array{MigrationDialect, string}> */
    public static function ambiguousBytes(): iterable
    {
        yield 'NUL 截断' => [MigrationDialect::Postgres, "SELECT 1;\0DROP TABLE x;"];
        yield '未闭合单引号' => [MigrationDialect::Mysql, "SELECT 'a\\';"];
        yield '未闭合嵌套注释' => [MigrationDialect::Postgres, '/* a /* b */ SELECT 1;'];
        yield '未闭合美元引用' => [MigrationDialect::Postgres, 'SELECT $a$ x $b$;'];
        yield 'E 字符串跨行续接' => [MigrationDialect::Postgres, "SELECT E'a'\n'b\\';c';"];
    }
}
