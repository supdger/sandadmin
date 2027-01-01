<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Package;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sandadmin\Module\Package\PackageMigrationSql;

/** 插件迁移 SQL 准入：绕过写法必须拒绝，常规建表改表必须放行。 */
final class PackageMigrationSqlTest extends TestCase
{
    private const APP = 'sand-hello';

    private const OWNED = [
        'table:public.sand_hello_item',
        'sequence:public.sand_hello_item_id_seq',
        'index:public.ix_sand_hello_item_name',
    ];

    /** @return array<string, array{string, string, string}> 语句、数据库、期望拒因片段 */
    public static function rejectedStatements(): array
    {
        $add = 'ALTER TABLE sand_hello_item ADD COLUMN c text DEFAULT ';
        $create = 'CREATE TABLE sand_hello_item (id INT) ';
        $hostDrop = 'DROP TABLE sand_system_user';

        return [
            'E 前缀藏 setval' => [$add . "E'\\'' || setval('host_seq', 1)::text", 'pgsql', 'prefixed string literal'],
            '小写 e 前缀' => [$add . "e'x'", 'pgsql', 'prefixed string literal'],
            'U& 前缀' => [$add . "U&'\\0027'", 'pgsql', 'prefixed string literal'],
            'U& 标识符' => ['ALTER TABLE sand_hello_item ADD COLUMN c text DEFAULT U&"setv\\0061l"(\'host_seq\', 1)', 'pgsql', 'prefixed string literal'],
            '反斜杠挨着引号' => [$add . "'\\' || setval('host_seq', 1)::text || ''", 'pgsql', 'ambiguous or unterminated'],
            '美元引号' => [$add . '$a$\'$a$ || setval(\'host_seq\', 1)::text', 'pgsql', 'dollar quoted'],
            '直接调用 setval' => [$add . "setval('host_seq', 1)::text", 'pgsql', 'setval sequence side effect'],
            '加引号的 setval' => [$add . "\"setval\"('host_seq', 1)::text", 'pgsql', 'setval sequence side effect'],
            '标识符里的单引号不能遮住调用' => ["CREATE TABLE sand_hello_item (\"a'\" bigint DEFAULT setval('host_seq', 1), \"b'\" int)", 'pgsql', 'setval sequence side effect'],
            '宿主序列 nextval' => [$add . "nextval('host_seq')::text", 'pgsql', 'sequence reference is not registered'],
            '字面量里的 SQL' => [$add . "query_to_xml('select setval(''host_seq'', 1)', true, true, '')::text", 'pgsql', 'allowlist: query_to_xml'],
            '限定名函数' => [$add . "pg_catalog.query_to_xml('select 1', true, true, '')::text", 'pgsql', 'allowlist: query_to_xml'],
            '其他 schema 的同名函数' => [$add . "host.lower('x')", 'pgsql', 'qualified name'],
            '加引号的未知函数' => [$add . "\"evil\"('x')", 'pgsql', 'allowlist: "evil"'],
            'CHECK 里的未知函数' => ['ALTER TABLE sand_hello_item ADD CONSTRAINT ck_sand_hello_item_c CHECK (evil(c))', 'pgsql', 'allowlist: evil'],
            '改类型 USING 里的未知函数' => ['ALTER TABLE sand_hello_item ALTER COLUMN c TYPE int USING evil(c)', 'pgsql', 'allowlist: evil'],
            '索引表达式里的未知函数' => ['CREATE INDEX ix_sand_hello_item_name ON sand_hello_item (evil(name))', 'pgsql', 'allowlist: evil'],
            'MySQL 未知函数' => ['ALTER TABLE sand_hello_item ADD COLUMN c INT DEFAULT (sleep(5))', 'mysql', 'allowlist: sleep'],
            '无空格行注释' => ["CREATE TABLE sand_hello_item (id int) --'\n; {$hostDrop}; --'", 'pgsql', 'dash comment'],
            '回车结束行注释' => ["-- x\r{$hostDrop};\nCREATE TABLE sand_hello_item (id int)", 'pgsql', 'carriage return'],
            '嵌套块注释' => ["/* /* */ CREATE TABLE sand_hello_item (c text DEFAULT ' */ {$hostDrop}; /* ') */", 'pgsql', 'nested block comment'],
            'MySQL 可执行注释' => [$create . '/*!50000 ENGINE=MERGE */', 'mysql', 'executable mysql comment'],
            'MERGE 带等号' => [$create . 'ENGINE=MERGE UNION=(t1)', 'mysql', 'UNION'],
            'MERGE 带等号跨库' => [$create . 'ENGINE=MERGE UNION=(otherdb.t1)', 'mysql', 'qualified name'],
            'MERGE 省略等号' => [$create . 'ENGINE MERGE UNION (otherdb.t1)', 'mysql', 'UNION'],
            'MRG_MYISAM 同义名' => [$create . 'ENGINE=MRG_MYISAM UNION (otherdb.t1)', 'mysql', 'UNION'],
            'MERGE 挂自己的表' => [$create . 'ENGINE=MERGE UNION=(sand_hello_item)', 'mysql', 'UNION'],
            '没有 ENGINE 的 UNION' => [$create . 'UNION (sand_hello_item)', 'mysql', 'UNION'],
            'MERGE 没有 UNION' => [$create . 'ENGINE=MERGE', 'mysql', 'engine is not InnoDB'],
            '省略等号的 MRG_MYISAM' => [$create . 'ENGINE MRG_MYISAM', 'mysql', 'engine is not InnoDB'],
            '单引号引擎名' => [$create . "ENGINE='MERGE'", 'mysql', 'engine is not InnoDB'],
            '双引号引擎名' => [$create . 'ENGINE "MRG_MYISAM"', 'mysql', 'engine is not InnoDB'],
            '反引号引擎名' => [$create . 'ENGINE=`MERGE`', 'mysql', 'engine is not InnoDB'],
            '重复 ENGINE 后者生效' => [$create . 'ENGINE=InnoDB ENGINE=FEDERATED', 'mysql', 'engine is not InnoDB'],
            '注释字符串不能遮住 UNION' => [$create . "COMMENT \"'\" ENGINE=MERGE UNION=(t1) COMMENT \"'\"", 'mysql', 'UNION'],
            'AS TABLE 拷宿主表' => ['CREATE TABLE sand_hello_item (id) AS TABLE sand_system_user', 'pgsql', 'contains query'],
            'AS 括号包裹 TABLE' => ['CREATE TABLE sand_hello_item (id) AS (TABLE sand_system_user)', 'pgsql', 'contains query'],
            'AS TABLE 且不取数据' => ['CREATE UNLOGGED TABLE sand_hello_item (id) AS TABLE sand_system_user WITH NO DATA', 'pgsql', 'contains query'],
            '存储参数后的 AS TABLE' => ['CREATE TABLE sand_hello_item (id) WITH (fillfactor = 70) AS TABLE sand_system_user', 'pgsql', 'contains query'],
            'AS VALUES' => ['CREATE TABLE sand_hello_item (id) AS VALUES (1)', 'pgsql', 'contains query'],
            'AS WITH' => ['CREATE TABLE sand_hello_item (id) AS WITH q AS (TABLE sand_system_user) TABLE q', 'pgsql', 'contains query'],
            'AS EXECUTE' => ['CREATE TABLE sand_hello_item (id) AS EXECUTE host_plan', 'pgsql', 'contains query'],
            'AS SELECT' => ['CREATE TABLE sand_hello_item (id) AS SELECT 1', 'pgsql', 'embedded SELECT'],
            'MySQL AS TABLE' => [$create . 'AS TABLE sand_system_user', 'mysql', 'contains query'],
            'MySQL 省略 AS' => [$create . 'TABLE sand_system_user', 'mysql', 'contains query'],
            'MySQL 表选项后省略 AS' => [$create . 'ENGINE=InnoDB IGNORE TABLE sand_system_user', 'mysql', 'contains query'],
            'MySQL 括号包裹 TABLE' => [$create . '(TABLE sand_system_user)', 'mysql', 'contains query'],
            'MySQL 没有列定义' => ['CREATE TABLE sand_hello_item (TABLE sand_system_user)', 'mysql', 'contains query'],
            'MySQL TABLE 紧跟反引号' => [$create . 'TABLE`sand_system_user`', 'mysql', 'contains query'],
            'MySQL 反引号引擎名紧跟 TABLE' => [$create . 'ENGINE=`InnoDB`TABLE sand_system_user', 'mysql', 'contains query'],
            'MySQL 括号里 TABLE 紧跟反引号' => [$create . '(TABLE`sand_system_user`)', 'mysql', 'contains query'],
            'MySQL VALUES' => [$create . 'VALUES ROW(1)', 'mysql', 'contains query'],
            'MySQL 括号包裹 VALUES' => [$create . "ENGINE='InnoDB' (VALUES ROW(1))", 'mysql', 'contains query'],
            'MySQL WITH' => [$create . 'WITH q AS (TABLE sand_system_user) TABLE q', 'mysql', 'contains query'],
            'MySQL 只有括号 WITH' => ['CREATE TABLE sand_hello_item ((WITH q AS (VALUES ROW(1)) TABLE q))', 'mysql', 'contains query'],
            'ALTER 改引擎' => ['ALTER TABLE sand_hello_item ENGINE=MERGE', 'mysql', 'forbidden action'],
            'ALTER 改 UNION' => ['ALTER TABLE sand_hello_item UNION=(t1)', 'mysql', 'forbidden action'],
            'MySQL 控制字符行注释藏 SELECT' => [$create . "COMMENT='x' --\x01'\nSELECT 1 AS id FROM sand_system_user --\x01'", 'mysql', 'control character'],
            '空字节' => [$create . "\0", 'mysql', 'control character'],
            '删除符' => ["CREATE TABLE sand_hello_item\x7f(id int)", 'pgsql', 'control character'],
            '行注释里的控制字符' => ["-- x\x1b\n{$create}", 'mysql', 'control character'],
            '块注释里的控制字符' => ["/* \x08 */ {$create}", 'pgsql', 'control character'],
            '科学计数法连着 TABLE' => [$create . 'AUTO_INCREMENT=1e1TABLE sand_system_user', 'mysql', 'number joined with a word'],
            '小数连着 SELECT' => [$create . 'AUTO_INCREMENT=1.5SELECT 1 AS id', 'mysql', 'number joined with a word'],
            '省略整数位连着 SELECT' => [$create . 'AUTO_INCREMENT=.5SELECT 1 AS id', 'mysql', 'number joined with a word'],
            '数字连着下划线' => [$create . 'AUTO_INCREMENT=1_x', 'mysql', 'number joined with a word'],
            '属性写法调用 nextval' => [$add . "('host_seq'::regclass).nextval", 'pgsql', 'qualified name'],
            '点号两侧留空白' => [$add . "('host_seq'::regclass) . \"nextval\"", 'pgsql', 'qualified name'],
            'pg_catalog 后不是调用' => [$add . "('host_seq'::pg_catalog.regclass)::text", 'pgsql', 'qualified name'],
            '列注释目标多一段' => ["COMMENT ON COLUMN sand_hello_item.name.x IS 'a'", 'pgsql', 'qualified name'],
            '表注释不接受限定名' => ["COMMENT ON TABLE sand_hello_item.name IS 'a'", 'pgsql', 'qualified name'],
            'MySQL 跨库外键' => ['ALTER TABLE sand_hello_item ADD CONSTRAINT fk_sand_hello_item_up FOREIGN KEY (up_id) REFERENCES otherdb.t (id)', 'mysql', 'qualified name'],
            'REFERENCES 紧跟反引号' => ['CREATE TABLE sand_hello_item (id INT, FOREIGN KEY (id) REFERENCES`sand_system_user`(id))', 'mysql', 'outside plugin prefix'],
            'REFERENCES 紧跟双引号' => ['CREATE TABLE sand_hello_item (id int REFERENCES"sand_system_user"(id))', 'pgsql', 'prefixed string literal'],
            'REFERENCES 后没有表名' => ['CREATE TABLE sand_hello_item (id int REFERENCES)', 'pgsql', 'not reliably parseable'],
            'REFERENCES 表名带非 ASCII 尾巴' => ['CREATE TABLE sand_hello_item (id int REFERENCES sand_hello_item表 (id))', 'pgsql', 'not reliably parseable'],
            'MySQL 从宿主表删索引' => ['DROP INDEX ix_sand_hello_item_name ON sand_system_user', 'mysql', 'outside plugin prefix'],
            '默认值里的伪前缀函数' => ['CREATE TABLE sand_hello_item (id INT, n INT DEFAULT evil(16))', 'mysql', 'not in the allowlist'],
            'CHECK 里的伪前缀函数' => ['CREATE TABLE sand_hello_item (id INT, n INT, CHECK (n > evil(16)))', 'mysql', 'not in the allowlist'],
        ];
    }

    #[DataProvider('rejectedStatements')]
    public function testUnsafeStatementIsRejected(string $sql, string $dialect, string $detail): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($detail);

        PackageMigrationSql::assertAllowed($sql, self::APP, $dialect, self::OWNED);
    }

    /** @return array<string, array{string, string}> */
    public static function acceptedStatements(): array
    {
        return [
            '常规 PostgreSQL 建表' => [<<<'SQL'
                -- don't 里的撇号属于注释
                CREATE TABLE sand_hello_item (
                    id bigint NOT NULL DEFAULT nextval('sand_hello_item_id_seq'::regclass),
                    name varchar(128) NOT NULL DEFAULT 'it''s (ok)',
                    slug text CHECK (slug ~ '^\d+$' AND char_length(slug) IN (1, 2)),
                    price numeric(10, 2) NOT NULL DEFAULT 0,
                    embedding vector(3),
                    body jsonb NOT NULL DEFAULT '{"a": "setval(1)"}'::jsonb,
                    create_time timestamp(0) with time zone NOT NULL DEFAULT pg_catalog.now(),
                    CONSTRAINT pk_sand_hello_item PRIMARY KEY (id)
                );
                CREATE INDEX ix_sand_hello_item_name ON sand_hello_item USING btree (lower(name)) WHERE (name IS NOT NULL);
                COMMENT ON TABLE sand_hello_item IS '路径 C:\\ 与 setval(1)';
                SQL, 'pgsql'],
            '外键引用插件表' => ['ALTER TABLE sand_hello_item ADD CONSTRAINT fk_sand_hello_item_up FOREIGN KEY (up_id) REFERENCES "sand_hello_item" (id)', 'pgsql'],
            '常规 MySQL 建表' => [<<<'SQL'
                CREATE TABLE `sand_hello_item` (
                    id bigint NOT NULL,
                    name varchar(128) NOT NULL DEFAULT '' COMMENT "ENGINE=MERGE UNION (x)",
                    kind enum('a', 'b') NOT NULL,
                    create_time datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                    PRIMARY KEY (id),
                    KEY ix_sand_hello_item_name (name)
                ) ENGINE InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='UNION (x)';
                SQL, 'mysql'],
            '分区与存储参数' => ["CREATE TABLE sand_hello_item (id int, \"table\" text, up int GENERATED ALWAYS AS (id + 1) STORED) PARTITION BY RANGE (id) WITH (fillfactor = 70)", 'pgsql'],
            'MySQL 分区' => ["CREATE TABLE sand_hello_item (id INT, `table` INT, up INT AS (id + 1)) ENGINE=InnoDB COMMENT='AS TABLE x' PARTITION BY RANGE (id) (PARTITION p0 VALUES LESS THAN (10), PARTITION p1 VALUES LESS THAN (20))", 'mysql'],
            '制表符与回车换行' => ["-- 编号 1a\r\nCREATE TABLE sand_hello_item (\r\n\tid int NOT NULL,\r\n\tv1 int DEFAULT 1,\f\vrate numeric(5, 2) DEFAULT 1.25\r\n);", 'pgsql'],
            '字符串里的控制字符与点号' => ["ALTER TABLE sand_hello_item ADD COLUMN c text DEFAULT 'a.b 1e1TABLE\x01'", 'pgsql'],
            '数字后接符号' => ['CREATE TABLE sand_hello_item (id INT, n2 DECIMAL(5,2) DEFAULT 1.50, CHECK (n2>0.5 AND n2<10)) AUTO_INCREMENT=100 ENGINE=InnoDB', 'mysql'],
            '科学记号默认值' => ['CREATE TABLE sand_hello_item (id INT, rate double DEFAULT 1e-6, cap double DEFAULT 1.5E+10)', 'mysql'],
            'pgsql 科学记号默认值' => ['CREATE TABLE sand_hello_item (id int, rate numeric DEFAULT 2e4)', 'pgsql'],
            'MySQL 前缀索引' => ['CREATE TABLE `sand_hello_item` (id INT, name varchar(128), KEY ix_sand_hello_item_name (name(16)))', 'mysql'],
            'MySQL 建索引前缀长度' => ['CREATE INDEX ix_sand_hello_item_name ON sand_hello_item (name(16))', 'mysql'],
            'MySQL 多列混合前缀索引' => ['CREATE TABLE `sand_hello_item` (id INT, name varchar(128), slug varchar(64), UNIQUE KEY ux_sand_hello_item_name (name(16), slug))', 'mysql'],
            '列注释目标' => ["COMMENT ON COLUMN sand_hello_item.name IS 'a.b'", 'pgsql'],
            '引号包裹的列注释目标' => ["COMMENT ON COLUMN \"sand_hello_item\".\"name\" IS 'x'", 'pgsql'],
            '外键紧跟反引号' => ['CREATE TABLE sand_hello_item (id INT PRIMARY KEY, up_id INT, FOREIGN KEY (up_id) REFERENCES`sand_hello_item`(id))', 'mysql'],
            '名为 references 的引号列' => ['CREATE TABLE sand_hello_item (id int, "references" int)', 'pgsql'],
            '引号包裹的 InnoDB' => ["CREATE TABLE sand_hello_item (id INT) ENGINE = 'innodb'", 'mysql'],
        ];
    }

    #[DataProvider('acceptedStatements')]
    public function testOrdinaryStatementIsAccepted(string $sql, string $dialect): void
    {
        $this->expectNotToPerformAssertions();

        PackageMigrationSql::assertAllowed($sql, self::APP, $dialect, self::OWNED);
    }

    /** @return array<string, array{?string}> */
    public static function foreignIndexOwners(): array
    {
        return ['宿主表' => ['sand_system_user'], '同前缀但未登记' => ['sand_hello_other'], '查不到索引' => [null]];
    }

    #[DataProvider('foreignIndexOwners')]
    public function testDropIndexRejectsForeignCatalogOwner(?string $owner): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('DROP INDEX catalog owner');

        PackageMigrationSql::assertAllowed(
            'DROP INDEX ix_sand_hello_item_name',
            self::APP,
            'pgsql',
            self::OWNED,
            static fn (string $index): ?string => $owner,
        );
    }

    public function testDropIndexAcceptsOwnCatalogOwner(): void
    {
        $asked = [];
        PackageMigrationSql::assertAllowed(
            'DROP INDEX ix_sand_hello_item_name',
            self::APP,
            'pgsql',
            self::OWNED,
            static function (string $index) use (&$asked): string {
                $asked[] = $index;

                return 'sand_hello_item';
            },
        );

        self::assertSame(['ix_sand_hello_item_name'], $asked);
    }
}
