<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Migration;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Migration\Exception\MigrationException;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationSchema;

/**
 * 结构清单的静态核验：文件摘要必须全量匹配；漂移报告必须给出稳定路径与 code=4，
 * 且比对不得学习或改写目标库结构。
 */
final class MigrationSchemaTest extends TestCase
{
    public function testCatalogProblemsReportMissingVersionsAndHashMismatch(): void
    {
        $catalog = MigrationCatalog::load(['host' => __DIR__ . '/fixtures/migrations']);
        $schema = MigrationSchema::fromDocument([
            'format_version' => 1,
            'dialect' => 'postgres',
            'namespaces' => [
                'host' => [
                    'files' => [
                        '0001' => [
                            'up' => ['name' => '0001_create_alpha.sql', 'sha256' => 'bad'],
                            'down' => null,
                        ],
                    ],
                    'versions' => [
                        '0001' => ['complete' => false, 'objects' => []],
                    ],
                ],
            ],
        ]);

        $problems = $schema->catalogProblems($catalog);
        self::assertContains('结构清单 host/0001 未经参考库审定', $problems);
        self::assertContains('结构清单 host/0001 的 up 文件摘要不符', $problems);
        self::assertContains('结构清单缺少 host/0002 的期望结构', $problems);
        self::assertContains('结构清单缺少 host/0003 的期望结构', $problems);
    }

    public function testDiffReportsPreciseStablePathsWithCodeFour(): void
    {
        $expected = [
            'table:public.a' => [
                'columns' => [
                    'id' => ['type' => 'bigint', 'nullable' => false],
                    'name' => ['type' => 'varchar(32)', 'nullable' => false],
                ],
                'indexes' => ['ix_a_name' => ['columns' => [['name' => 'name']]]],
            ],
        ];
        $actual = [
            'table:public.a' => [
                'columns' => [
                    'id' => ['type' => 'integer', 'nullable' => false],
                ],
                'indexes' => ['ix_a_name' => ['columns' => [['name' => 'name', 'direction' => 'DESC']]]],
            ],
        ];

        $differences = MigrationSchema::diff($expected, $actual);
        $paths = array_column($differences, 'path');
        self::assertContains('/table:public.a/columns/id/type', $paths);
        self::assertContains('/table:public.a/columns/name', $paths);
        self::assertContains('/table:public.a/indexes/ix_a_name/columns/0/direction', $paths);
        foreach ($differences as $difference) {
            self::assertSame(4, $difference['code']);
        }
    }

    public function testCatalogProblemsRequireCanonicalStepsAndDownTerminal(): void
    {
        $catalog = MigrationCatalog::load(['host' => __DIR__ . '/fixtures/migrations']);
        $file = $catalog->forNamespace('host')[0];
        $schema = MigrationSchema::fromDocument([
            'format_version' => 1,
            'dialect' => 'postgres',
            'namespaces' => [
                'host' => [
                    'managed_objects' => ['table:public.alpha'],
                    'down_terminal' => ['0001' => '0000'],
                    'files' => [
                        '0001' => [
                            'up' => ['name' => $file->name, 'sha256' => $file->checksum, 'steps' => []],
                            'down' => null,
                        ],
                    ],
                    'versions' => [
                        '0000' => ['complete' => true, 'objects' => []],
                        '0001' => ['complete' => true, 'objects' => []],
                    ],
                ],
            ],
        ]);

        $problems = $schema->catalogProblems($catalog);
        self::assertContains('结构清单 host/0001 的 up 步骤清单不符', $problems);
    }

    public function testPostgresNestedLeadingCommentCannotDisguiseForbiddenStatement(): void
    {
        $this->expectException(MigrationException::class);
        $this->expectExceptionMessage('禁止的事务');

        MigrationSchema::stepsForSql(
            '/* outer /* inner */ CREATE TABLE fake */ DO $$BEGIN END$$',
            '9999',
            'up',
            MigrationDialect::Postgres,
        );
    }

    public function testRelevantFilteringKeepsUndeclaredExtraObjectsVisible(): void
    {
        $objects = [
            'table:public.alpha' => ['type' => 'table'],
            'table:public.sand_system_alpha_detail' => ['type' => 'table'],
            'table:public.unrelated' => ['type' => 'table'],
            'sequence:public.alpha_id_seq' => ['type' => 'sequence', 'owned_by_table' => 'alpha'],
            'table:public.sand_system_schema_migration' => ['type' => 'table'],
        ];

        $filtered = MigrationSchema::filterRelevantObjects($objects, ['table:public.alpha']);
        self::assertArrayHasKey('table:public.alpha', $filtered);
        self::assertArrayHasKey('table:public.sand_system_alpha_detail', $filtered);
        self::assertArrayHasKey('sequence:public.alpha_id_seq', $filtered);
        self::assertArrayNotHasKey('table:public.unrelated', $filtered);
        self::assertArrayNotHasKey('table:public.sand_system_schema_migration', $filtered);
    }


    /**
     * 逐属性构造漂移：列类型/符号、CHECK 生效、索引方向与谓词、FK 动作、额外触发器、
     * 缺失对象都必须落到精确路径。该纯结构比对不发送业务 SQL。
     *
     * @dataProvider driftCases
     * @param array<string, mixed> $mutation
     */
    public function testReportsDriftByObjectAndAttribute(array $mutation, string $expectedPath): void
    {
        $expected = [
            'table:public.alpha' => [
                'columns' => [
                    'id' => ['type' => 'integer', 'nullable' => false],
                ],
                'constraints' => [
                    'ck_alpha_id' => ['type' => 'check', 'validated' => true],
                    'fk_alpha_parent' => ['type' => 'foreign_key', 'delete_rule' => 'CASCADE'],
                ],
                'indexes' => [
                    'ix_alpha_id' => ['keys' => [['column' => 'id', 'direction' => 'ASC']], 'predicate' => 'id > 0'],
                ],
                'triggers' => [],
            ],
        ];
        $actual = $expected;
        foreach ($mutation as $key => $value) {
            if ($key === 'drop_table') {
                $actual = [];
                continue;
            }
            if ($key === 'add_trigger') {
                $triggers = isset($actual['table:public.alpha'])
                    ? ($actual['table:public.alpha']['triggers'] ?? null)
                    : null;
                if (is_array($triggers)) {
                    $triggers['trg_alpha'] = ['enabled' => 'O'];
                    $actual['table:public.alpha']['triggers'] = $triggers;
                }
                continue;
            }
            $actual['table:public.alpha'][$key] = $value;
        }

        $paths = array_column(MigrationSchema::diff($expected, $actual), 'path');
        self::assertContains($expectedPath, $paths);
        foreach (MigrationSchema::diff($expected, $actual) as $difference) {
            self::assertSame(4, $difference['code']);
        }
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function driftCases(): iterable
    {
        yield '列类型与宽度' => [
            ['columns' => ['id' => ['type' => 'bigint', 'nullable' => false]]],
            '/table:public.alpha/columns/id/type',
        ];
        yield 'CHECK 未验证' => [
            ['constraints' => [
                'ck_alpha_id' => ['type' => 'check', 'validated' => false],
                'fk_alpha_parent' => ['type' => 'foreign_key', 'delete_rule' => 'CASCADE'],
            ]],
            '/table:public.alpha/constraints/ck_alpha_id/validated',
        ];
        yield '索引方向与谓词' => [
            ['indexes' => ['ix_alpha_id' => ['keys' => [['column' => 'id', 'direction' => 'DESC']], 'predicate' => null]]],
            '/table:public.alpha/indexes/ix_alpha_id/keys/0/direction',
        ];
        yield '外键动作' => [
            ['constraints' => [
                'ck_alpha_id' => ['type' => 'check', 'validated' => true],
                'fk_alpha_parent' => ['type' => 'foreign_key', 'delete_rule' => 'RESTRICT'],
            ]],
            '/table:public.alpha/constraints/fk_alpha_parent/delete_rule',
        ];
        yield '额外触发器' => [
            ['add_trigger' => true],
            '/table:public.alpha/triggers/trg_alpha',
        ];
        yield '缺失对象' => [
            ['drop_table' => true],
            '/table:public.alpha',
        ];
    }

    public function testExpectedObjectsRequiresCompleteReviewedEntry(): void
    {
        $schema = MigrationSchema::fromDocument([
            'format_version' => 1,
            'dialect' => 'postgres',
            'namespaces' => [
                'host' => ['versions' => ['0001' => ['complete' => false, 'objects' => []]]],
            ],
        ]);

        $this->expectException(\Sandadmin\Infra\Migration\Exception\MigrationException::class);
        $schema->expectedObjects('host', '0001');
    }

    public function testCommittedContractsKeepCanonicalByteEnding(): void
    {
        // CI 用 cmp 逐字节比对参考库产物，合并冲突残留的多余换行也会让门禁失败。
        $dir = dirname(__DIR__, 4) . '/database/migrations';
        foreach (['/schema-contract.json', '/mysql/schema-contract.json'] as $path) {
            $tail = (string) file_get_contents($dir . $path, false, null, filesize($dir . $path) - 3);
            $this->assertSame("\n}\n", $tail, $path);
        }
    }

    public function testHostManifestsParseAndVerifyWithin128MiBMemoryBudget(): void
    {
        $pgDir = dirname(__DIR__, 4) . '/database/migrations';
        $mysqlDir = $pgDir . '/mysql';

        foreach ([
            [\Sandadmin\Infra\Migration\MigrationDialect::Postgres, $pgDir, 'table:public.'],
            [\Sandadmin\Infra\Migration\MigrationDialect::Mysql, $mysqlDir, 'table:mysql.'],
        ] as [$dialect, $dir, $prefix]) {
            $path = $dir . '/schema-contract.json';
            $before = memory_get_usage(false);
            $catalog = MigrationCatalog::load(['host' => $dir]);
            $schema = MigrationSchema::fromFile($path, $dialect);
            $afterLoad = memory_get_usage(false);

            self::assertSame(hash_file('sha256', $path), $schema->manifestHash());
            self::assertSame([], $schema->catalogProblems($catalog));
            self::assertLessThan(
                16 * 1024 * 1024,
                $afterLoad - $before,
                "{$dialect->value} 流式加载结构清单常驻内存增量必须远低于 128 MiB",
            );

            $v41 = $schema->expectedObjects('host', '0041');
            $v102 = $schema->expectedObjects('host', '0102');
            foreach ([$v41, $v102] as $snapshot) {
                $session = $snapshot[$prefix . 'sand_system_session'] ?? null;
                self::assertIsArray($session);
                $columns = $session['columns'] ?? null;
                self::assertIsArray($columns);
                self::assertArrayHasKey('sudo_until_time', $columns);
            }
            self::assertArrayHasKey($prefix . 'sand_system_plugin_object', $v102);
            self::assertContains($prefix . 'sand_system_plugin_object', $schema->managedObjectKeys('host'));
        }
    }

    /** 回归：表对象嵌套的索引必须占 index: 登记键，否则带独立 CREATE INDEX
     * 的包过得了验包 ownership 却过不了执行前核验，迁移永远开不了工。 */
    public function testManagedObjectKeysIncludeNestedIndexes(): void
    {
        $schema = MigrationSchema::fromDocument([
            'format_version' => 1,
            'dialect' => 'postgres',
            'namespaces' => [
                'sand-hello' => [
                    'versions' => [
                        '0001' => ['objects' => [
                            'table:public.sand_hello_item' => [
                                'columns' => [],
                                'indexes' => ['ix_sand_hello_item_name' => ['columns' => []]],
                            ],
                        ]],
                    ],
                ],
            ],
        ]);

        $keys = $schema->managedObjectKeys('sand-hello');
        self::assertContains('table:public.sand_hello_item', $keys);
        self::assertContains('index:public.ix_sand_hello_item_name', $keys);
    }

    /** 清单只登记表是插件包的常态，执行前核验的归属集合仍须含表内索引。 */
    public function testOwnedObjectKeysAddIndexesBesideManagedTables(): void
    {
        $document = [
            'format_version' => 1,
            'dialect' => 'postgres',
            'namespaces' => [
                'sand-hello' => [
                    'managed_objects' => ['table:public.sand_hello_item'],
                    'down_terminal' => [],
                    'files' => [],
                    'versions' => [
                        '0000' => ['complete' => true, 'objects' => []],
                        '0001' => ['complete' => true, 'objects' => [
                            'table:public.sand_hello_item' => [
                                'type' => 'table',
                                'indexes' => ['ix_sand_hello_item_name' => ['unique' => false]],
                            ],
                        ]],
                    ],
                ],
            ],
        ];
        $expected = ['table:public.sand_hello_item', 'index:public.ix_sand_hello_item_name'];
        self::assertSame($expected, MigrationSchema::fromDocument($document)->ownedObjectKeys('sand-hello'));

        // 执行器走流式装载，与整份文档装载必须给出同一结果
        $path = (string) tempnam(sys_get_temp_dir(), 'sand_schema_owned_');
        try {
            file_put_contents($path, (string) json_encode($document));
            self::assertSame($expected, MigrationSchema::fromFile($path, MigrationDialect::Postgres)->ownedObjectKeys('sand-hello'));
        } finally {
            unlink($path);
        }
    }

    public function testStreamParserKeepsStringsThatCrossReadChunkBoundaries(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'sand_schema_chunk_');
        try {
            // 长字符串让历史变体跨过 64 KiB 缓冲块，块首字符不得被当成转义序列吞掉
            $variants = ['d01_retired' => ['managed_objects' => [str_repeat('a', 70_000) . '"b']]];
            file_put_contents($path, (string) json_encode([
                'format_version' => 1,
                'dialect' => 'postgres',
                'namespaces' => ['host' => ['historical_variants' => $variants]],
            ]));

            $parsed = \Sandadmin\Infra\Migration\SchemaStreamParser::parseFile($path);

            self::assertSame($variants, $parsed['namespaces']['host']['historical_variants'] ?? null);
        } finally {
            unlink($path);
        }
    }

    public function testStreamParserRejectsMalformedAndIncompleteManifests(): void
    {
        $dir = sys_get_temp_dir() . '/sand_schema_stream_' . bin2hex(random_bytes(6));
        mkdir($dir, 0o700, true);
        try {
            $cases = [
                'truncated.json' => '{"format_version":1,"dialect":"postgres","namespaces":{"host":{"versions":{"0001":{"complete":true,"objects":{"a":1}',
                'trailing.json' => '{"format_version":1,"dialect":"postgres","namespaces":{}} trailing',
                'bad_version.json' => '{"format_version":2,"dialect":"postgres","namespaces":{}}',
                'bad_dialect.json' => '{"format_version":1,"dialect":"sqlite","namespaces":{}}',
            ];
            foreach ($cases as $name => $content) {
                $file = $dir . '/' . $name;
                file_put_contents($file, $content);
                try {
                    MigrationSchema::fromFile($file);
                    self::fail("{$name} 必须被流式解析器拒绝");
                } catch (\Sandadmin\Infra\Migration\Exception\MigrationException) {
                    $this->addToAssertionCount(1);
                }
            }

            $unreviewed = $dir . '/unreviewed.json';
            file_put_contents($unreviewed, MigrationSchema::encodeCanonical([
                'format_version' => 1,
                'dialect' => 'postgres',
                'namespaces' => [
                    'host' => [
                        'managed_objects' => ['table:public.alpha'],
                        'versions' => [
                            '0001' => ['complete' => false, 'objects' => ['table:public.alpha' => ['type' => 'table']]],
                        ],
                    ],
                ],
            ]));
            $schema = MigrationSchema::fromFile($unreviewed, \Sandadmin\Infra\Migration\MigrationDialect::Postgres);
            $this->expectException(\Sandadmin\Infra\Migration\Exception\MigrationException::class);
            $schema->expectedObjects('host', '0001');
        } finally {
            foreach (glob($dir . '/*') ?: [] as $path) {
                unlink($path);
            }
            rmdir($dir);
        }
    }
}
