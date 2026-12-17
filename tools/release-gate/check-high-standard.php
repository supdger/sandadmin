#!/usr/bin/env php
<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

const LOCKED_PG = [
    '0001_baseline_1_0_0.sql' => 'd2dc35f04f9f50494ac5250379ded6dd03f642ba70a18d60bc4f27bb529fe232',
    '0002_add_dict_type_extension_key.sql' => '34e94ce2e19cc67e01cd190f29ccfcf125070fc9c4414734b5bc4edaecc2dac8',
    '0003_add_lifecycle_request_stage_key.sql' => '0e33062d870a5242709857bfb4922a8bb442e6a6cbc0872727a45ca3f07c6616',
    '0004_widen_announcement_level.sql' => 'baf74e09757e4623b37dac9634fa1ae68365857dc46f9e5887bc9d9ba62bcad9',
    '0005_add_dict_item_ref.sql' => '0d3ee728f430e2bbb6bfd5966cf1738903e8d6f81f5f6e1a418655cc66b34b95',
    '0006_suspend_plugin_override.sql' => 'cd0f6a4b241eaace09b1c27381e45e183d5c22ded07cc2f93f4c0d69735823de',
    '0007_align_metric_sample_columns.sql' => '8414573a1d3a32f549accb9b57d8061b6a892e47e5b98479c5b21814100668a8',
];

const LOCKED_MYSQL = [
    '0001_baseline_1_0_0.sql' => '1436f225c1b264a00363acc8badc4f5daafa75a6a3afcfe3c36c40aee8cf244c',
    '0002_add_dict_type_extension_key.sql' => 'd7ccadf09bfd7f603914f56e877f491f1e0df36cd97f27b3ebb8aa016bff4c23',
    '0003_add_lifecycle_request_stage_key.sql' => '35581e3e18e8900881437a1cb61faecefc006b38f621ce10f1ff161d8c9a9420',
    '0004_widen_announcement_level.sql' => 'efb969dea340c81ab79c05b2c1042a73708ccd0a8db306e78b0b2468ce914e12',
    '0005_add_dict_item_ref.sql' => '74efd06f2b5e3f026cad756cc444ab7eedd63fed8a21b83a74bf35e9eec5db00',
    '0006_suspend_plugin_override.sql' => '8d4aa3fb6c2bdd29e4c1eb7cdff7c615a89d87c8a5fb6754c8a905a7d8e13c57',
    '0007_align_metric_sample_columns.sql' => '09fa05922c286e0d6b0f45e862cb1931d35f26da277ed6507844b5b355e9e5b0',
];

const LOCKED_DOWN_PG = [
    '0004_widen_announcement_level.down.sql' => '68c5051c1eefbd231b08c27759cf1495e5a2f52ca2aacd87a054e85085ce38bd',
    '0005_add_dict_item_ref.down.sql' => 'd88803f02460ac73592102afd4876d53bd59e40d85d89120b050195574c1adaa',
    '0006_suspend_plugin_override.down.sql' => '27a9a91059f2ea8e0ef6f698430c157bc22a77c6bea48e8123bc984b5765ac61',
    '0007_align_metric_sample_columns.down.sql' => 'ca4908698ca1804f8272eba5ca21b52040d391a49657b918684f77e42b8b86a8',
];

const LOCKED_DOWN_MYSQL = [
    '0004_widen_announcement_level.down.sql' => '440b4885e2ee9c9e992ed861d070bb768218dc7648d826fa3fcb7a7b790b2601',
    '0005_add_dict_item_ref.down.sql' => '54117f5faa8013e2260ed46b3450681519a39381905ba95c5ce356dfbe51af44',
    '0006_suspend_plugin_override.down.sql' => '606ff21db46d1f374002dba3c08f075fa164ad1d8d0c9de7d33a6484e379cc84',
    '0007_align_metric_sample_columns.down.sql' => '54498cf76882c2220223ab122c268feb71fcee0e72dc1356aa73ddc52815b534',
];

const SNOWFLAKE_TABLES = [
    'sand_system_login_log',
    'sand_system_audit_log',
    'sand_system_task_run',
    'sand_system_schedule_run',
    'sand_system_session',
];

/** @return array{id:string,title:string,required:bool,status:string,evidence:list<string>} */
function row(string $id, string $title, bool $required, string $status, array $evidence): array
{
    return [
        'id' => $id,
        'title' => $title,
        'required' => $required,
        'status' => $status,
        'evidence' => array_values($evidence),
    ];
}

/** @return list<string> */
function phpFiles(string $dir): array
{
    if (!is_dir($dir)) {
        return [];
    }
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }
    sort($files, SORT_STRING);

    return $files;
}

/** @return list<string> */
function sourceFiles(string $dir): array
{
    if (!is_dir($dir)) {
        return [];
    }
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file instanceof SplFileInfo && in_array($file->getExtension(), ['php', 'ts', 'tsx', 'js', 'jsx'], true)) {
            $files[] = $file->getPathname();
        }
    }
    sort($files, SORT_STRING);

    return $files;
}

function readText(string $path): string
{
    $text = file_get_contents($path);
    if ($text === false) {
        throw new RuntimeException('读取失败：' . $path);
    }

    return $text;
}

/** @return list<string> */
function staticHits(string $root): array
{
    $hits = [];
    foreach (phpFiles($root . '/server/src') as $file) {
        $code = readText($file);
        if (preg_match('/\bstatic\s+\$[A-Za-z_]/', $code) === 1) {
            $hits[] = substr($file, strlen($root) + 1);
        }
    }

    return $hits;
}

/** @return array{id:string,title:string,required:bool,status:string,evidence:list<string>} */
function checkResident(string $root): array
{
    $missing = [];
    foreach (['server/src/Http/Middleware/RuntimeGuardMiddleware.php', 'server/phpstan/ResidentStateRule.php'] as $path) {
        if (!is_file($root . '/' . $path)) {
            $missing[] = $path . ' 缺失';
        }
    }
    $middleware = is_file($root . '/server/config/middleware.php') ? readText($root . '/server/config/middleware.php') : '';
    if (!str_contains($middleware, 'RuntimeGuardMiddleware::class')) {
        $missing[] = 'server/config/middleware.php 未全局挂载 RuntimeGuardMiddleware';
    }
    $phpstan = is_file($root . '/server/phpstan.neon.dist') ? readText($root . '/server/phpstan.neon.dist') : '';
    if (!str_contains($phpstan, 'ResidentStateRule')) {
        $missing[] = 'phpstan.neon.dist 未启用 ResidentStateRule';
    }
    $hits = staticHits($root);
    foreach ($hits as $hit) {
        $missing[] = $hit . ' 含函数内 static 变量';
    }

    return row(
        'resident-state',
        '常驻内存无状态污染',
        true,
        $missing === [] ? 'pass' : 'fail',
        $missing === [] ? ['运行守卫、PHPStan 常驻态规则与函数内 static 扫描均通过'] : $missing,
    );
}

/** @return list<string> */
function migrationVersions(string $dir): array
{
    $versions = [];
    foreach (glob($dir . '/*.sql') ?: [] as $file) {
        $name = basename($file);
        if (str_ends_with($name, '.down.sql')) {
            continue;
        }
        if (preg_match('/^(\d{4})_/', $name, $match) === 1) {
            $versions[] = $match[1];
        }
    }
    sort($versions, SORT_STRING);

    return $versions;
}

/** @return list<string> */
function tableNames(string $file): array
{
    $sql = readText($file);
    preg_match_all('/\b(?:CREATE\s+(?:UNLOGGED\s+)?TABLE|ALTER\s+TABLE)\s+(?:IF\s+NOT\s+EXISTS\s+)?([a-z][a-z0-9_]*)/i', $sql, $matches);
    $names = array_values(array_unique($matches[1]));
    sort($names, SORT_STRING);

    return $names;
}

/** @return list<string> */
function hashMisses(string $dir, array $locked): array
{
    $misses = [];
    foreach ($locked as $name => $hash) {
        $path = $dir . '/' . $name;
        if (!is_file($path)) {
            $misses[] = $name . ' 缺失';
            continue;
        }
        $digest = hash_file('sha256', $path);
        if ($digest !== $hash) {
            $misses[] = $name . ' SHA-256 不符';
        }
    }

    return $misses;
}

/** @return array{id:string,title:string,required:bool,status:string,evidence:list<string>} */
function checkMigration(string $root): array
{
    $pg = $root . '/server/database/migrations';
    $mysql = $root . '/server/database/migrations/mysql';
    $problems = array_merge(hashMisses($pg, LOCKED_PG), hashMisses($mysql, LOCKED_MYSQL), hashMisses($pg, LOCKED_DOWN_PG), hashMisses($mysql, LOCKED_DOWN_MYSQL));
    $pgVersions = migrationVersions($pg);
    $myVersions = migrationVersions($mysql);
    if ($pgVersions !== $myVersions) {
        $problems[] = '双库迁移版本集合不一致：pg=' . implode(',', $pgVersions) . ' mysql=' . implode(',', $myVersions);
    }
    foreach (array_intersect($pgVersions, $myVersions) as $version) {
        $pgFile = glob($pg . '/' . $version . '_*.sql') ?: [];
        $myFile = glob($mysql . '/' . $version . '_*.sql') ?: [];
        $pgFile = array_values(array_filter($pgFile, static fn (string $x): bool => !str_ends_with($x, '.down.sql')));
        $myFile = array_values(array_filter($myFile, static fn (string $x): bool => !str_ends_with($x, '.down.sql')));
        if (count($pgFile) !== 1 || count($myFile) !== 1) {
            $problems[] = $version . ' 双库主迁移文件数量不是各一份';
            continue;
        }
        if (tableNames($pgFile[0]) !== tableNames($myFile[0])) {
            $problems[] = $version . ' 双库触达表集合不一致';
        }
        if ((int) $version >= 4) {
            foreach ([$pgFile[0], $myFile[0]] as $file) {
                $down = substr($file, 0, -4) . '.down.sql';
                if (!is_file($down)) {
                    $problems[] = basename($file) . ' 缺回退文件';
                }
            }
        }
    }

    return row(
        'migration-lock',
        '双库迁移一致性与 0001-0007 封存',
        true,
        $problems === [] ? 'pass' : 'fail',
        $problems === [] ? ['0001-0007 双库主迁移与 0004-0007 回退脚本 SHA-256 全部命中锁定值，版本、触达表与回退配对一致'] : $problems,
    );
}

function usesAutoIncrement(string $dir, string $table, string $kind, bool $initial): bool
{
    $state = $initial;
    $files = glob($dir . '/*.sql') ?: [];
    sort($files, SORT_STRING);
    foreach ($files as $file) {
        if (str_ends_with($file, '.down.sql')) {
            continue;
        }
        foreach (explode(';', readText($file)) as $statement) {
            if (preg_match('/\bALTER\s+TABLE\s+(?:IF\s+EXISTS\s+)?`?' . preg_quote($table, '/') . '`?\b/i', $statement) !== 1) {
                continue;
            }
            if (preg_match('/\bDROP\s+IDENTITY\b|\bDROP\s+AUTO_INCREMENT\b/i', $statement) === 1) {
                $state = false;
                continue;
            }
            if ($kind === 'pg' && preg_match('/\bADD\s+GENERATED\s+(?:ALWAYS|BY\s+DEFAULT)\s+AS\s+IDENTITY\b|\bADD\s+IDENTITY\b/i', $statement) === 1) {
                $state = true;
                continue;
            }
            $rewritesId = preg_match('/\bMODIFY\s+(?:COLUMN\s+)?`?id`?\s+bigint\b/i', $statement) === 1;
            if ($kind === 'mysql' && $rewritesId) {
                $state = preg_match('/\bAUTO_INCREMENT\b/i', $statement) === 1;
            }
        }
    }

    return $state;
}

/** @return array{id:string,title:string,required:bool,status:string,evidence:list<string>} */
function checkIds(string $root): array
{
    $problems = [];
    foreach (['server/src/Infra/Id/SnowflakeGenerator.php', 'server/src/Infra/Id/SnowflakeRuntime.php', 'server/config/idgen.php'] as $path) {
        if (!is_file($root . '/' . $path)) {
            $problems[] = $path . ' 缺失';
        }
    }
    foreach (['pg' => 'server/database/migrations/0001_baseline_1_0_0.sql', 'mysql' => 'server/database/migrations/mysql/0001_baseline_1_0_0.sql'] as $kind => $path) {
        $sql = is_file($root . '/' . $path) ? readText($root . '/' . $path) : '';
        foreach (SNOWFLAKE_TABLES as $table) {
            if (preg_match('/CREATE\s+(?:UNLOGGED\s+)?TABLE\s+' . $table . '\s*\((.*?)\n\)/is', $sql, $match) !== 1) {
                $problems[] = $kind . ' 未找到 ' . $table;
                continue;
            }
            $body = $match[1];
            $generated = str_contains($body, 'GENERATED BY DEFAULT AS IDENTITY') || str_contains($body, 'AUTO_INCREMENT');
            if (usesAutoIncrement(dirname($root . '/' . $path), $table, $kind, $generated)) {
                $problems[] = $kind . ' ' . $table . ' 仍使用数据库自增而非应用层雪花发号';
            }
        }
    }

    return row(
        'id-allocation',
        '雪花 ID 与自增表边界',
        true,
        $problems === [] ? 'pass' : 'fail',
        $problems === [] ? ['雪花发号器齐备，高增长表未使用数据库自增'] : $problems,
    );
}

/** @return array{id:string,title:string,required:bool,status:string,evidence:list<string>} */
function checkPlugins(string $root): array
{
    $problems = [];
    $file = $root . '/catalog.json';
    $decoded = json_decode(readText($file), true);
    if (!is_array($decoded) || ($decoded['schema'] ?? null) !== 1 || !is_array($decoded['plugins'] ?? null)) {
        $problems[] = 'catalog.json 顶层 schema/plugins 形状非法';
        $plugins = [];
    } else {
        $plugins = $decoded['plugins'];
    }
    $apps = [];
    foreach ($plugins as $index => $plugin) {
        if (!is_array($plugin)) {
            $problems[] = 'plugins[' . $index . '] 不是对象';
            continue;
        }
        foreach (['app', 'repository', 'title', 'author', 'versions'] as $key) {
            if (!array_key_exists($key, $plugin)) {
                $problems[] = 'plugins[' . $index . '] 缺 ' . $key;
            }
        }
        $app = $plugin['app'] ?? '';
        if (!is_string($app) || preg_match('/^[a-z0-9-]+$/', $app) !== 1) {
            $problems[] = 'plugins[' . $index . '].app 形状非法';
        } elseif (isset($apps[$app])) {
            $problems[] = '插件 ' . $app . ' 重复登记';
        } else {
            $apps[$app] = true;
        }
        foreach (($plugin['versions'] ?? []) as $at => $version) {
            if (!is_array($version)) {
                $problems[] = $app . ' versions[' . $at . '] 不是对象';
                continue;
            }
            foreach (['version', 'tag', 'asset', 'sha256'] as $key) {
                if (!is_string($version[$key] ?? null) || $version[$key] === '') {
                    $problems[] = $app . ' versions[' . $at . '] 缺 ' . $key;
                }
            }
            if (!is_string($version['sha256'] ?? null) || preg_match('/^[0-9a-f]{64}$/', (string) $version['sha256']) !== 1) {
                $problems[] = $app . ' versions[' . $at . '].sha256 非法';
            }
            $hasHost = is_string($version['host_min'] ?? null) && $version['host_min'] !== '';
            $apiMin = $version['kernel_api_min'] ?? null;
            $apiMax = $version['kernel_api_max'] ?? null;
            $hasRange = is_string($apiMin) && is_string($apiMax) && $apiMin !== '' && $apiMax !== '';
            if (!$hasHost && !$hasRange) {
                $problems[] = $app . ' versions[' . $at . '] 缺 host_min 或 kernel_api_min/kernel_api_max 兼容范围';
            }
            if (($apiMin !== null) !== ($apiMax !== null)) {
                $problems[] = $app . ' versions[' . $at . '] kernel_api_min 与 kernel_api_max 必须成对出现';
            }
            if (($apiMin !== null || $apiMax !== null) && !$hasRange) {
                $problems[] = $app . ' versions[' . $at . '] kernel_api_min/kernel_api_max 必须是非空字符串';
            }
            if ($hasRange) {
                $semver = '/^(0|[1-9]\\d*)\\.(0|[1-9]\\d*)\\.(0|[1-9]\\d*)$/';
                $minValid = preg_match($semver, (string) $apiMin) === 1;
                $maxValid = preg_match($semver, (string) $apiMax) === 1;
                if (!$minValid || !$maxValid) {
                    $problems[] = $app . ' versions[' . $at . '] kernel_api_min/kernel_api_max 不是语义化版本';
                } else {
                    $minMajor = explode('.', (string) $apiMin)[0];
                    $maxMajor = explode('.', (string) $apiMax)[0];
                    if (version_compare((string) $apiMin, (string) $apiMax, '>') || $minMajor !== $maxMajor) {
                        $problems[] = $app . ' versions[' . $at . '] kernel_api 区间非法：须 min ≤ max 且不跨主版本';
                    }
                }
            }
        }
    }
    $executor = is_file($root . '/server/src/Module/Package/PackageExecutor.php') ? readText($root . '/server/src/Module/Package/PackageExecutor.php') : '';
    foreach (['function install(', 'function upgrade(', 'function uninstall(', 'function recover('] as $needle) {
        if (!str_contains($executor, $needle)) {
            $problems[] = 'PackageExecutor 缺生命周期方法 ' . $needle;
        }
    }
    foreach (['signature_verified', 'sha256_verified', 'journal'] as $needle) {
        if (!str_contains($executor, $needle)) {
            $problems[] = 'PackageExecutor 缺生命周期契约证据 ' . $needle;
        }
    }

    return row(
        'plugin-contract',
        '插件清单与生命周期契约',
        true,
        $problems === [] ? 'pass' : 'fail',
        $problems === [] ? ['catalog.json 登记完整，安装/升级/卸载/中断恢复、摘要与签名验证链齐备'] : $problems,
    );
}

/** @return array{id:string,title:string,required:bool,status:string,evidence:list<string>} */
function checkLicense(string $root): array
{
    $problems = [];
    $license = is_file($root . '/LICENSE') ? readText($root . '/LICENSE') : '';
    if (!str_contains($license, 'MIT License') || !str_contains($license, 'saithink')) {
        $problems[] = '根 LICENSE 缺 MIT 或 saithink 双版权行';
    }
    if (!is_file($root . '/NOTICE')) {
        $problems[] = 'NOTICE 缺失';
    }
    $composer = json_decode(readText($root . '/server/composer.lock'), true);
    $allowed = ['MIT', 'Apache-2.0', 'BSD-2-Clause', 'BSD-3-Clause', 'ISC', 'LGPL-2.1-only', 'LGPL-3.0'];
    $copyleft = [];
    foreach (array_merge($composer['packages'] ?? [], $composer['packages-dev'] ?? []) as $package) {
        $licenses = $package['license'] ?? [];
        if ($licenses === []) {
            $problems[] = ($package['name'] ?? '未知包') . ' 未声明许可证';
            continue;
        }
        foreach ($licenses as $one) {
            if (!in_array($one, $allowed, true)) {
                $problems[] = ($package['name'] ?? '未知包') . ' 许可证未准入：' . $one;
            }
            if (str_starts_with($one, 'LGPL')) {
                $copyleft[] = ($package['name'] ?? '未知包') . '(' . $one . ')';
            }
        }
    }
    $evidence = $problems;
    if ($problems === []) {
        $evidence = ['根 MIT 许可证、NOTICE 与 composer.lock 许可证准入名单核验通过'];
        if ($copyleft !== []) {
            $evidence[] = 'LGPL 组件需随制品保留原始许可证文本：' . implode('、', array_unique($copyleft));
        }
    }

    return row('license-compliance', 'MIT 与第三方许可证合规', true, $problems === [] ? 'pass' : 'fail', $evidence);
}

/** @return list<string> */
function secretHits(string $root): array
{
    $dirs = ['server/src', 'server/app', 'server/config', 'web/src'];
    $files = [];
    foreach ($dirs as $dir) {
        foreach (sourceFiles($root . '/' . $dir) as $file) {
            $files[] = $file;
        }
    }
    foreach (['server/.env.example', 'web/.env.example'] as $example) {
        if (is_file($root . '/' . $example)) {
            $files[] = $root . '/' . $example;
        }
    }
    $hits = [];
    foreach (array_unique($files) as $file) {
        $rel = substr($file, strlen($root) + 1);
        if (str_contains($rel, '.test.') || str_contains($rel, '/__tests__/')) {
            continue;
        }
        $lines = explode("\n", readText($file));
        foreach ($lines as $at => $line) {
            if (preg_match('/(?:password|passwd|secret|token|api[_-]?key|private[_-]?key)[\'\"\]\s]*(?:=>|=|:)\s*([\'\"]?)([^\s\'\"#]*)\1/i', $line, $match) !== 1) {
                continue;
            }
            $value = strtolower(trim($match[2]));
            $weak = ['admin', 'password', '123456', '12345678', 'changeme', 'change-me', 'secret', 'test', 'xxxxxxxxxxxxx'];
            if (in_array($value, $weak, true) || preg_match('/^x{6,}$/', $value) === 1) {
                $hits[] = $rel . ':' . ($at + 1) . ' 命中默认口令/占位密钥';
            }
        }
    }

    return $hits;
}

/** @return array{id:string,title:string,required:bool,status:string,evidence:list<string>} */
function checkSecrets(string $root): array
{
    $hits = secretHits($root);
    $verifyHits = [];
    foreach (phpFiles($root . '/server/src') as $file) {
        $code = readText($file);
        if (preg_match('/CURLOPT_SSL_VERIFYPEER\s*=>\s*false|CURLOPT_SSL_VERIFYHOST\s*=>\s*0|[\'\"]verify[\'\"]\s*=>\s*false/', $code) === 1) {
            $verifyHits[] = substr($file, strlen($root) + 1) . ' 关闭 TLS 校验';
        }
    }
    $problems = array_merge($hits, $verifyHits);

    return row(
        'credential-scan',
        '无硬编码凭据与默认弱口令',
        true,
        $problems === [] ? 'pass' : 'fail',
        $problems === [] ? ['生产源码与配置未命中默认弱口令、占位密钥或关闭 TLS 校验'] : $problems,
    );
}

/** @return array{id:string,title:string,required:bool,status:string,evidence:list<string>} */
function checkIntegrity(string $root): array
{
    require_once $root . '/tools/check-test-integrity.php';
    $counts = testIntegrityCounts(testIntegrityScanTree($root));
    foreach (phpFiles($root . '/tests/release-gate') as $file) {
        $rel = substr($file, strlen($root) + 1);
        foreach (testIntegrityScanCode(readText($file), $rel) as $hit) {
            $key = $hit['key'];
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
    }
    $total = array_sum($counts);
    $grouped = [];
    foreach ($counts as $key => $count) {
        if ($count < 1) {
            continue;
        }
        $parts = explode('|', $key);
        $kind = $parts[1] ?? $key;
        $grouped[$kind] = ($grouped[$kind] ?? 0) + $count;
    }
    $evidence = [];
    foreach ($grouped as $kind => $count) {
        $evidence[] = $kind . '=' . $count;
    }

    return row(
        'test-honesty',
        '测试防造假：0 假替身与 0 静默跳过',
        true,
        $total === 0 ? 'pass' : 'fail',
        $total === 0 ? ['集成测试与发版安全套件未命中跳过或替身'] : $evidence,
    );
}

/** @param list<array{id:string,title:string,required:bool,status:string,evidence:list<string>}> $rows */
function renderMd(array $rows, bool $passed): string
{
    $lines = [
        '# 高标准成熟框架机器核验报告',
        '',
        '- 生成时间：' . gmdate('c'),
        '- 总结果：' . ($passed ? 'PASS' : 'FAIL'),
        '',
        '| 核验项 | 必过 | 结果 | 证据 |',
        '| --- | --- | --- | --- |',
    ];
    foreach ($rows as $row) {
        $evidence = implode('<br>', array_map(static fn (string $x): string => str_replace('|', '\\|', $x), $row['evidence']));
        $lines[] = '| ' . $row['title'] . ' | ' . ($row['required'] ? '是' : '否') . ' | ' . strtoupper($row['status']) . ' | ' . $evidence . ' |';
    }
    $lines[] = '';

    return implode("\n", $lines);
}

/** @param list<array{id:string,title:string,required:bool,status:string,evidence:list<string>}> $rows */
function writeReport(string $path, string $text): void
{
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('无法创建目录：' . $dir);
    }
    if (file_put_contents($path, $text) === false) {
        throw new RuntimeException('写入失败：' . $path);
    }
}

/** @return array{rows:list<array{id:string,title:string,required:bool,status:string,evidence:list<string>}>,passed:bool} */
function inspect(string $root): array
{
    $rows = [
        checkResident($root),
        checkMigration($root),
        checkIds($root),
        checkPlugins($root),
        checkLicense($root),
        checkSecrets($root),
        checkIntegrity($root),
    ];
    $passed = true;
    foreach ($rows as $row) {
        if ($row['required'] && $row['status'] === 'fail') {
            $passed = false;
        }
    }

    return ['rows' => $rows, 'passed' => $passed];
}

$root = dirname(__DIR__, 2);
$jsonPath = $root . '/docs/release/high-standard-report.json';
$mdPath = $root . '/docs/release/high-standard-report.md';
foreach ($argv as $at => $arg) {
    if (str_starts_with($arg, '--json=')) {
        $jsonPath = substr($arg, 7);
    }
    if (str_starts_with($arg, '--markdown=')) {
        $mdPath = substr($arg, 11);
    }
    if ($arg === '--help') {
        fwrite(STDOUT, "用法：php tools/release-gate/check-high-standard.php [--json=PATH] [--markdown=PATH]\n");
        exit(0);
    }
    unset($at);
}

$result = inspect($root);
$payload = [
    'generated_at' => gmdate('c'),
    'overall' => $result['passed'] ? 'pass' : 'fail',
    'checks' => $result['rows'],
];
writeReport($jsonPath, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
$markdown = renderMd($result['rows'], $result['passed']);
writeReport($mdPath, $markdown);
fwrite(STDOUT, $markdown);
exit($result['passed'] ? 0 : 2);
