<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Module\Package\PluginMigrationSqlValidator;
use Sandadmin\Tests\Support\FileKit;

/** 插件迁移 SQL 边界校验：合法声明式结构语句放行，越权对象与禁止操作前置拒绝。 */
final class PluginMigrationSqlValidatorTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = FileKit::scratchRoot();
        if (!mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            self::fail('无法创建临时目录');
        }
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '' && is_dir($this->dir)) {
            FileKit::removeTree($this->dir);
            $this->dir = '';
        }
    }

    /** @return iterable<string, array{MigrationDialect, string}> */
    public static function validDdl(): iterable
    {
        $create = <<<'SQL'
            CREATE TABLE IF NOT EXISTS sand_alpha_items (
                id bigint NOT NULL,
                parent_id bigint NULL,
                title varchar(128) NOT NULL,
                create_time timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT pk_sand_alpha_items PRIMARY KEY (id),
                CONSTRAINT fk_sand_alpha_items_parent FOREIGN KEY (parent_id) REFERENCES sand_alpha_items (id)
            );
            ALTER TABLE sand_alpha_items ADD COLUMN note text;
            ALTER TABLE sand_alpha_items ADD CONSTRAINT ck_note CHECK (length(note) > 0 AND (id > 0 OR lower(note) IN ('a', 'b')));
            ALTER TABLE sand_alpha_items ADD CONSTRAINT fk_self FOREIGN KEY (parent_id) REFERENCES sand_alpha_items (id) ON DELETE CASCADE;
            CREATE UNIQUE INDEX uk_sand_alpha_items_title ON sand_alpha_items (title);
            COMMENT ON TABLE sand_alpha_items IS 'mentions sand_system_user and GRANT inside a string';
            COMMENT ON COLUMN sand_alpha_items.title IS 'DROP TABLE sand_system_user inside a string';
            SQL;
        yield 'postgres' => [
            MigrationDialect::Postgres,
            $create . "\nDROP INDEX IF EXISTS uk_sand_alpha_items_title;\n",
        ];
        yield 'mysql' => [
            MigrationDialect::Mysql,
            $create . "\nDROP INDEX uk_sand_alpha_items_title ON sand_alpha_items;\n",
        ];
    }

    #[DataProvider('validDdl')]
    public function testOwnedDeclarativeDdlPasses(MigrationDialect $dialect, string $sql): void
    {
        self::assertSame([], $this->problems($sql, $dialect));
    }

    /** @return iterable<string, array{string, string}> */
    public static function outsideObjects(): iterable
    {
        yield 'alter host table' => [
            'ALTER TABLE sand_system_user DROP COLUMN phone;',
            'outside plugin prefix',
        ];
        yield 'drop other plugin table' => [
            'DROP TABLE IF EXISTS sand_beta_items;',
            'outside plugin prefix',
        ];
        yield 'create host table' => [
            'CREATE TABLE sand_system_backdoor (id INT);',
            'outside plugin prefix',
        ];
        yield 'rename escapes prefix' => [
            'ALTER TABLE sand_alpha_items RENAME TO sand_system_items;',
            'escapes the plugin prefix',
        ];
        yield 'qualified own table rejected' => [
            'ALTER TABLE public.sand_alpha_items ADD COLUMN note INT;',
            'qualified or outside plugin prefix',
        ];
        yield 'foreign key to host rejected' => [
            'ALTER TABLE sand_alpha_items ADD CONSTRAINT fk_x FOREIGN KEY (id) REFERENCES sand_system_user(id);',
            'foreign key references an object outside',
        ];
        yield 'index on host table rejected' => [
            'CREATE INDEX ix_sand_system_user_phone ON sand_system_user(phone);',
            'outside plugin prefix',
        ];
        yield 'comment on host table rejected' => [
            "COMMENT ON TABLE sand_system_user IS 'x';",
            'outside plugin prefix',
        ];
        yield 'copy structure rejected' => [
            'CREATE TABLE sand_alpha_copy (LIKE sand_system_user INCLUDING ALL);',
            'LIKE',
        ];
        yield 'copy rows rejected' => [
            'CREATE TABLE sand_alpha_copy AS SELECT * FROM sand_system_user;',
            'explicit column definition list',
        ];
    }

    #[DataProvider('outsideObjects')]
    public function testOutsideObjectIsRejectedBeforeExecution(string $sql, string $expected): void
    {
        $problems = $this->problems($sql, MigrationDialect::Postgres);

        self::assertNotSame([], $problems);
        self::assertStringContainsString($expected, implode("\n", $problems));
    }

    /** @return iterable<string, array{string}> */
    public static function forbiddenOperations(): iterable
    {
        yield 'grant' => ['GRANT SELECT ON sand_alpha_items TO PUBLIC;'];
        yield 'create function' => ["CREATE FUNCTION sand_alpha_fn() RETURNS INT LANGUAGE SQL AS 'SELECT 1';"];
        yield 'copy program' => ["COPY sand_alpha_items FROM PROGRAM 'cat /etc/passwd';"];
        yield 'load data' => ["LOAD DATA INFILE '/tmp/x' INTO TABLE sand_alpha_items;"];
        yield 'update' => ["UPDATE sand_alpha_items SET title = 'x';"];
        yield 'delete' => ['DELETE FROM sand_alpha_items;'];
        yield 'truncate' => ['TRUNCATE TABLE sand_alpha_items;'];
        yield 'ownership change' => ['ALTER TABLE sand_alpha_items OWNER TO root;'];
        yield 'schema move' => ['ALTER TABLE sand_alpha_items SET SCHEMA public;'];
    }

    #[DataProvider('forbiddenOperations')]
    public function testForbiddenOperationIsRejectedBeforeExecution(string $sql): void
    {
        $problems = $this->problems($sql, MigrationDialect::Postgres);

        self::assertNotSame([], $problems);
        self::assertStringContainsString('forbidden', implode("\n", $problems));
    }

    /** @return iterable<string, array{MigrationDialect, string, string}> */
    public static function indirectEffects(): iterable
    {
        $pg = MigrationDialect::Postgres;
        $mysql = MigrationDialect::Mysql;
        $function = 'outside the allowed list';
        yield 'default advances host sequence' => [$pg, "ALTER TABLE sand_alpha_items ADD COLUMN n bigint DEFAULT nextval('sand_system_user_id_seq');", $function];
        yield 'numeric argument call' => [$pg, 'ALTER TABLE sand_alpha_items ADD COLUMN n int DEFAULT lo_unlink(1);', $function];
        yield 'quoted call' => [$pg, 'ALTER TABLE sand_alpha_items ADD CONSTRAINT c CHECK ("host_fn"(id));', $function];
        yield 'qualified call' => [$pg, 'ALTER TABLE sand_alpha_items ADD CONSTRAINT c CHECK (public.lower(note) = note);', $function];
        yield 'conversion call' => [$pg, 'ALTER TABLE sand_alpha_items ALTER COLUMN note TYPE text USING host_fn(note);', $function];
        yield 'index expression' => [$pg, 'CREATE INDEX ix_sand_alpha_items_x ON sand_alpha_items (host_fn(note));', $function];
        yield 'subquery' => [$pg, 'ALTER TABLE sand_alpha_items ADD CONSTRAINT c CHECK (id IN (SELECT id FROM sand_system_user));', 'subquery'];
        yield 'table cascade' => [$pg, 'DROP TABLE sand_alpha_items CASCADE;', 'CASCADE'];
        yield 'column cascade' => [$pg, 'ALTER TABLE sand_alpha_items DROP COLUMN note CASCADE;', 'CASCADE'];
        yield 'foreign engine' => [$mysql, "CREATE TABLE sand_alpha_items (id INT) ENGINE=MERGE UNION=(sand_system_user);", 'forbidden'];
        yield 'csv engine' => [$mysql, 'CREATE TABLE sand_alpha_items (id INT) ENGINE CSV;', 'InnoDB'];
        yield 'file location' => [$mysql, "CREATE TABLE sand_alpha_items (id INT) DATA DIRECTORY='/tmp';", 'directory'];
    }

    #[DataProvider('indirectEffects')]
    public function testIndirectEffectOutsidePluginIsRejected(MigrationDialect $dialect, string $sql, string $expected): void
    {
        self::assertStringContainsString($expected, implode("\n", $this->problems($sql, $dialect)));
    }

    public function testMysqlColumnAndIndexOptionsPass(): void
    {
        $sql = 'CREATE TABLE sand_alpha_items (id INT NOT NULL, title varchar(64), kind ENUM(\'a\',\'b\'), price DECIMAL(10,2),'
            . ' UNIQUE KEY uk_title (title(20)), KEY ix_kind (kind, price)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;';

        self::assertSame([], $this->problems($sql, MigrationDialect::Mysql));
    }

    public function testPostgresStatementBoundaryUsesPostgresStringRules(): void
    {
        $sql = "CREATE TABLE sand_alpha_items (\n"
            . "    id INT NOT NULL PRIMARY KEY,\n"
            . "    note varchar(8) DEFAULT '" . chr(92) . "'\n"
            . ");\n"
            . 'DROP TABLE sand_system_user;';

        $problems = $this->problems($sql, MigrationDialect::Postgres);

        self::assertNotSame([], $problems);
        $text = implode("\n", $problems);
        self::assertStringContainsString('statement 2', $text);
        self::assertStringContainsString('outside plugin prefix', $text);
    }

    /** @return iterable<string, array{string}> */
    public static function postgresLineEndings(): iterable
    {
        yield 'LF' => ["\n"];
        yield 'CRLF' => ["\r\n"];
        yield 'CR' => ["\r"];
    }

    #[DataProvider('postgresLineEndings')]
    public function testPostgresLineEndingCannotHideOutsideDdl(string $lineEnding): void
    {
        $sql = '-- cover' . $lineEnding
            . 'ALTER TABLE sand_system_user DROP COLUMN phone;' . $lineEnding
            . 'ALTER TABLE sand_alpha_items ADD COLUMN note INT;' . $lineEnding
            . 'ALTER TABLE sand_alpha_items DROP COLUMN note;';

        $problems = $this->problems($sql, MigrationDialect::Postgres);

        self::assertNotSame([], $problems);
        self::assertStringContainsString('outside plugin prefix', implode("\n", $problems));
    }

    public function testPostgresDollarAndEscapeStringsDoNotCreateFalseStatements(): void
    {
        $escapeLiteral = 'E' . chr(39) . 'a' . chr(92) . chr(39) . ';b' . chr(39);
        $sql = 'CREATE TABLE sand_alpha_items (id INT NOT NULL PRIMARY KEY, note text DEFAULT $$a;b$$);'
            . "\n"
            . 'ALTER TABLE sand_alpha_items ADD COLUMN escaped text DEFAULT ' . $escapeLiteral . ';';

        self::assertSame([], $this->problems($sql, MigrationDialect::Postgres));
    }

    public function testPostgresQuotedIdentifierAndNestedCommentAreLexed(): void
    {
        $sql = "/* outer /* inner;comment */ still;comment */\n"
            . 'CREATE TABLE "sand_alpha_items" (id INT NOT NULL PRIMARY KEY);';

        self::assertSame([], $this->problems($sql, MigrationDialect::Postgres));
    }

    public function testUnparsablePostgresSqlIsRejectedBeforeExecution(): void
    {
        foreach (["CREATE TABLE sand_alpha_items (note text DEFAULT 'x", 'CREATE TABLE sand_alpha_items (note text DEFAULT $$x'] as $sql) {
            $problems = $this->problems($sql, MigrationDialect::Postgres);

            self::assertNotSame([], $problems);
            self::assertStringContainsString('SQL cannot be parsed completely', implode("\n", $problems));
        }
    }

    public function testDropIndexBoundaryIsDialectAware(): void
    {
        $pg = $this->problems('DROP INDEX ix_sand_system_user_phone;', MigrationDialect::Postgres);
        $mysql = $this->problems('DROP INDEX ix_sand_system_user_phone ON sand_system_user;', MigrationDialect::Mysql);

        self::assertNotSame([], $pg);
        self::assertNotSame([], $mysql);
    }

    public function testCommentsAndStringsDoNotCreateFalsePositives(): void
    {
        $sql = <<<'SQL'
            -- ALTER TABLE sand_system_user DROP COLUMN phone;
            /* GRANT SELECT ON sand_alpha_items TO PUBLIC; */
            CREATE TABLE sand_alpha_items (
                id INT NOT NULL,
                note varchar(128) NOT NULL DEFAULT 'sand_system_user GRANT DELETE'
            );
            COMMENT ON TABLE sand_alpha_items IS 'DROP TABLE sand_system_user';
            SQL;

        self::assertSame([], $this->problems($sql, MigrationDialect::Postgres));
        self::assertSame([], $this->problems($sql, MigrationDialect::Mysql));
    }

    public function testMysqlExecutableCommentInUpIsRejectedBeforeExecution(): void
    {
        $valid = 'CREATE TABLE sand_alpha_items (id INT NOT NULL PRIMARY KEY);';
        foreach ([
            '/*! ALTER TABLE sand_system_user DROP COLUMN phone */',
            '/*!80400 ALTER TABLE sand_system_user DROP COLUMN phone */',
            'ALTER TABLE sand_alpha_items /*! RENAME TO sand_beta_items */',
        ] as $comment) {
            $problems = $this->problems($valid . "\n" . $comment . ';', MigrationDialect::Mysql);

            self::assertNotSame([], $problems);
            self::assertStringContainsString('MySQL executable comment', implode("\n", $problems));
        }
    }

    public function testMysqlExecutableCommentInDownIsRejectedBeforeExecution(): void
    {
        $problems = $this->problems(
            'CREATE TABLE sand_alpha_items (id INT NOT NULL PRIMARY KEY);',
            MigrationDialect::Mysql,
            "DROP TABLE IF EXISTS sand_alpha_items;\n/*! DROP TABLE sand_system_user */;",
        );

        self::assertNotSame([], $problems);
        self::assertStringContainsString('MySQL executable comment', implode("\n", $problems));
    }

    public function testMysqlExecutableCommentInBackfillIsRejectedBeforeExecution(): void
    {
        for ($version = 1; $version <= 42; ++$version) {
            $name = sprintf('%04d_create_items', $version);
            file_put_contents(
                $this->dir . "/{$name}.sql",
                "-- 迁移版本（release_version）：1.0.0\nCREATE TABLE sand_alpha_items (id INT NOT NULL PRIMARY KEY);\n",
            );
            file_put_contents(
                $this->dir . "/{$name}.down.sql",
                "-- 迁移版本（release_version）：1.0.0\nDROP TABLE IF EXISTS sand_alpha_items;\n",
            );
        }
        mkdir($this->dir . '/backfill', 0700);
        file_put_contents(
            $this->dir . '/backfill/legacy_plugin_state_to_installed.sql',
            "/*! UPDATE sand_system_plugin SET state = 'installed' */;",
        );
        $catalog = MigrationCatalog::load(['host' => $this->dir]);

        $problems = PluginMigrationSqlValidator::forPlugin('sand-alpha', MigrationDialect::Mysql)->catalogProblems($catalog);

        self::assertNotSame([], $problems);
        $text = implode("\n", $problems);
        self::assertStringContainsString('backfill/legacy_plugin_state_to_installed.sql', $text);
        self::assertStringContainsString('MySQL executable comment', $text);
    }

    public function testTrailingDotInTargetIsRejected(): void
    {
        $problems = $this->problems('ALTER TABLE sand_alpha_items. ;', MigrationDialect::Postgres);

        self::assertNotSame([], $problems);
        self::assertStringContainsString('table alteration target is missing', implode("\n", $problems));
    }

    public function testProblemTextsAreDiagnosticsNotSqlStatements(): void
    {
        $cases = [
            'CREATE TABLE;',
            'CREATE TABLE sand_alpha_items;',
            'ALTER TABLE;',
            'ALTER TABLE sand_alpha_items OWNER TO root;',
            'ALTER TABLE sand_alpha_items RENAME sand_system_items;',
            'DROP TABLE;',
            'DROP TABLE sand_alpha_items nonsense;',
        ];
        $problems = [];
        foreach ($cases as $sql) {
            array_push($problems, ...$this->problems($sql, MigrationDialect::Postgres));
        }

        self::assertNotSame([], $problems);
        foreach ($problems as $problem) {
            self::assertSame(0, preg_match('/\b(?:CREATE|ALTER|DROP)\s+TABLE\b/i', $problem), $problem);
        }
    }

    /** @return list<string> */
    private function problems(string $up, MigrationDialect $dialect, ?string $down = null): array
    {
        file_put_contents($this->dir . '/0001_create_items.sql', "-- 迁移版本（release_version）：1.0.0\n" . $up . "\n");
        file_put_contents($this->dir . '/0001_create_items.down.sql', "-- 迁移版本（release_version）：1.0.0\n" . ($down ?? 'DROP TABLE IF EXISTS sand_alpha_items;') . "\n");
        $catalog = MigrationCatalog::load(['sand-alpha' => $this->dir]);

        return PluginMigrationSqlValidator::forPlugin('sand-alpha', $dialect)->catalogProblems($catalog);
    }
}
