#!/usr/bin/env php
<?php

declare(strict_types=1);

// SandAdmin 1.x 核心纯净度门禁（S11）。
//   php tools/check-core-purity.php [--root=DIR] [--mode=strict|audit] [--json] [--schema-dump=FILE]
// strict：有违例即 exit 1，用作 1.0 发行门禁；audit：如实报告但 exit 0，供剥离过渡期盘点。

/** D01 冻结的 0015–0040 旧 AI 迁移文件名；只允许原样占位，禁止复号另写宿主表。 */
const FROZEN_AI_MIGRATIONS = [
    '0015_create_ai_usage.sql',
    '0016_add_ai_usage_org_time_index.sql',
    '0017_add_ai_usage_scene_time_index.sql',
    '0018_create_ai_tool_audit.sql',
    '0019_add_ai_tool_audit_org_time_index.sql',
    '0020_add_ai_tool_audit_actor_time_index.sql',
    '0021_create_ai_confirmation.sql',
    '0022_add_ai_confirmation_expire_time_index.sql',
    '0023_create_ai_org_config.sql',
    '0024_create_ai_quota.sql',
    '0025_create_ai_quota_lease.sql',
    '0026_add_ai_quota_lease_org_period_index.sql',
    '0027_add_ai_quota_lease_expire_time_index.sql',
    '0028_create_ai_provider.sql',
    '0029_add_ai_provider_org_status_index.sql',
    '0030_create_ai_conversation.sql',
    '0031_add_ai_conversation_actor_id_index.sql',
    '0032_create_ai_message.sql',
    '0033_add_ai_message_conversation_id_index.sql',
    '0034_add_ai_message_org_time_index.sql',
    '0035_create_ai_knowledge_collection.sql',
    '0036_add_ai_knowledge_collection_org_scope_index.sql',
    '0037_create_ai_knowledge_document.sql',
    '0038_add_ai_knowledge_document_org_collection_index.sql',
    '0039_create_ai_knowledge_chunk.sql',
    '0040_add_ai_knowledge_chunk_org_collection_index.sql',
];

const TEXT_EXTENSIONS = [
    'php', 'phtml', 'ts', 'tsx', 'js', 'jsx', 'vue', 'json', 'yaml', 'yml', 'xml', 'sql', 'md', 'txt', 'env', 'ini', 'css', 'html',
];

/** @return array{code:string,check:string,message:string,file:?string,line:?int} */
function purityViolation(string $code, string $check, string $message, ?string $file = null, ?int $line = null): array
{
    return [
        'code' => $code,
        'check' => $check,
        'message' => $message,
        'file' => $file,
        'line' => $line,
    ];
}

/** @param list<array<string,mixed>> $violations */
function purityAdd(array &$violations, string $code, string $check, string $message, ?string $file = null, ?int $line = null): void
{
    $violations[] = purityViolation($code, $check, $message, $file, $line);
}

/** @return list<string> 相对 root 的正斜杠文件路径；git 仓库只按 tracked 文件判定提交纯净度。 */
function purityListFiles(string $root): array
{
    $files = [];
    if (is_dir($root . '/.git')) {
        $raw = shell_exec('git -C ' . escapeshellarg($root) . ' ls-files -z 2>/dev/null');
        if (is_string($raw) && $raw !== '') {
            foreach (explode("\0", $raw) as $file) {
                if ($file !== '' && is_file($root . '/' . $file)) {
                    $files[] = str_replace('\\', '/', $file);
                }
            }
            sort($files);
            return $files;
        }
    }

    if (!is_dir($root)) {
        return [];
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    );
    foreach ($iterator as $item) {
        if (!$item instanceof SplFileInfo || !$item->isFile()) {
            continue;
        }
        $path = str_replace('\\', '/', $item->getPathname());
        $rel = substr($path, strlen(str_replace('\\', '/', $root)) + 1);
        if (str_starts_with($rel, '.git/')) {
            continue;
        }
        $files[] = $rel;
    }
    sort($files);
    return $files;
}

function purityIsTextFile(string $path): bool
{
    $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    return in_array($extension, TEXT_EXTENSIONS, true);
}

/** 契约文档与 D01 冻结迁移是显式历史材料，不按业务残留计。 */
function purityIsAiWhitelist(string $rel): bool
{
    if (str_starts_with($rel, 'server/plugin/sandadmin/database/migrations/')) {
        return true;
    }
    if (str_starts_with($rel, 'server/plugin/sandadmin/docs/')) {
        return true;
    }
    if (str_starts_with($rel, 'server/plugin/sandadmin/contract/')) {
        return true;
    }
    return in_array($rel, ['contract/openapi.yaml', 'contract/api-conventions.md'], true);
}

/**
 * 扫描 SandAI 业务态残留与前端硬编码插件入口。
 *
 * @param list<string> $files
 * @param list<array<string,mixed>> $violations
 */
function purityScanAiResidue(string $root, array $files, array &$violations): int
{
    $scanPrefixes = [
        'server/plugin/sandadmin/',
        'admin-web/src/',
        'server/config/',
        'config/',
    ];
    $scanned = 0;
    foreach ($files as $rel) {
        $inScope = false;
        foreach ($scanPrefixes as $prefix) {
            if (str_starts_with($rel, $prefix)) {
                $inScope = true;
                break;
            }
        }
        if (!$inScope || purityIsAiWhitelist($rel) || !purityIsTextFile($rel)) {
            continue;
        }
        $full = $root . '/' . $rel;
        if (!is_file($full) || filesize($full) > 2_000_000) {
            continue;
        }
        $scanned++;
        if (preg_match('#/(?:Domain|Module|Infra)/Ai(?:/|$)#', $rel) === 1) {
            purityAdd($violations, 'AI_PATH_RESIDUE', 'sandai_zero_residue', '核心目录仍含 Domain/Module/Infra 的 Ai 业务代码路径', $rel);
        }
        $content = file_get_contents($full);
        if (!is_string($content)) {
            continue;
        }
        $lines = explode("\n", $content);
        foreach ($lines as $index => $line) {
            $lineNumber = $index + 1;
            if (preg_match('/\b(?:Domain|Module|Infra)\\\\Ai(?:\\\\|;)/', $line) === 1) {
                purityAdd($violations, 'AI_NAMESPACE_RESIDUE', 'sandai_zero_residue', '仍引用内核 Ai 分层命名空间', $rel, $lineNumber);
            }
            if (preg_match('/\bsand_ai_[a-z0-9_]+\b/', $line) === 1) {
                purityAdd($violations, 'AI_TABLE_REFERENCE', 'sandai_zero_residue', '核心业务文件仍直接引用 sand_ai_* 表', $rel, $lineNumber);
            }
            if (preg_match('/\bsand_ai\.[a-z0-9_.-]+/', $line) === 1) {
                purityAdd($violations, 'AI_EXTENSION_RESIDUE', 'frontend_menu_purity', '默认扩展槽或配置仍引用 sand_ai 扩展点', $rel, $lineNumber);
            }
            if (preg_match('/\bai:[a-z0-9_*:-]+/', $line) === 1) {
                purityAdd($violations, 'AI_PERMISSION_RESIDUE', 'sandai_zero_residue', '权限、菜单或配置仍保留 ai:* 域', $rel, $lineNumber);
            }
            $quotedAiRoute = preg_match('#["\'`]/api/admin/v1/ai(?:/|["\'`])#', $line) === 1
                || preg_match('#["\'`]/ai(?:/|["\'`])#', $line) === 1
                || preg_match('/\bpath\s*:\s*["\']ai(?:\/|["\'])/', $line) === 1
                || preg_match('#(?:^|[\s:=(\["\'])/(?:api/admin/v1/)?ai(?:/|$)#', $line) === 1;
            if ($quotedAiRoute) {
                purityAdd($violations, 'AI_ROUTE_RESIDUE', 'sandai_zero_residue', '路由或前端页面仍保留 AI 入口', $rel, $lineNumber);
            }
            if (preg_match('/\b(?:menu|name|key|label|path)\b[^\n]*["\']ai["\']/i', $line) === 1) {
                purityAdd($violations, 'AI_MENU_RESIDUE', 'frontend_menu_purity', '默认菜单或前端导航仍保留 AI 菜单项', $rel, $lineNumber);
            }
            $pluginDeadlinkExempt = str_starts_with($rel, 'admin-web/src/plugins/') || str_starts_with($rel, 'admin-web/src/' . 'mocks/');
            $frontendTestFile = preg_match('/\.(?:test|spec)\.[tj]sx?$/', basename($rel)) === 1;
            $commentLine = preg_match('/^\s*(?:\/\/|\*|\/\*)/', $line) === 1;
            $concretePluginPath = preg_match('#["\'`]/plugin/(?!:pluginCode)[a-z0-9][a-z0-9-]*(?:[/"\'`]|$)#', $line) === 1;
            if (str_starts_with($rel, 'admin-web/src/') && !$pluginDeadlinkExempt && !$frontendTestFile && !$commentLine && $concretePluginPath) {
                purityAdd($violations, 'FRONTEND_PLUGIN_DEADLINK', 'frontend_menu_purity', '宿主前端硬编码插件页面路径，零插件安装会产生死链', $rel, $lineNumber);
            }
        }
    }
    return $scanned;
}

/** @return list<string> */
function purityFrozenNames(): array
{
    return FROZEN_AI_MIGRATIONS;
}

/**
 * 检查一个方言迁移目录。
 *
 * @param list<string> $files
 * @param list<array<string,mixed>> $violations
 * @return array<string,string> 数字号到相对路径
 */
function purityScanMigrationDir(string $root, array $files, string $dir, string $dialect, array &$violations): array
{
    $byNumber = [];
    $frozen = purityFrozenNames();
    foreach ($files as $rel) {
        if (!str_starts_with($rel, $dir . '/')) {
            continue;
        }
        if ($dialect === 'PostgreSQL' && str_starts_with($rel, $dir . '/mysql/')) {
            continue;
        }
        $base = basename($rel);
        if (!preg_match('/^(\d{4})_.+\.sql$/', $base, $match) || str_ends_with($base, '.down.sql')) {
            continue;
        }
        $number = $match[1];
        if (isset($byNumber[$number])) {
            purityAdd($violations, 'DB_DUPLICATE_MIGRATION_NUMBER', 'database_object_inventory', "{$dialect} 迁移号 {$number} 被多份迁移复用", $rel);
        }
        $byNumber[$number] = $rel;
        $serial = (int) $number;
        if ($serial >= 15 && $serial <= 40 && !in_array($base, $frozen, true)) {
            purityAdd($violations, 'DB_FROZEN_RANGE_REUSED', 'database_object_inventory', "D01 冻结号段 {$number} 出现非冻结白名单迁移 {$base}", $rel);
        }

        $full = $root . '/' . $rel;
        $content = is_file($full) ? file_get_contents($full) : false;
        if (!is_string($content)) {
            continue;
        }
        foreach (explode("\n", $content) as $index => $line) {
            if (preg_match('/\bCREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?(?:[a-zA-Z0-9_]+\.)?([a-zA-Z0-9_]+)/i', $line, $tableMatch) === 1) {
                $table = strtolower($tableMatch[1]);
                if ($serial >= 15 && $serial <= 40 && !str_starts_with($table, 'sand_ai_')) {
                    purityAdd($violations, 'DB_FROZEN_RANGE_HOST_TABLE', 'database_object_inventory', "D01 冻结号段 {$number} 创建或复写宿主表 {$table}", $rel, $index + 1);
                    continue;
                }
                if (str_starts_with($table, 'sand_ai_')) {
                    if (!in_array($base, $frozen, true)) {
                        purityAdd($violations, 'DB_AI_TABLE_IN_CORE', 'database_object_inventory', "非冻结迁移创建 AI 表 {$table}", $rel, $index + 1);
                    }
                    continue;
                }
                if (!str_starts_with($table, 'sand_system_')) {
                    purityAdd($violations, 'DB_UNREGISTERED_PLUGIN_TABLE', 'database_object_inventory', "宿主迁移创建未登记核心表 {$table}，疑似插件表混入", $rel, $index + 1);
                }
                continue;
            }
            if ($serial >= 15 && $serial <= 40 && preg_match('/\bALTER\s+TABLE\s+(?:IF\s+EXISTS\s+)?(?:[a-zA-Z0-9_]+\.)?(sand_system_[a-zA-Z0-9_]+)/i', $line, $alterMatch) === 1) {
                purityAdd($violations, 'DB_FROZEN_RANGE_HOST_TABLE', 'database_object_inventory', "D01 冻结号段 {$number} 复写宿主表 " . strtolower($alterMatch[1]), $rel, $index + 1);
            }
        }
    }
    return $byNumber;
}

/** @return array<string,array{up:?string,down:?string}> 迁移号到冻结 sha256 */
function purityFrozenHashMap(string $contractFile): array
{
    if (!is_file($contractFile)) {
        return [];
    }
    $decoded = json_decode((string) file_get_contents($contractFile), true);
    if (!is_array($decoded)) {
        return [];
    }
    $files = $decoded['namespaces']['host']['files'] ?? [];
    if (!is_array($files)) {
        return [];
    }
    $result = [];
    foreach ($files as $number => $entry) {
        if (!is_string($number) || !is_array($entry)) {
            continue;
        }
        $up = $entry['up']['sha256'] ?? null;
        $down = $entry['down']['sha256'] ?? null;
        $result[$number] = [
            'up' => is_string($up) ? strtolower($up) : null,
            'down' => is_string($down) ? strtolower($down) : null,
        ];
    }
    return $result;
}

/** @return array<string,string> 冻结迁移号到规范 up 文件名 */
function purityFrozenNameMap(): array
{
    $result = [];
    foreach (FROZEN_AI_MIGRATIONS as $name) {
        $number = substr($name, 0, 4);
        $result[$number] = $name;
    }
    return $result;
}

/**
 * 冻结迁移不仅文件名不能复用，字节内容也不许复写；按 schema-contract 内冻结摘要核验。
 *
 * @param list<string> $files
 * @param list<array<string,mixed>> $violations
 */
function purityCheckFrozenHashes(string $root, array $files, string $dir, string $dialect, string $contractFile, array &$violations): void
{
    $hashMap = purityFrozenHashMap($contractFile);
    $upNames = purityFrozenNameMap();
    foreach ($files as $rel) {
        if (!str_starts_with($rel, $dir . '/')) {
            continue;
        }
        if ($dialect === 'PostgreSQL' && str_starts_with($rel, $dir . '/mysql/')) {
            continue;
        }
        $base = basename($rel);
        if (!preg_match('/^(\d{4})_.+\.sql$/', $base, $match)) {
            continue;
        }
        $number = $match[1];
        $serial = (int) $number;
        if ($serial < 15 || $serial > 40 || !isset($upNames[$number])) {
            continue;
        }
        $upName = $upNames[$number];
        $downName = preg_replace('/\.sql$/', '.down.sql', $upName);
        $kind = str_ends_with($base, '.down.sql') ? 'down' : 'up';
        $expectedName = $kind === 'down' ? $downName : $upName;
        if ($base !== $expectedName) {
            continue; // 非冻结文件名已由 DB_FROZEN_RANGE_REUSED 报告
        }
        $expectedHash = $hashMap[$number][$kind] ?? null;
        if (!is_string($expectedHash) || $expectedHash === '') {
            purityAdd($violations, 'DB_FROZEN_HASH_UNVERIFIABLE', 'database_object_inventory', "{$dialect} 冻结迁移 {$base} 在 schema-contract 中缺摘要，无法证明未复写", $rel);
            continue;
        }
        $fileHash = hash_file('sha256', $root . '/' . $rel);
        if (!is_string($fileHash) || strtolower($fileHash) !== $expectedHash) {
            purityAdd($violations, 'DB_FROZEN_MIGRATION_REWRITTEN', 'database_object_inventory', "{$dialect} 冻结迁移 {$base} 内容摘要与 D01 冻结摘要不一致", $rel);
        }
    }
}

/** @return list<string> 核心表名（仅 table 对象，去掉类型与 schema 前缀） */
function purityManagedCoreTables(string $file, string $check, array &$violations): array
{
    if (!is_file($file)) {
        purityAdd($violations, 'DB_SCHEMA_CONTRACT_MISSING', $check, '缺少迁移 schema-contract.json：' . $file);
        return [];
    }
    $decoded = json_decode((string) file_get_contents($file), true);
    if (!is_array($decoded)) {
        purityAdd($violations, 'DB_SCHEMA_CONTRACT_INVALID', $check, 'schema-contract.json 不是合法 JSON', str_replace('\\', '/', $file));
        return [];
    }
    $objects = $decoded['namespaces']['host']['managed_objects'] ?? [];
    if (!is_array($objects)) {
        return [];
    }
    $tables = [];
    foreach ($objects as $object) {
        if (!is_string($object) || !str_starts_with($object, 'table:')) {
            continue;
        }
        $name = substr($object, strlen('table:'));
        $parts = explode('.', $name);
        $table = end($parts);
        if (is_string($table) && $table !== '') {
            $tables[] = strtolower($table);
        }
    }
    sort($tables);
    return array_values(array_unique($tables));
}

/**
 * 校验 D01、核心表登记与 PG/MySQL 空安装结构一致性。
 *
 * @param list<string> $files
 * @param list<array<string,mixed>> $violations
 */
function purityScanDatabase(string $root, array $files, ?string $schemaDump, array &$violations): int
{
    $base = 'server/plugin/sandadmin/database/migrations';
    $pg = purityScanMigrationDir($root, $files, $base, 'PostgreSQL', $violations);
    $mysql = purityScanMigrationDir($root, $files, $base . '/mysql', 'MySQL', $violations);
    foreach ($pg as $number => $rel) {
        if (!isset($mysql[$number])) {
            purityAdd($violations, 'DB_MIGRATION_DIALECT_UNPAIRED', 'database_object_inventory', "PostgreSQL 迁移 {$number} 缺 MySQL 配对", $rel);
        }
    }
    foreach ($mysql as $number => $rel) {
        if (!isset($pg[$number])) {
            purityAdd($violations, 'DB_MIGRATION_DIALECT_UNPAIRED', 'database_object_inventory', "MySQL 迁移 {$number} 缺 PostgreSQL 配对", $rel);
        }
    }

    $pgContract = $root . '/' . $base . '/schema-contract.json';
    $mysqlContract = $root . '/' . $base . '/mysql/schema-contract.json';
    purityCheckFrozenHashes($root, $files, $base, 'PostgreSQL', $pgContract, $violations);
    purityCheckFrozenHashes($root, $files, $base . '/mysql', 'MySQL', $mysqlContract, $violations);
    $pgTables = purityManagedCoreTables($pgContract, 'database_object_inventory', $violations);
    $mysqlTables = purityManagedCoreTables($mysqlContract, 'database_object_inventory', $violations);
    foreach (['pgsql' => $pgTables, 'mysql' => $mysqlTables] as $driver => $tables) {
        foreach ($tables as $table) {
            if (str_starts_with($table, 'sand_ai_')) {
                purityAdd($violations, 'DB_AI_TABLE_IN_SCHEMA', 'database_object_inventory', "{$driver} 核心 schema-contract 仍登记 AI 表 {$table}", str_replace($root . '/', '', $driver === 'pgsql' ? $pgContract : $mysqlContract));
            }
        }
    }
    $pgCore = array_values(array_filter($pgTables, static fn (string $table): bool => !str_starts_with($table, 'sand_ai_')));
    $mysqlCore = array_values(array_filter($mysqlTables, static fn (string $table): bool => !str_starts_with($table, 'sand_ai_')));
    $onlyPg = array_values(array_diff($pgCore, $mysqlCore));
    $onlyMysql = array_values(array_diff($mysqlCore, $pgCore));
    if ($onlyPg !== [] || $onlyMysql !== []) {
        purityAdd(
            $violations,
            'DB_CORE_TABLE_MISMATCH',
            'dual_database_empty_install',
            'PG/MySQL 核心基础表不一致；仅 PG：' . implode(',', $onlyPg) . '；仅 MySQL：' . implode(',', $onlyMysql),
            $base . '/schema-contract.json',
        );
    }

    if ($schemaDump !== null) {
        $decoded = json_decode((string) file_get_contents($schemaDump), true);
        if (!is_array($decoded)) {
            purityAdd($violations, 'DB_SCHEMA_DUMP_INVALID', 'dual_database_empty_install', '--schema-dump 不是合法 JSON', $schemaDump);
        } else {
            $expected = array_values(array_unique(array_merge($pgCore, $mysqlCore)));
            sort($expected);
            foreach (['pgsql', 'mysql'] as $driver) {
                $dumpTableSource = $decoded[$driver] ?? $decoded['tables'][$driver] ?? null;
                if (is_array($dumpTableSource) && is_array($dumpTableSource['tables'] ?? null)) {
                    $dumpTableSource = $dumpTableSource['tables'];
                }
                if (!is_array($dumpTableSource)) {
                    purityAdd($violations, 'DB_SCHEMA_DUMP_DRIVER_MISSING', 'dual_database_empty_install', "schema dump 缺少 {$driver} 表清单", $schemaDump);
                    continue;
                }
                $installedTables = [];
                foreach ($dumpTableSource as $item) {
                    if (is_string($item) || is_int($item)) {
                        $installedTables[] = strtolower((string) $item);
                    }
                }
                $installedTables = array_values(array_unique($installedTables));
                sort($installedTables);
                $missing = array_values(array_diff($expected, $installedTables));
                $unexpected = array_values(array_diff($installedTables, $expected));
                if ($missing !== [] || $unexpected !== []) {
                    purityAdd(
                        $violations,
                        'DB_EMPTY_INSTALL_TABLE_MISMATCH',
                        'dual_database_empty_install',
                        "{$driver} 空安装表结构与契约不一致；缺少：" . implode(',', $missing) . '；多出：' . implode(',', $unexpected),
                        $schemaDump,
                    );
                }
            }
        }
    }
    return count($pg) + count($mysql);
}

/**
 * 检查 vendor 未发包代码、生成物和临时垃圾。
 *
 * @param list<string> $files
 * @param list<array<string,mixed>> $violations
 */
function purityScanVendorArtifacts(string $root, array $files, array &$violations): int
{
    $scanned = 0;
    foreach ($files as $rel) {
        $scanned++;
        if (preg_match('#(^|/)output(/|$)#', $rel) === 1) {
            purityAdd($violations, 'GENERATED_OUTPUT_RESIDUE', 'generated_tree_purity', '仓库含 output/ 临时产物', $rel);
        }
        if (preg_match('#(^|/)(node_modules|admin-web/dist|web/dist|server/runtime)(/|$)#', $rel) === 1) {
            purityAdd($violations, 'GENERATED_BUILD_ARTIFACT_COMMITTED', 'generated_tree_purity', '受管构建或运行生成物被提交', $rel);
        }
        if (preg_match('/\.(?:log|tmp)$/i', $rel) === 1 || in_array(basename($rel), ['.phpunit.result.cache', '.eslintcache'], true)) {
            purityAdd($violations, 'TEMP_ARTIFACT_COMMITTED', 'generated_tree_purity', '日志、临时文件或测试缓存被提交', $rel);
        }
        if (preg_match('/\.(?:png|jpg|jpeg|webp|mp4|mov)$/i', $rel) === 1
            && preg_match('#(^|/)(output|tmp|temp)(/|$)#', $rel) === 1) {
            purityAdd($violations, 'TEMP_SCREENSHOT_COMMITTED', 'generated_tree_purity', '临时截图或录屏产物被提交', $rel);
        }
    }

    $vendorPrefix = 'server/vendor/';
    $vendorFiles = array_values(array_filter($files, static fn (string $rel): bool => str_starts_with($rel, $vendorPrefix)));
    if ($vendorFiles === []) {
        return $scanned;
    }
    $lockFile = $root . '/server/composer.lock';
    $lock = is_file($lockFile) ? json_decode((string) file_get_contents($lockFile), true) : null;
    if (!is_array($lock)) {
        purityAdd($violations, 'VENDOR_LOCK_MISSING', 'generated_tree_purity', 'server/vendor 存在但 composer.lock 缺失或非法，无法证明来源', 'server/composer.lock');
        return $scanned;
    }
    $packageNames = [];
    foreach (['packages', 'packages-dev'] as $section) {
        foreach (($lock[$section] ?? []) as $package) {
            if (is_array($package) && is_string($package['name'] ?? null)) {
                $packageNames[$package['name']] = true;
            }
        }
    }
    $packageDirs = [];
    foreach ($vendorFiles as $rel) {
        $tail = substr($rel, strlen($vendorPrefix));
        $parts = explode('/', $tail);
        if (count($parts) < 2 || in_array($parts[0], ['composer', 'bin'], true)) {
            continue;
        }
        $packageDirs[$parts[0] . '/' . $parts[1]] = true;
    }
    foreach (array_keys($packageDirs) as $package) {
        if (in_array($package, ['supdger/sand-core', 'supdger/sand-package'], true)) {
            purityAdd($violations, 'VENDOR_UNPUBLISHED_COMPONENT', 'generated_tree_purity', "未发包自有组件 {$package} 混入 server/vendor", 'server/vendor/' . $package);
            continue;
        }
        if (!isset($packageNames[$package])) {
            purityAdd($violations, 'VENDOR_UNPUBLISHED_COMPONENT', 'generated_tree_purity', "server/vendor/{$package} 不在 composer.lock 登记，疑似未发包代码", 'server/vendor/' . $package);
        }
    }
    return $scanned;
}

/** @param list<array<string,mixed>> $violations @return array<string,mixed> */
function purityReport(string $root, string $mode, array $violations, array $stats): array
{
    $byCode = [];
    $byCheck = [];
    foreach ($violations as $violation) {
        $code = (string) $violation['code'];
        $check = (string) $violation['check'];
        $byCode[$code] = ($byCode[$code] ?? 0) + 1;
        $byCheck[$check] = ($byCheck[$check] ?? 0) + 1;
    }
    ksort($byCode);
    ksort($byCheck);
    return [
        'tool' => 'check-core-purity',
        'mode' => $mode,
        'root' => $root,
        'passed' => $violations === [],
        'summary' => [
            'violations' => count($violations),
            'by_code' => $byCode,
            'by_check' => $byCheck,
        ],
        'stats' => $stats,
        'violations' => $violations,
    ];
}

$root = dirname(__DIR__);
$mode = 'strict';
$json = false;
$schemaDump = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--root=')) {
        $root = substr($arg, strlen('--root='));
    } elseif (str_starts_with($arg, '--mode=')) {
        $mode = substr($arg, strlen('--mode='));
    } elseif (str_starts_with($arg, '--schema-dump=')) {
        $schemaDump = substr($arg, strlen('--schema-dump='));
    } elseif ($arg === '--json') {
        $json = true;
    } else {
        fwrite(STDERR, "用法：php {$argv[0]} [--root=DIR] [--mode=strict|audit] [--json] [--schema-dump=FILE]\n");
        exit(2);
    }
}
if (!in_array($mode, ['strict', 'audit'], true)) {
    fwrite(STDERR, "--mode 只接受 strict 或 audit\n");
    exit(2);
}
$resolvedRoot = realpath($root);
if ($resolvedRoot === false || !is_dir($resolvedRoot)) {
    fwrite(STDERR, "root 不存在：{$root}\n");
    exit(2);
}
if ($schemaDump !== null && !is_file($schemaDump)) {
    fwrite(STDERR, "schema dump 不存在：{$schemaDump}\n");
    exit(2);
}

$files = purityListFiles($resolvedRoot);
$violations = [];
$stats = [
    'files_total' => count($files),
    'ai_frontend_files_scanned' => purityScanAiResidue($resolvedRoot, $files, $violations),
];
$stats['migration_files_scanned'] = purityScanDatabase($resolvedRoot, $files, $schemaDump, $violations);
$stats['generated_vendor_files_scanned'] = purityScanVendorArtifacts($resolvedRoot, $files, $violations);
$report = purityReport($resolvedRoot, $mode, $violations, $stats);

if ($json) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
} else {
    echo '核心纯净度检查（' . $mode . '）：' . ($report['passed'] ? 'PASS' : 'FAIL') . "\n";
    echo '扫描文件 ' . $stats['files_total'] . ' 个，违例 ' . count($violations) . " 条\n";
    foreach (array_slice($violations, 0, 100) as $violation) {
        $where = ($violation['file'] ?? '-') . ($violation['line'] === null ? '' : ':' . $violation['line']);
        echo '[' . $violation['code'] . '] ' . $where . ' ' . $violation['message'] . "\n";
    }
    if (count($violations) > 100) {
        echo '……其余 ' . (count($violations) - 100) . " 条请用 --json 查看\n";
    }
}

if ($mode === 'audit') {
    exit(0);
}
exit($violations === [] ? 0 : 1);
