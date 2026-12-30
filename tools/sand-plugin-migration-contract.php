<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

/**
 * 插件示例迁移的结构清单生成器。
 * 只服务脚手架自带的 0001_create_record 示例表；业务插件后续改表时必须用真实参考库重新审定。
 */
function spmcAutoload(): void
{
    $autoload = dirname(__DIR__) . '/server/vendor/autoload.php';
    if (!is_file($autoload)) {
        fwrite(STDERR, "缺少 server/vendor/autoload.php，请先安装后端依赖\n");
        exit(1);
    }
    require_once $autoload;
}

/** @return array<string, mixed> */
function spmcPostgresColumn(string $type, bool $nullable, ?string $default, ?string $collation): array
{
    return [
        'collation' => $collation,
        'comment' => null,
        'default' => $default,
        'generated' => '',
        'identity' => '',
        'nullable' => $nullable,
        'type' => $type,
    ];
}

/** @return array<string, mixed> */
function spmcMysqlColumn(string $type, bool $nullable, ?string $default, ?string $collation, string $extra = ''): array
{
    return [
        'collation' => $collation,
        'comment' => null,
        'default' => $default,
        'extra' => $extra,
        'generation' => null,
        'nullable' => $nullable,
        'type' => $type,
    ];
}

function spmcPostgresIdentifier(string $name): string
{
    return strlen($name) > 63 ? substr($name, 0, 63) : $name;
}

/** @return array<string, mixed> */
function spmcPostgresTableObject(string $table): array
{
    $primaryKey = spmcPostgresIdentifier('pk_' . $table);

    return [
        'type' => 'table',
        'relation_kind' => 'r',
        'persistence' => 'p',
        'comment' => null,
        'columns' => [
            'content' => spmcPostgresColumn('text', false, null, 'default'),
            'create_time' => spmcPostgresColumn('timestamp(0) with time zone', false, 'CURRENT_TIMESTAMP', null),
            'delete_time' => spmcPostgresColumn('timestamp(0) with time zone', true, null, null),
            'id' => spmcPostgresColumn('bigint', false, null, null),
            'status' => spmcPostgresColumn('smallint', false, '1', null),
            'title' => spmcPostgresColumn('character varying(128)', false, null, 'default'),
            'update_time' => spmcPostgresColumn('timestamp(0) with time zone', false, 'CURRENT_TIMESTAMP', null),
        ],
        'constraints' => [
            $primaryKey => [
                'deferrable' => false,
                'definition' => 'PRIMARY KEY (id)',
                'initially_deferred' => false,
                'referenced_table' => null,
                'type' => 'primary_key',
                'validated' => true,
            ],
        ],
        'indexes' => [
            $primaryKey => [
                'definition' => 'CREATE UNIQUE INDEX ' . $primaryKey . ' ON public.' . $table . ' USING btree (id)',
                'method' => 'btree',
                'predicate' => null,
                'primary' => true,
                'ready' => true,
                'unique' => true,
                'valid' => true,
            ],
        ],
        'triggers' => [],
    ];
}

/** @return array<string, mixed> */
function spmcMysqlTableObject(string $table): array
{
    return [
        'type' => 'table',
        'engine' => 'InnoDB',
        'collation' => 'utf8mb4_bin',
        'comment' => null,
        'columns' => [
            'content' => spmcMysqlColumn('text', false, null, 'utf8mb4_bin'),
            'create_time' => spmcMysqlColumn('datetime', false, 'CURRENT_TIMESTAMP', null, 'default_generated'),
            'delete_time' => spmcMysqlColumn('datetime', true, null, null),
            'id' => spmcMysqlColumn('bigint', false, null, null),
            'status' => spmcMysqlColumn('smallint', false, '1', null),
            'title' => spmcMysqlColumn('varchar(128)', false, null, 'utf8mb4_bin'),
            'update_time' => spmcMysqlColumn('datetime', false, 'CURRENT_TIMESTAMP', null, 'default_generated'),
        ],
        'constraints' => [
            'PRIMARY' => [
                'check_clause' => null,
                'columns' => ['id'],
                'delete_rule' => null,
                'enforced' => true,
                'referenced_columns' => [],
                'referenced_table' => null,
                'type' => 'primary_key',
                'update_rule' => null,
            ],
        ],
        'indexes' => [
            'PRIMARY' => [
                'keys' => [[
                    'column' => 'id',
                    'direction' => 'A',
                    'expression' => null,
                    'prefix_length' => null,
                ]],
                'type' => 'btree',
                'unique' => true,
                'visible' => true,
            ],
        ],
        'triggers' => [],
    ];
}

/**
 * 生成并用主干 MigrationCatalog/MigrationSchema 立即复核示例迁移结构清单。
 *
 * @return list<string> 复核问题；空数组表示已写入合法清单
 */
function spmcWriteExampleContract(string $migrationDir, string $namespace, string $table, string $dialectName): array
{
    spmcAutoload();
    $dialect = Sandadmin\Infra\Migration\MigrationDialect::tryFrom($dialectName);
    if (!$dialect instanceof Sandadmin\Infra\Migration\MigrationDialect) {
        return ['迁移方言不受支持：' . $dialectName];
    }
    $upFile = $migrationDir . '/0001_create_record.sql';
    $downFile = $migrationDir . '/0001_create_record.down.sql';
    $up = is_file($upFile) ? file_get_contents($upFile) : false;
    $down = is_file($downFile) ? file_get_contents($downFile) : false;
    if (!is_string($up) || !is_string($down)) {
        return ['示例迁移缺少 0001_create_record.sql 或同名 down 文件'];
    }
    $upChecksum = hash_file('sha256', $upFile);
    $downChecksum = hash_file('sha256', $downFile);
    if (!is_string($upChecksum) || !is_string($downChecksum)) {
        return ['示例迁移摘要计算失败'];
    }

    $objectKey = ($dialect === Sandadmin\Infra\Migration\MigrationDialect::Mysql ? 'table:mysql.' : 'table:public.') . $table;
    $object = $dialect === Sandadmin\Infra\Migration\MigrationDialect::Mysql
        ? spmcMysqlTableObject($table)
        : spmcPostgresTableObject($table);
    $document = [
        'dialect' => $dialect->value,
        'format_version' => 1,
        'x_n00_transition' => '插件迁移发行接入前的脚手架参考结构；发行 ZIP 暂不携带 migrations，仅限源码与测试夹具入口使用',
        'namespaces' => [
            $namespace => [
                'down_terminal' => ['0001' => '0000'],
                'files' => [
                    '0001' => [
                        'down' => [
                            'name' => '0001_create_record.down.sql',
                            'sha256' => $downChecksum,
                            'steps' => Sandadmin\Infra\Migration\MigrationSchema::stepsForSql($down, '0001', 'down', $dialect),
                        ],
                        'up' => [
                            'name' => '0001_create_record.sql',
                            'sha256' => $upChecksum,
                            'steps' => Sandadmin\Infra\Migration\MigrationSchema::stepsForSql($up, '0001', 'up', $dialect),
                        ],
                    ],
                ],
                'managed_objects' => [$objectKey],
                'versions' => [
                    '0000' => [
                        'complete' => true,
                        'evidence' => 'plugin-scaffold-empty-boundary',
                        'objects' => [],
                    ],
                    '0001' => [
                        'complete' => true,
                        'evidence' => 'plugin-scaffold-reference-shape',
                        'objects' => [$objectKey => $object],
                    ],
                ],
            ],
        ],
    ];

    $schema = Sandadmin\Infra\Migration\MigrationSchema::fromDocument($document);
    $catalog = Sandadmin\Infra\Migration\MigrationCatalog::load([$namespace => $migrationDir]);
    $problems = $schema->catalogProblems($catalog);
    if ($problems !== []) {
        return $problems;
    }
    $json = Sandadmin\Infra\Migration\MigrationSchema::encodeCanonical($document);
    if (file_put_contents($migrationDir . '/schema-contract.json', $json . "\n") === false) {
        return ['结构清单写入失败：' . $migrationDir];
    }

    return [];
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $options = getopt('', ['dir:', 'namespace:', 'table:', 'dialect:']);
    foreach (['dir', 'namespace', 'table', 'dialect'] as $key) {
        if (!is_string($options[$key] ?? null) || $options[$key] === '') {
            fwrite(STDERR, "用法：php tools/sand-plugin-migration-contract.php --dir <迁移目录> --namespace <插件标识> --table <表名> --dialect <postgres|mysql>\n");
            exit(1);
        }
    }
    $problems = spmcWriteExampleContract(
        (string) $options['dir'],
        (string) $options['namespace'],
        (string) $options['table'],
        (string) $options['dialect'],
    );
    if ($problems !== []) {
        fwrite(STDERR, implode("\n", $problems) . "\n");
        exit(1);
    }
    echo "PASS 插件迁移结构清单生成并复核通过\n";
}
