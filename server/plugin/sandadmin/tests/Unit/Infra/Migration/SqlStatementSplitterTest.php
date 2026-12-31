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
 * 迁移文件语句拆分：分号只在目标数据库词法的语句顶层生效，
 * 引号、标识符、行注释、块注释、dollar quote 与转义序列里的分号不切开语句。
 */
final class SqlStatementSplitterTest extends TestCase
{
    public function testSplitsPlainStatements(): void
    {
        $sql = "CREATE TABLE a (id int);\nCREATE TABLE b (id int);\n";
        $statements = self::mysqlStatements($sql);
        self::assertCount(2, $statements);
        self::assertSame('CREATE TABLE a (id int)', $statements[0]);
        self::assertSame('CREATE TABLE b (id int)', $statements[1]);
    }

    public function testSemicolonInsideSingleQuotesStays(): void
    {
        $statements = self::mysqlStatements("INSERT INTO t VALUES ('a;b');\nSELECT 1;");
        self::assertCount(2, $statements);
        self::assertStringContainsString("'a;b'", $statements[0]);
    }

    public function testSemicolonInsideDoubleQuotesStays(): void
    {
        $statements = self::mysqlStatements('INSERT INTO t VALUES ("x;y");');
        self::assertCount(1, $statements);
        self::assertStringContainsString('"x;y"', $statements[0]);
    }

    public function testSemicolonInsideBackticksStays(): void
    {
        $statements = self::mysqlStatements('CREATE TABLE `weird;name` (id int);');
        self::assertCount(1, $statements);
        self::assertStringContainsString('`weird;name`', $statements[0]);
    }

    public function testEscapedQuoteDoesNotEndString(): void
    {
        $statements = self::mysqlStatements("INSERT INTO t VALUES ('it\\'s;ok');\nSELECT 2;");
        self::assertCount(2, $statements);
        self::assertStringContainsString("it\\'s;ok", $statements[0]);
    }

    public function testDoubledQuoteDoesNotEndString(): void
    {
        $statements = self::mysqlStatements("INSERT INTO t VALUES ('it''s;ok');\nSELECT 3;");
        self::assertCount(2, $statements);
        self::assertStringContainsString("it''s;ok", $statements[0]);
    }

    public function testLineCommentSemicolonIgnored(): void
    {
        $sql = "-- 注释里有分号;不切\nCREATE TABLE a (id int); -- 尾部注释;也不切\nSELECT 1;";
        $statements = self::mysqlStatements($sql);
        self::assertCount(2, $statements);
        self::assertStringContainsString('CREATE TABLE a (id int)', $statements[0]);
    }

    public function testHashCommentSemicolonIgnored(): void
    {
        $sql = "# 注释;\nCREATE TABLE a (id int);";
        $statements = self::mysqlStatements($sql);
        self::assertCount(1, $statements);
    }

    public function testBlockCommentSemicolonIgnored(): void
    {
        $sql = "/* 块注释;分号 */\nCREATE TABLE a (id int);";
        $statements = self::mysqlStatements($sql);
        self::assertCount(1, $statements);
        self::assertStringContainsString('CREATE TABLE a (id int)', $statements[0]);
    }

    public function testCommentOnlySegmentsDropped(): void
    {
        $sql = "-- 纯注释文件头;\n-- 第二行;\n";
        self::assertSame([], self::mysqlStatements($sql));
    }

    public function testEmptyStatementsSkipped(): void
    {
        $sql = "SELECT 1;;;\n;SELECT 2;";
        $statements = self::mysqlStatements($sql);
        self::assertCount(2, $statements);
    }

    public function testTrailingStatementWithoutSemicolonKept(): void
    {
        $statements = self::mysqlStatements("SELECT 1;\nSELECT 2");
        self::assertCount(2, $statements);
        self::assertSame('SELECT 2', $statements[1]);
    }

    public function testDashWithoutSpaceIsNotComment(): void
    {
        // MySQL 要求 -- 后跟空白才是注释；1--2 是算术
        $statements = self::mysqlStatements('SELECT 1--2;' . "\n" . 'SELECT 3;');
        self::assertCount(2, $statements);
        self::assertStringContainsString('1--2', $statements[0]);
    }

    public function testDoubleHyphenCommentInsideStatement(): void
    {
        $sql = "CREATE TABLE a (\n  id int, -- 主键;注释\n  name varchar(8)\n);\nSELECT 1;";
        $statements = self::mysqlStatements($sql);
        self::assertCount(2, $statements);
        self::assertStringContainsString('name varchar(8)', $statements[0]);
    }

    public function testPostgresBackslashDoesNotEscapeOrdinaryString(): void
    {
        $sql = "CREATE TABLE a (note varchar(8) DEFAULT '" . chr(92) . "');\nDROP TABLE b;";
        $statements = self::postgresStatements($sql);

        self::assertCount(2, $statements);
        self::assertStringStartsWith('CREATE TABLE a', $statements[0]);
        self::assertSame('DROP TABLE b', $statements[1]);
    }

    public function testPostgresEscapeStringHonorsBackslash(): void
    {
        $sql = 'SELECT E' . chr(39) . 'a' . chr(92) . chr(39) . ';b' . chr(39) . ";\nSELECT 2;";
        $statements = self::postgresStatements($sql);

        self::assertCount(2, $statements);
        self::assertStringContainsString(';b', $statements[0]);
        self::assertSame('SELECT 2', $statements[1]);
    }

    public function testPostgresDoubleQuotedIdentifierKeepsSemicolon(): void
    {
        $statements = self::postgresStatements('CREATE TABLE "weird;name" (id int);' . "\n" . 'SELECT 1;');

        self::assertCount(2, $statements);
        self::assertStringContainsString('"weird;name"', $statements[0]);
    }

    public function testPostgresDashCommentDoesNotNeedWhitespace(): void
    {
        $statements = self::postgresStatements("--comment;still comment\nCREATE TABLE a (id int);");

        self::assertCount(1, $statements);
        self::assertStringContainsString('CREATE TABLE a', $statements[0]);
    }

    /** @return iterable<string, array{string}> */
    public static function postgresLineEndings(): iterable
    {
        yield 'LF' => ["\n"];
        yield 'CRLF' => ["\r\n"];
        yield 'CR' => ["\r"];
    }

    #[DataProvider('postgresLineEndings')]
    public function testPostgresLineCommentEndsAtLfCrlfAndCr(string $lineEnding): void
    {
        $sql = '-- cover' . $lineEnding . 'SELECT 1;';
        $tokens = SqlStatementSplitter::lex($sql, MigrationDialect::Postgres);

        self::assertSame('comment', $tokens[0]['kind']);
        self::assertSame('-- cover' . $lineEnding, $tokens[0]['raw']);
        $words = array_values(array_map(
            static fn (array $token): string => strtoupper($token['text']),
            array_filter($tokens, static fn (array $token): bool => $token['kind'] === 'word'),
        ));
        self::assertSame(['SELECT'], $words);
    }

    public function testPostgresNestedBlockCommentKeepsSemicolons(): void
    {
        $sql = "/* outer /* inner;comment */ still;comment */\nCREATE TABLE a (id int);";
        $statements = self::postgresStatements($sql);

        self::assertCount(1, $statements);
        self::assertStringContainsString('CREATE TABLE a', $statements[0]);
    }

    public function testPostgresDollarQuotedStringKeepsSemicolons(): void
    {
        $sql = "CREATE FUNCTION f() RETURNS void LANGUAGE plpgsql AS \$\$ BEGIN RAISE NOTICE 'x;y'; END \$\$;\nSELECT 2;";
        $statements = self::postgresStatements($sql);

        self::assertCount(2, $statements);
        self::assertStringContainsString("'x;y'", $statements[0]);
        self::assertSame('SELECT 2', $statements[1]);
    }

    public function testPostgresTaggedDollarQuotedStringKeepsSemicolons(): void
    {
        $sql = "SELECT \$body\$first;second\$body\$;\nSELECT 3;";
        $statements = self::postgresStatements($sql);

        self::assertCount(2, $statements);
        self::assertStringContainsString('first;second', $statements[0]);
        self::assertSame('SELECT 3', $statements[1]);
    }

    /** @return iterable<string, array{string}> */
    public static function unparsablePostgresSql(): iterable
    {
        yield 'unterminated string' => ["SELECT 'x"];
        yield 'unterminated quoted identifier' => ['SELECT "x'];
        yield 'unterminated block comment' => ['/* outer /* inner */ SELECT 1;'];
        yield 'unterminated dollar quote' => ['SELECT $$x;'];
        yield 'unsupported dollar token' => ['SELECT $1;'];
    }

    #[DataProvider('unparsablePostgresSql')]
    public function testUnparsablePostgresSqlFailsClosed(string $sql): void
    {
        $this->expectException(MigrationException::class);
        self::postgresStatements($sql);
    }

    public function testExecutableCommentSyntaxIsDetected(): void
    {
        $cases = [
            'unversioned' => "CREATE TABLE a (id int);\n/*! ALTER TABLE a DROP COLUMN id */;",
            'versioned' => "CREATE TABLE a (id int);\n/*!80400 ALTER TABLE a DROP COLUMN id */;",
            'inside string is fail-closed' => "CREATE TABLE a (note varchar(32) DEFAULT '/*! not executable text */');",
        ];
        foreach ($cases as $label => $sql) {
            self::assertTrue(SqlStatementSplitter::hasExecutableCommentSyntax($sql), $label);
        }
    }

    public function testOrdinaryCommentsDoNotUseExecutableSyntax(): void
    {
        $cases = [
            "-- 普通行注释\nCREATE TABLE a (id int);",
            "/* 普通块注释 */\nCREATE TABLE a (id int);",
            "/*+ ordinary optimizer hint */\nCREATE TABLE a (id int);",
        ];
        foreach ($cases as $sql) {
            self::assertFalse(SqlStatementSplitter::hasExecutableCommentSyntax($sql));
        }
    }

    public function testMysqlBaselineSplitsIntoManyStatements(): void
    {
        $path = __DIR__ . '/../../../../database/migrations/mysql/0001_baseline_1_0_0.sql';
        if (!is_file($path)) {
            self::markTestSkipped('mysql 基线文件尚不存在');
        }
        $statements = self::mysqlStatements((string) file_get_contents($path));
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

    /** @return list<string> */
    private static function mysqlStatements(string $sql): array
    {
        return SqlStatementSplitter::split($sql, MigrationDialect::Mysql);
    }

    /** @return list<string> */
    private static function postgresStatements(string $sql): array
    {
        return SqlStatementSplitter::split($sql, MigrationDialect::Postgres);
    }
}
