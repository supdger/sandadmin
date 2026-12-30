<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Migration;

use PHPUnit\Framework\TestCase;
use Sandadmin\Infra\Migration\MigrationCatalog;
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

    public function testDocumentManifestHashMatchesCanonicalEncoding(): void
    {
        $document = [
            'format_version' => 1,
            'dialect' => 'postgres',
            'namespaces' => [
                'host' => [
                    'z' => ['b' => 1, 'a' => [3, 2, ['x' => true, '中文' => '/']]],
                    'a' => null,
                    'list' => [['b' => 2, 'a' => 1]],
                    'empty' => [],
                ],
            ],
        ];

        self::assertSame(
            hash('sha256', MigrationSchema::encodeCanonical($document)),
            MigrationSchema::fromDocument($document)->manifestHash(),
        );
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

    public function testRelevantFilteringIgnoresForeignRegisteredObjects(): void
    {
        $schema = MigrationSchema::fromDocument([
            'format_version' => 1,
            'dialect' => 'postgres',
            'namespaces' => [
                'host' => [
                    'managed_objects' => ['table:public.sand_system_user'],
                ],
                'sand-hello' => [
                    'managed_objects' => ['table:public.sand_hello_entry'],
                ],
            ],
        ]);
        $objects = [
            'table:public.sand_system_user' => ['type' => 'table'],
            'table:public.sand_system_rogue' => ['type' => 'table'],
            'table:public.sand_hello_entry' => ['type' => 'table'],
        ];

        $registered = $schema->allManagedObjectKeys();
        self::assertContains('table:public.sand_system_user', $registered);
        self::assertContains('table:public.sand_hello_entry', $registered);
        $filtered = MigrationSchema::filterRelevantObjects(
            $objects,
            $schema->managedObjectKeys('sand-hello'),
            $registered,
        );
        self::assertArrayNotHasKey('table:public.sand_system_user', $filtered);
        self::assertArrayHasKey('table:public.sand_system_rogue', $filtered);
        self::assertArrayHasKey('table:public.sand_hello_entry', $filtered);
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
}
