#!/usr/bin/env php
<?php

declare(strict_types=1);

// 大表在线变更发布前预检。当前阶段只做计划绑定、规模证据与离线/只读预检；
// 不执行 DDL、不写账本、不承接生产在线变更。计划 JSON 规格见
// server/tests/Unit/Infra/Migration/fixtures/online-change/*.json 与数据库治理文档。
// 用法：APP_ENV=test php tools/check-db-change.php --plan=plan.json [--format=text|json]

const OC_ROW_LIMIT = 1000000;
const OC_ROW_PROBE_LIMIT = 1000001;
const OC_BYTE_LIMIT = 10000000000;
const OC_PROBE_TIMEOUT_SECONDS = 5;

/** @param array<string,mixed> $parts */
function ocIssue(string $reason, array $parts = []): array
{
    return ['reason' => $reason] + $parts;
}

/** @param list<array<string,mixed>> $issues */
function ocAdd(array &$issues, string $reason, array $parts = []): void
{
    $issues[] = ocIssue($reason, $parts);
}

/** @return array<string,mixed> */
function ocLoadJson(string $path): array
{
    if (!is_file($path)) {
        throw new RuntimeException('PLAN_UNREADABLE');
    }
    $text = file_get_contents($path);
    if (!is_string($text)) {
        throw new RuntimeException('PLAN_UNREADABLE');
    }
    $data = json_decode($text, true);
    if (!is_array($data) || array_is_list($data)) {
        throw new RuntimeException('PLAN_JSON_INVALID');
    }

    return $data;
}

/** @param array<string,mixed> $plan */
function ocField(array $plan, string $path): mixed
{
    $value = $plan;
    foreach (explode('.', $path) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return null;
        }
        $value = $value[$part];
    }

    return $value;
}

function ocNonEmptyString(mixed $value): bool
{
    return is_string($value) && trim($value) !== '';
}

function ocSha256(mixed $value): bool
{
    return is_string($value) && preg_match('/^[0-9a-f]{64}$/', $value) === 1;
}

function ocDialect(mixed $value): bool
{
    return in_array($value, ['pgsql', 'mysql'], true);
}

/** @return array{sql:string,source:string,path:?string} */
function ocCandidateSql(array $candidate, string $planDir): array
{
    if (isset($candidate['sql']) && is_string($candidate['sql'])) {
        return ['sql' => $candidate['sql'], 'source' => 'inline', 'path' => null];
    }
    if (!ocNonEmptyString($candidate['path'] ?? null)) {
        throw new RuntimeException('CANDIDATE_PATH_MISSING');
    }
    $path = (string) $candidate['path'];
    if (!str_starts_with($path, '/')) {
        $path = $planDir . '/' . $path;
    }
    $resolvedPath = realpath($path);
    if ($resolvedPath === false) {
        throw new RuntimeException('CANDIDATE_FILE_MISSING');
    }
    $sql = file_get_contents($resolvedPath);
    if (!is_string($sql)) {
        throw new RuntimeException('CANDIDATE_FILE_MISSING');
    }

    return ['sql' => $sql, 'source' => 'file', 'path' => $resolvedPath];
}

/** @param list<array<string,mixed>> $issues */
function ocValidatePlanShape(array $plan, array &$issues): void
{
    if (($plan['plan_version'] ?? null) !== 1) {
        ocAdd($issues, 'PLAN_VERSION_UNSUPPORTED');
    }
    if (($plan['environment'] ?? null) !== 'test') {
        ocAdd($issues, 'ENVIRONMENT_NOT_TEST', ['environment' => $plan['environment'] ?? null]);
    }
    foreach (['database.dialect', 'database.identity', 'database.structure_sha256', 'database.baseline_structure_sha256', 'recovery_point.id', 'candidate.sha256'] as $field) {
        if (!ocNonEmptyString(ocField($plan, $field))) {
            ocAdd($issues, 'PLAN_FIELD_MISSING', ['field' => $field]);
        }
    }
    if (!ocDialect(ocField($plan, 'database.dialect'))) {
        ocAdd($issues, 'DIALECT_INVALID');
    }
    foreach (['database.structure_sha256', 'database.baseline_structure_sha256', 'candidate.sha256'] as $field) {
        $value = ocField($plan, $field);
        if ($value !== null && !ocSha256($value)) {
            ocAdd($issues, 'PLAN_DIGEST_INVALID', ['field' => $field]);
        }
    }
    $changes = $plan['changes'] ?? null;
    if (!is_array($changes) || $changes === [] || !array_is_list($changes)) {
        ocAdd($issues, 'PLAN_CHANGES_MISSING');
    }
}

/** @param array<string,mixed> $change */
function ocNumeric(mixed $value): ?int
{
    if (is_int($value) && $value >= 0) {
        return $value;
    }
    if (is_string($value) && ctype_digit($value)) {
        return (int) $value;
    }

    return null;
}

/** @param array<string,mixed> $change */
function ocChangeBytes(array $change): ?int
{
    $table = ocNumeric($change['table_bytes'] ?? null);
    $index = ocNumeric($change['index_bytes'] ?? null);
    if ($table === null || $index === null) {
        return null;
    }

    return $table + $index;
}

/** @param list<array<string,mixed>> $issues */
function ocValidateChanges(array $plan, array &$issues): void
{
    $changes = is_array($plan['changes'] ?? null) ? $plan['changes'] : [];
    $tables = [];
    foreach ($changes as $index => $change) {
        if (!is_array($change)) {
            ocAdd($issues, 'CHANGE_SHAPE_INVALID', ['index' => $index]);
            continue;
        }
        $table = $change['table'] ?? null;
        $operation = $change['operation'] ?? null;
        if (!ocNonEmptyString($table) || !ocNonEmptyString($operation)) {
            ocAdd($issues, 'CHANGE_SHAPE_INVALID', ['index' => $index]);
            continue;
        }
        $table = strtolower((string) $table);
        if (isset($tables[$table . '' . $operation])) {
            ocAdd($issues, 'CHANGE_DUPLICATE', ['table' => $table, 'operation' => (string) $operation]);
        }
        $tables[$table . '' . $operation] = true;
        $isCreateTable = (string) $operation === 'create_table';
        if ($isCreateTable && ($change['prestate_confirmed'] ?? false) !== true) {
            ocAdd($issues, 'PRESTATE_UNCONFIRMED', ['table' => $table]);
        }
        $rows = ocNumeric($change['row_estimate'] ?? null);
        $bytes = ocChangeBytes($change);
        $source = $change['statistics_source'] ?? null;
        $partitioned = ($change['partitioned'] ?? false) === true;
        $partitionBytes = ocNumeric($change['partition_total_bytes'] ?? null);
        if ($rows === null || $bytes === null || !in_array($source, ['catalog', 'bounded_probe'], true)) {
            ocAdd($issues, 'SIZE_UNKNOWN', ['table' => $table, 'operation' => (string) $operation]);
        } else {
            if ($rows > OC_ROW_LIMIT) {
                ocAdd($issues, 'ROW_LIMIT_EXCEEDED', ['table' => $table, 'rows' => $rows, 'limit' => OC_ROW_LIMIT]);
            }
            if ($bytes > OC_BYTE_LIMIT) {
                ocAdd($issues, 'BYTE_LIMIT_EXCEEDED', ['table' => $table, 'bytes' => $bytes, 'limit' => OC_BYTE_LIMIT]);
            }
        }
        if ($partitioned && $partitionBytes === null) {
            ocAdd($issues, 'PARTITION_SIZE_UNKNOWN', ['table' => $table]);
        }
        if ($partitioned && $partitionBytes !== null && $partitionBytes > OC_BYTE_LIMIT) {
            ocAdd($issues, 'BYTE_LIMIT_EXCEEDED', ['table' => $table, 'bytes' => $partitionBytes, 'limit' => OC_BYTE_LIMIT, 'scope' => 'partitions']);
        }
        if (($change['privileges_verified'] ?? false) !== true) {
            ocAdd($issues, 'PRIVILEGES_UNVERIFIED', ['table' => $table]);
        }
        if (($change['target_verified'] ?? false) !== true) {
            ocAdd($issues, 'TARGET_UNVERIFIED', ['table' => $table]);
        }
        if (($change['object_matches_baseline'] ?? false) !== true) {
            ocAdd($issues, 'OBJECT_DIFFERS_FROM_BASELINE', ['table' => $table]);
        }
    }
}


/** @return list<string> */
function ocSqlTables(string $sql): array
{
    $tables = [];
    if (preg_match_all('/\bALTER\s+TABLE\s+(?:IF\s+EXISTS\s+)?((?:`[^`]+`|"[^"]+"|[a-zA-Z_][\w]*)(?:\s*\.\s*(?:`[^`]+`|"[^"]+"|[a-zA-Z_][\w]*))?)/i', $sql, $matches) !== false) {
        foreach ($matches[1] as $raw) { $tables[] = ocSqlIdent($raw); }
    }
    if (preg_match_all('/\bCREATE\s+(?:UNIQUE\s+)?INDEX\s+(?:CONCURRENTLY\s+)?\S+\s+ON\s+((?:`[^`]+`|"[^"]+"|[a-zA-Z_][\w]*)(?:\s*\.\s*(?:`[^`]+`|"[^"]+"|[a-zA-Z_][\w]*))?)/i', $sql, $matches) !== false) {
        foreach ($matches[1] as $raw) { $tables[] = ocSqlIdent($raw); }
    }
    if (preg_match_all('/\bCREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?((?:`[^`]+`|"[^"]+"|[a-zA-Z_][\w]*)(?:\s*\.\s*(?:`[^`]+`|"[^"]+"|[a-zA-Z_][\w]*))?)/i', $sql, $matches) !== false) {
        foreach ($matches[1] as $raw) { $tables[] = ocSqlIdent($raw); }
    }

    return array_values(array_unique(array_filter($tables)));
}

function ocSqlIdent(string $raw): string
{
    $ident = strtolower(trim((string) preg_replace('/\s+/', '', $raw)));
    if (str_contains($ident, '.')) { $ident = substr($ident, (int) strrpos($ident, '.') + 1); }
    return trim($ident, '`"');
}

/** @param list<array<string,mixed>> $issues */
function ocValidateSql(array $plan, string $sql, string $sourcePath, array &$issues): void
{
    $sha = hash('sha256', $sql);
    if ($sha !== ocField($plan, 'candidate.sha256')) {
        ocAdd($issues, 'CANDIDATE_DIGEST_MISMATCH', ['expected' => ocField($plan, 'candidate.sha256'), 'actual' => $sha]);
    }
    $base = strtolower(basename($sourcePath !== '' ? $sourcePath : (string) ($plan['candidate']['path'] ?? '')));
    if (str_starts_with($base, '0007_align_metric_sample_columns')) {
        ocAdd($issues, 'FROZEN_MIGRATION_REPLAY', ['file' => $base]);
    }
    if (preg_match('/\bCREATE\s+(?:UNIQUE\s+)?INDEX\s+CONCURRENTLY\b/i', $sql) === 1) {
        $hasTimeout = preg_match('/\b(lock_timeout|statement_timeout|MAX_EXECUTION_TIME)\b/i', $sql) === 1;
        ocAdd($issues, $hasTimeout ? 'ONLINE_EXECUTION_BLOCKED' : 'CONCURRENT_INDEX_UNGUARDED', [
            'detail' => $hasTimeout ? '当前阶段只交付预检与离线计划，不执行在线 DDL' : '并发索引缺少超时、取消与恢复证据',
        ]);
    }
    if (preg_match('/\b(BEGIN|COMMIT|ROLLBACK|START\s+TRANSACTION|SET\s+(?:SESSION\s+)?(?:lock_timeout|statement_timeout|default_transaction_read_only|MAX_EXECUTION_TIME))\b/i', $sql) === 1) {
        ocAdd($issues, 'SESSION_OR_TRANSACTION_SQL');
    }
    if (preg_match('/\bIF\s+NOT\s+EXISTS\b/i', $sql) === 1) {
        ocAdd($issues, 'IF_NOT_EXISTS_FORBIDDEN');
    }
    if (preg_match('/\b(INSERT|UPDATE|DELETE)\b/i', $sql) === 1) {
        ocAdd($issues, 'BACKFILL_IN_ONLINE_DDL');
    }
    if (preg_match('/\bALTER\s+TABLE\b/i', $sql) !== 1
        && preg_match('/\bCREATE\s+(?:UNIQUE\s+)?INDEX\b/i', $sql) !== 1
        && preg_match('/\bCREATE\s+TABLE\b/i', $sql) !== 1) {
        ocAdd($issues, 'ONLINE_CHANGE_UNRECOGNIZED');
    }
    $declared = [];
    foreach ((array) ($plan['changes'] ?? []) as $change) {
        if (is_array($change) && ocNonEmptyString($change['table'] ?? null)) {
            $declared[] = strtolower((string) $change['table']);
        }
    }
    $candidateTables = ocSqlTables($sql);
    foreach (array_diff($candidateTables, array_unique($declared)) as $table) {
        ocAdd($issues, 'AFFECTED_TABLE_UNVERIFIED', ['table' => $table]);
    }
    foreach (array_diff(array_unique($declared), $candidateTables) as $table) {
        ocAdd($issues, 'PLAN_TABLE_NOT_IN_CANDIDATE', ['table' => $table]);
    }
}

/** @param list<array<string,mixed>> $issues */
function ocValidateBinding(array $plan, array &$issues): void
{
    if (ocField($plan, 'database.structure_sha256') !== ocField($plan, 'database.baseline_structure_sha256')) {
        ocAdd($issues, 'OBJECT_DIFFERS_FROM_BASELINE', [
            'structure' => ocField($plan, 'database.structure_sha256'),
            'baseline' => ocField($plan, 'database.baseline_structure_sha256'),
        ]);
    }
    $targetIdentity = ocField($plan, 'target.identity');
    if (!ocNonEmptyString($targetIdentity)) {
        ocAdd($issues, 'TARGET_UNVERIFIED', ['field' => 'target.identity']);
    } elseif ($targetIdentity !== ocField($plan, 'database.identity')) {
        ocAdd($issues, 'TARGET_IDENTITY_MISMATCH', ['database' => ocField($plan, 'database.identity'), 'target' => $targetIdentity]);
    }
    $recoveryCaptured = ocField($plan, 'recovery_point.captured_at');
    if (!ocNonEmptyString($recoveryCaptured) || strtotime((string) $recoveryCaptured) === false) {
        ocAdd($issues, 'RECOVERY_POINT_INVALID');
    }
}

function ocQuoteIdentifier(PDO $pdo, string $table): string
{
    if (preg_match('/^[a-z][a-z0-9_]*$/', $table) !== 1) {
        throw new InvalidArgumentException('非法表名');
    }

    return $table;
}

/**
 * 有界行数探针：最多读取 1,000,001 行，达到上限即代表超过普通发布路径。
 * 只用于统计不足时的验证；调用方必须先设置会话超时。
 *
 * @return int 实际读取数，最大 1000001
 */
function ocProbeRows(PDO $pdo, string $table): int
{
    $quoted = ocQuoteIdentifier($pdo, $table);
    $statement = $pdo->query('SELECT 1 FROM ' . $quoted . ' LIMIT ' . OC_ROW_PROBE_LIMIT);
    if (!$statement instanceof PDOStatement) {
        throw new RuntimeException('SIZE_PROBE_FAILED');
    }
    $count = 0;
    while ($statement->fetch(PDO::FETCH_NUM) !== false) {
        $count++;
        if ($count >= OC_ROW_PROBE_LIMIT) {
            break;
        }
    }
    $statement->closeCursor();

    return $count;
}

/**
 * 只读目录统计。返回 rows/table_bytes/index_bytes/partition_total_bytes；
 * 任一值不可得即返回 null，由调用方按 SIZE_UNKNOWN 或有界探针补齐。
 *
 * @return array{rows:?int,table_bytes:?int,index_bytes:?int,partition_total_bytes:?int}|null
 */
function ocCatalogStats(PDO $pdo, string $dialect, string $table): ?array
{
    if ($dialect === 'pgsql') {
        $statement = $pdo->prepare(
            'SELECT c.reltuples::bigint AS rows,'
            . ' pg_relation_size(c.oid) AS table_bytes,'
            . ' pg_indexes_size(c.oid) AS index_bytes,'
            . ' COALESCE((SELECT sum(pg_total_relation_size(p.oid)) FROM pg_inherits i JOIN pg_class p ON p.oid=i.inhrelid WHERE i.inhparent=c.oid),0) AS partition_total_bytes'
            . ' FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace'
            . ' WHERE c.relname=:table AND n.nspname=current_schema()'
        );
        $statement->execute(['table' => $table]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'rows' => ocNumeric($row['rows'] ?? null),
            'table_bytes' => ocNumeric($row['table_bytes'] ?? null),
            'index_bytes' => ocNumeric($row['index_bytes'] ?? null),
            'partition_total_bytes' => ocNumeric($row['partition_total_bytes'] ?? null),
        ];
    }
    $statement = $pdo->prepare(
        'SELECT TABLE_ROWS AS rows, DATA_LENGTH AS table_bytes, INDEX_LENGTH AS index_bytes'
        . ' FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:table'
    );
    $statement->execute(['table' => $table]);
    $row = $statement->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        return null;
    }

    return [
        'rows' => ocNumeric($row['rows'] ?? null),
        'table_bytes' => ocNumeric($row['table_bytes'] ?? null),
        'index_bytes' => ocNumeric($row['index_bytes'] ?? null),
        'partition_total_bytes' => 0,
    ];
}

/**
 * 在线只读校验。显式 opt-in：只有 SAND_TEST_DB_URL 存在且 --probe 才连接；
 * 默认离线，保证预检本身不会成为误连生产库的通道。
 *
 * @param array<string,mixed> $plan
 * @return list<array<string,mixed>>
 */
function ocVerifyAgainstDatabase(array $plan, bool $probe): array
{
    $issues = [];
    if (!$probe) {
        return $issues;
    }
    $url = getenv('SAND_TEST_DB_URL');
    if (!is_string($url) || trim($url) === '') {
        ocAdd($issues, 'PROBE_UNCONFIGURED');

        return $issues;
    }
    $parts = parse_url($url);
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host'], $parts['path'])) {
        ocAdd($issues, 'PROBE_URL_INVALID');

        return $issues;
    }
    $dialect = $parts['scheme'] === 'pgsql' ? 'pgsql' : ($parts['scheme'] === 'mysql' ? 'mysql' : '');
    if ($dialect === '' || $dialect !== ocField($plan, 'database.dialect')) {
        ocAdd($issues, 'DIALECT_MISMATCH');

        return $issues;
    }
    $db = trim((string) $parts['path'], '/');
    $identity = strtolower((string) $parts['host'] . ':' . (string) ($parts['port'] ?? '') . '/' . $db);
    if (!hash_equals(strtolower((string) ocField($plan, 'database.identity')), $identity)) {
        ocAdd($issues, 'TARGET_IDENTITY_MISMATCH', ['database' => ocField($plan, 'database.identity'), 'target' => $identity]);

        return $issues;
    }
    try {
        $dsn = $dialect === 'pgsql'
            ? 'pgsql:host=' . $parts['host'] . ';port=' . ($parts['port'] ?? 5432) . ';dbname=' . $db
            : 'mysql:host=' . $parts['host'] . ';port=' . ($parts['port'] ?? 3306) . ';dbname=' . $db . ';charset=utf8mb4';
        $pdo = new PDO($dsn, (string) ($parts['user'] ?? ''), isset($parts['pass']) ? rawurldecode((string) $parts['pass']) : '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => OC_PROBE_TIMEOUT_SECONDS,
        ]);
        if ($dialect === 'pgsql') {
            $pdo->exec('SET statement_timeout = ' . (OC_PROBE_TIMEOUT_SECONDS * 1000));
            $pdo->exec('SET lock_timeout = 1000');
            $pdo->exec('SET default_transaction_read_only = on');
        } else {
            $pdo->exec('SET SESSION MAX_EXECUTION_TIME = ' . (OC_PROBE_TIMEOUT_SECONDS * 1000));
        }
        foreach ((array) $plan['changes'] as $change) {
            if (!is_array($change) || !ocNonEmptyString($change['table'] ?? null)) {
                continue;
            }
            $table = strtolower((string) $change['table']);
            $stats = ocCatalogStats($pdo, $dialect, $table);
            if ($stats === null) {
                ocAdd($issues, 'OBJECT_DIFFERS_FROM_BASELINE', ['table' => $table, 'detail' => '目标对象不存在或不可见']);
                continue;
            }
            if ($stats['rows'] === null || $stats['table_bytes'] === null || $stats['index_bytes'] === null) {
                try {
                    $rows = ocProbeRows($pdo, $table);
                    if ($rows >= OC_ROW_PROBE_LIMIT) {
                        ocAdd($issues, 'ROW_LIMIT_EXCEEDED', ['table' => $table, 'rows' => '>' . OC_ROW_LIMIT, 'limit' => OC_ROW_LIMIT]);
                    }
                } catch (Throwable) {
                    ocAdd($issues, 'SIZE_UNKNOWN', ['table' => $table]);
                }
                continue;
            }
            $bytes = (int) $stats['table_bytes'] + (int) $stats['index_bytes'];
            if ((int) $stats['rows'] > OC_ROW_LIMIT) {
                ocAdd($issues, 'ROW_LIMIT_EXCEEDED', ['table' => $table, 'rows' => $stats['rows'], 'limit' => OC_ROW_LIMIT]);
            }
            if ($bytes > OC_BYTE_LIMIT) {
                ocAdd($issues, 'BYTE_LIMIT_EXCEEDED', ['table' => $table, 'bytes' => $bytes, 'limit' => OC_BYTE_LIMIT]);
            }
        }
    } catch (Throwable) {
        ocAdd($issues, 'PRIVILEGES_UNVERIFIED', ['detail' => '只读目录连接、会话超时或目录查询失败']);
    }

    return $issues;
}

/** @return list<array<string,mixed>> */
function ocCheckPlan(string $planPath, bool $probe = false): array
{
    $issues = [];
    try {
        $plan = ocLoadJson($planPath);
    } catch (RuntimeException $error) {
        return [ocIssue($error->getMessage(), ['plan' => $planPath])];
    }
    ocValidatePlanShape($plan, $issues);
    if ($issues !== []) {
        return $issues;
    }
    ocValidateBinding($plan, $issues);
    ocValidateChanges($plan, $issues);
    try {
        $candidate = is_array($plan['candidate'] ?? null) ? $plan['candidate'] : [];
        $candidateSql = ocCandidateSql($candidate, dirname($planPath));
        ocValidateSql($plan, $candidateSql['sql'], $candidateSql['path'] ?? '', $issues);
    } catch (RuntimeException $error) {
        ocAdd($issues, $error->getMessage());
    }

    return array_merge($issues, ocVerifyAgainstDatabase($plan, $probe));
}

/** @param list<array<string,mixed>> $issues */
function ocPrint(array $issues, string $format): void
{
    if ($format === 'json') {
        echo json_encode(['ok' => $issues === [], 'issues' => $issues], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";

        return;
    }
    foreach ($issues as $issue) {
        $line = 'FAIL reason=' . $issue['reason'];
        foreach ($issue as $key => $value) {
            if ($key !== 'reason' && is_scalar($value)) {
                $line .= ' ' . $key . '=' . str_replace(["\n", ' '], [' ', '_'], (string) $value);
            }
        }
        echo $line, "\n";
    }
    echo 'check-db-change: ', ($issues === [] ? 'PASS' : 'FAIL'), ' issues=', count($issues), "\n";
}

function ocMain(array $argv): int
{
    $plan = null;
    $format = 'text';
    $probe = false;
    foreach ($argv as $arg) {
        if (str_starts_with($arg, '--plan=')) {
            $plan = substr($arg, 7);
        } elseif (str_starts_with($arg, '--format=')) {
            $format = substr($arg, 9);
        } elseif ($arg === '--probe') {
            $probe = true;
        } else {
            fwrite(STDERR, "未知参数：{$arg}\n");

            return 2;
        }
    }
    if ($plan === null || !in_array($format, ['text', 'json'], true)) {
        fwrite(STDERR, "用法：php tools/check-db-change.php --plan=plan.json [--format=text|json] [--probe]\n");

        return 2;
    }
    if (getenv('APP_ENV') !== 'test') {
        fwrite(STDERR, "拒绝在非 test 环境运行在线变更预检\n");

        return 2;
    }
    $issues = ocCheckPlan($plan, $probe);
    ocPrint($issues, $format);

    return $issues === [] ? 0 : 1;
}

if (realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    exit(ocMain(array_slice($_SERVER['argv'], 1)));
}
