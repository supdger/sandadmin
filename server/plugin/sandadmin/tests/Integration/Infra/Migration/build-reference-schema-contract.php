<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

use Doctrine\DBAL\DriverManager;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Migration\MigrationCatalog;
use Sandadmin\Infra\Migration\MigrationDialect;
use Sandadmin\Infra\Migration\MigrationDownPolicy;
use Sandadmin\Infra\Migration\MigrationFile;
use Sandadmin\Infra\Migration\MigrationRetirement;
use Sandadmin\Infra\Migration\MigrationSchema;
use Sandadmin\Infra\Migration\SqlStatementSplitter;

require dirname(__DIR__, 6) . '/vendor/autoload.php';

/**
 * CI 干净参考库结构清单构建器：只在 APP_ENV=test、SAND_TEST_SCHEMA_DB_URL 指向的
 * 一次性空库执行已发布迁移字节，逐边界用同一探针采集，并实际执行 down 验证净结构。
 * 不建库、不删库、不写仓内清单；候选 JSON 只写 stdout，入仓前必须复核。
 */

$options = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--migrations=(.+)$/', $arg, $match) === 1) {
        $options['migrations'] = $match[1];
        continue;
    }
    if (preg_match('/^--schema-dump=(.+)$/', $arg, $match) === 1) {
        $options['schema_dump'] = $match[1];
        continue;
    }
    fwrite(STDERR, "用法：APP_ENV=test php tests/Integration/Infra/Migration/build-reference-schema-contract.php [--migrations=<dir>] [--schema-dump=<file>]\n");
    exit(2);
}
$baseDir = $options['migrations'] ?? dirname(__DIR__, 4) . '/database/migrations';
$url = getenv('SAND_TEST_SCHEMA_DB_URL');
if (!is_string($url) || $url === '') {
    fwrite(STDERR, "缺少 SAND_TEST_SCHEMA_DB_URL；参考目标必须是预先分配的干净空库\n");
    exit(2);
}
if (MigrationDownPolicy::normalizeEnvironment((string) (getenv('APP_ENV') ?: '')) !== 'test') {
    fwrite(STDERR, "参考库结构采集只允许 APP_ENV=test\n");
    exit(2);
}

try {
    $conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
    $dialect = MigrationDialect::fromConnection($conn);
    $dir = $dialect === MigrationDialect::Mysql ? rtrim($baseDir, '/') . '/mysql' : $baseDir;
    $catalog = MigrationCatalog::load(['host' => $dir]);
    $files = $catalog->forNamespace('host');
    if ($files === []) {
        throw new RuntimeException('参考迁移目录为空');
    }

    $versions = [];
    $versions['0000'] = [
        'complete' => true,
        'evidence' => 'ci-clean-reference-empty-boundary',
        'objects' => [],
    ];
    $initial = MigrationSchema::probeObjects($conn, $dialect);
    foreach ($initial as $key => $object) {
        if (!str_contains((string) $key, 'sand_system_schema_migration') && !str_contains((string) $key, 'sand_system_migration_attempt')) {
            throw new RuntimeException('参考目标不是干净空库，停止采集');
        }
    }

    $snapshots = [];
    $migrationHashes = [];
    foreach ($files as $file) {
        $migrationHashes[$file->version] = $file->checksum;
        $retired = MigrationRetirement::isRetired($file);
        if (!$retired) {
            executeReferenceSql($conn, $dialect, $file->sql());
        }
        $snapshot = stripControlObjects(MigrationSchema::probeObjects($conn, $dialect));
        $snapshots[$file->version] = $snapshot;
        $versions[$file->version] = [
            'complete' => true,
            'evidence' => $retired ? 'd01-frozen-retired-not-executed' : 'ci-clean-reference-up-and-probe',
            'objects' => $snapshot,
        ];
    }

    if (isset($options['schema_dump'])) {
        $driver = $dialect === MigrationDialect::Mysql ? 'mysql' : 'pgsql';
        $installTables = referenceTableNames($snapshot);
        $dump = [
            $driver => [
                'tables' => $installTables,
                'evidence' => 'actual-empty-install-migration-probe',
                'migration_files' => count($files),
                'migration_sha256' => $migrationHashes,
            ],
        ];
        $dumpJson = json_encode($dump, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($dumpJson) || file_put_contents((string) $options['schema_dump'], $dumpJson . "\n") === false) {
            throw new RuntimeException('空安装实表证据写入失败');
        }
    }

    // down 净结构必须由实际演练证实；活跃迁移先从末端回退到退役窗口之前，
    // 在干净的 0014 边界现场演练 D01 退役区间 0015–0040 的 up/down 以采集可信历史结构，
    // 再继续回退 0014–0001 验证最终回到 0000。
    $downTerminal = [];
    $downFiles = array_values(array_filter($files, static fn (MigrationFile $file): bool => $file->hasDown()));
    usort($downFiles, static fn (MigrationFile $left, MigrationFile $right): int => strcmp($right->version, $left->version));
    $retiredFiles = array_values(array_filter($files, static fn (MigrationFile $file): bool => MigrationRetirement::isRetired($file)));
    $retiredVersions = [];
    $retiredManaged = [];
    $retiredProbed = false;
    foreach ($downFiles as $file) {
        $terminal = str_pad((string) ((int) $file->version - 1), 4, '0', STR_PAD_LEFT);
        $downTerminal[$file->version] = $terminal;
        if (MigrationRetirement::isRetired($file)) {
            if (!$retiredProbed && $retiredFiles !== []) {
                $retiredProbed = true;
                $baseBeforeRetired = $snapshots['0014'] ?? [];
                $retiredSnapshots = [];
                foreach ($retiredFiles as $retiredFile) {
                    executeReferenceSql($conn, $dialect, $retiredFile->sql());
                    $retiredSnapshot = stripControlObjects(MigrationSchema::probeObjects($conn, $dialect));
                    $retiredSnapshots[$retiredFile->version] = $retiredSnapshot;
                    $baseDrift = MigrationSchema::diff($baseBeforeRetired, array_intersect_key($retiredSnapshot, $baseBeforeRetired));
                    if ($baseDrift !== []) {
                        throw new RuntimeException("历史退役迁移 {$retiredFile->version} 修改了 0014 核心结构，无法按增量历史变体登记");
                    }
                    $addedObjects = array_diff_key($retiredSnapshot, $baseBeforeRetired);
                    $retiredVersions[$retiredFile->version] = [
                        'complete' => true,
                        'evidence' => 'ci-clean-reference-retired-up-and-probe',
                        'added_objects' => $addedObjects,
                    ];
                    foreach (array_keys($addedObjects) as $key) {
                        $retiredManaged[$key] = true;
                    }
                }
                foreach (array_reverse($retiredFiles) as $retiredFile) {
                    if (!$retiredFile->hasDown()) {
                        continue;
                    }
                    $retiredTerminal = str_pad((string) ((int) $retiredFile->version - 1), 4, '0', STR_PAD_LEFT);
                    executeReferenceSql($conn, $dialect, $retiredFile->downSql());
                    $retiredActual = stripControlObjects(MigrationSchema::probeObjects($conn, $dialect));
                    $expectedRetired = $retiredSnapshots[$retiredTerminal] ?? ($snapshots[$retiredTerminal] ?? []);
                    $retiredDrift = MigrationSchema::diff($expectedRetired, $retiredActual);
                    if ($retiredDrift !== []) {
                        $paths = array_column($retiredDrift, 'path');
                        throw new RuntimeException("历史退役迁移 {$retiredFile->version} down 后净结构与 {$retiredTerminal} 不等价，拒绝生成清单：" . implode(',', array_slice($paths, 0, 8)));
                    }
                }
            }
            continue;
        }
        executeReferenceSql($conn, $dialect, $file->downSql());
        $actual = stripControlObjects(MigrationSchema::probeObjects($conn, $dialect));
        $drift = MigrationSchema::diff($snapshots[$terminal] ?? [], $actual);
        if ($drift !== []) {
            $paths = array_column($drift, 'path');
            throw new RuntimeException("{$file->version} down 后净结构与 {$terminal} 不等价，拒绝生成清单：" . implode(',', array_slice($paths, 0, 8)));
        }
    }

    $managed = [];
    foreach ($snapshots as $objects) {
        foreach (array_keys($objects) as $key) {
            $managed[$key] = true;
        }
    }
    $managedKeys = array_keys($managed);
    sort($managedKeys, SORT_STRING);

    $retiredManagedKeys = array_keys($retiredManaged);
    sort($retiredManagedKeys, SORT_STRING);
    $historicalVariants = $retiredVersions !== []
        ? [
            'd01_retired' => [
                'managed_objects' => $retiredManagedKeys,
                'versions' => $retiredVersions,
            ],
        ]
        : [];

    $fileEntries = [];
    foreach ($files as $file) {
        $fileEntries[$file->version] = [
            'up' => [
                'name' => $file->name,
                'sha256' => $file->checksum,
                'steps' => MigrationSchema::stepsForSql($file->sql(), $file->version, 'up', $dialect),
            ],
            'down' => $file->hasDown() ? [
                'name' => $file->downName,
                'sha256' => $file->downChecksum(),
                'steps' => MigrationSchema::stepsForSql($file->downSql(), $file->version, 'down', $dialect),
            ] : null,
            'backfill' => $file->hasBackfill() ? [
                'name' => $file->backfillName,
                'sha256' => $file->backfillChecksum(),
                'steps' => MigrationSchema::stepsForSql($file->backfillSql(), $file->version, $file->backfillDirection ?? 'up', $dialect, true),
            ] : null,
        ];
    }

    echo MigrationSchema::encodeCanonical([
        'format_version' => 1,
        'dialect' => $dialect->value,
        'namespaces' => [
            'host' => [
                'managed_objects' => $managedKeys,
                'down_terminal' => $downTerminal,
                'files' => $fileEntries,
                'historical_variants' => $historicalVariants,
                'versions' => $versions,
            ],
        ],
    ]);
    $conn->close();
    exit(0);
} catch (Throwable $error) {
    fwrite(STDERR, '参考库结构采集失败：' . $error::class . ' ' . $error->getMessage() . "\n");
    exit(1);
}

/**
 * @param array<string, mixed> $objects
 * @return list<string>
 */
function referenceTableNames(array $objects): array
{
    $tables = [];
    foreach (array_keys($objects) as $key) {
        $key = (string) $key;
        if (!str_starts_with($key, 'table:')) {
            continue;
        }
        $name = substr($key, strlen('table:'));
        $parts = explode('.', $name);
        $table = end($parts);
        if ($table !== '') {
            $tables[] = strtolower($table);
        }
    }
    sort($tables, SORT_STRING);
    return array_values(array_unique($tables));
}

function executeReferenceSql(Doctrine\DBAL\Connection $conn, MigrationDialect $dialect, string $sql): void
{
    $native = $conn->getNativeConnection();
    if (!$native instanceof PDO) {
        throw new RuntimeException('参考目标必须使用 PDO 连接');
    }
    $native->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    if ($dialect === MigrationDialect::Postgres) {
        $native->exec($sql);
        return;
    }
    foreach (SqlStatementSplitter::split($sql, $dialect) as $statement) {
        $native->exec($statement);
    }
}

/**
 * @param array<string, mixed> $objects
 * @return array<string, mixed>
 */
function stripControlObjects(array $objects): array
{
    foreach (array_keys($objects) as $key) {
        if (str_contains((string) $key, 'sand_system_schema_migration') || str_contains((string) $key, 'sand_system_migration_attempt')) {
            unset($objects[$key]);
        }
    }

    /** @var array<string, mixed> $objects */
    return $objects;
}
