#!/usr/bin/env php
<?php

declare(strict_types=1);

// S11 纯净度与发行制品检查器自测入口：php tests/purity/run.php
// 全部夹具都在临时目录合成；脚本结束时递归清理，不在仓库或系统临时目录留垃圾。

$repoRoot = dirname(__DIR__, 2);
$scratchRoot = sys_get_temp_dir() . '/sand-purity-tests-' . bin2hex(random_bytes(8));
mkdir($scratchRoot, 0700, true);

function purityTestWrite(string $file, string $content): void
{
    $dir = dirname($file);
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    file_put_contents($file, $content);
}

function purityTestCopyTree(string $from, string $to): void
{
    if (!is_dir($to)) {
        mkdir($to, 0700, true);
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );
    foreach ($iterator as $item) {
        if (!$item instanceof SplFileInfo) {
            continue;
        }
        $target = $to . '/' . substr($item->getPathname(), strlen($from) + 1);
        if ($item->isDir()) {
            if (!is_dir($target)) {
                mkdir($target, 0700, true);
            }
            continue;
        }
        purityTestWrite($target, (string) file_get_contents($item->getPathname()));
    }
}

function purityTestDeleteTree(string $path): void
{
    if (!file_exists($path)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $item) {
        if (!$item instanceof SplFileInfo) {
            continue;
        }
        $item->isDir() && !is_link($item->getPathname()) ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($path);
}

function purityTestCleanCore(string $root): void
{
    purityTestWrite($root . '/server/plugin/sandadmin/src/Module/System/SystemService.php', "<?php\n\ndeclare(strict_types=1);\n\nfinal class SystemService {}\n");
    purityTestWrite($root . '/server/plugin/sandadmin/config/route.php', "<?php\n\nreturn [];\n");
    purityTestWrite($root . '/server/config/app.php', "<?php\n\nreturn ['debug' => false];\n");
    purityTestWrite($root . '/server/.env.example', 'APP_DEBUG=false' . "\n" . 'DB_PASSWORD=change-me' . "\n");
    purityTestWrite($root . '/admin-web/src/router/index.ts', "export const routes = [{ path: '/', name: 'home' }];\n");
    purityTestWrite(
        $root . '/admin-web/src/routes/modules/plugin.tsx',
        "import { PluginHostPage } from '@/pages/plugin/PluginHostPage';\nexport const routes = [{ path: '/plugin/:pluginCode/*', element: PluginHostPage }];\n",
    );
    purityTestWrite($root . '/server/plugin/sandadmin/database/migrations/0001_baseline_1_0_0.sql', "CREATE TABLE sand_system_user (id bigint PRIMARY KEY);\n");
    purityTestWrite($root . '/server/plugin/sandadmin/database/migrations/mysql/0001_baseline_1_0_0.sql', "CREATE TABLE sand_system_user (id bigint PRIMARY KEY);\n");
    purityTestWrite(
        $root . '/server/plugin/sandadmin/database/migrations/schema-contract.json',
        json_encode(purityTestContractDocument(['table:public.sand_system_user']), JSON_UNESCAPED_SLASHES) . "\n",
    );
    purityTestWrite(
        $root . '/server/plugin/sandadmin/database/migrations/mysql/schema-contract.json',
        json_encode(purityTestContractDocument(['table:mysql.sand_system_user']), JSON_UNESCAPED_SLASHES) . "\n",
    );
    purityTestWrite($root . '/server/composer.json', "{\"require\":{}}\n");
    purityTestWrite($root . '/server/composer.lock', "{\"packages\":[],\"packages-dev\":[]}\n");
}

function purityTestCleanArtifact(string $root): void
{
    purityTestWrite($root . '/server/start.php', "<?php\n\nrequire __DIR__ . '/vendor/autoload.php';\n");
    purityTestWrite($root . '/server/webman', "#!/usr/bin/env php\n<?php\n");
    purityTestWrite($root . '/server/vendor/autoload.php', "<?php\n\nreturn true;\n");
    purityTestWrite($root . '/server/config/app.php', "<?php\n\nreturn ['debug' => false];\n");
    purityTestWrite($root . '/server/plugin/sandadmin/src/Kernel.php', "<?php\n\nfinal class Kernel {}\n");
    purityTestWrite($root . '/server/plugin/sandadmin/config/app.php', "<?php\n\nreturn [];\n");
    purityTestWrite($root . '/server/public/index.html', "<!doctype html><html><body>sandadmin</body></html>\n");
    purityTestWrite(
        $root . '/server/plugin/sandadmin/src/Bootstrap/ProductionDebugGuard.php',
        "<?php\n\ngetenv('SAND_DEV_LOGIN');\ngetenv('SAND_MCP_DEV_TOKEN');\n",
    );
    purityTestWrite($root . '/server/vendor/phpstan/phpdoc-parser/Parser.php', "<?php\n");
    purityTestWrite($root . '/server/vendor/composer/installed.json', "{\"packages\":[],\"dev\":false,\"dev-package-names\":[]}\n");
    purityTestWrite($root . '/server/composer.json', "{\"require\":{\"php\":\">=8.4\"}}\n");
    purityTestWrite($root . '/server/composer.lock', "{\"packages\":[],\"packages-dev\":[]}\n");
}

/** @return array{code:int,output:string,json:?array<string,mixed>} */
function purityTestRun(string $script, array $args): array
{
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script);
    foreach ($args as $arg) {
        $command .= ' ' . escapeshellarg($arg);
    }
    $command .= ' 2>&1';
    $lines = [];
    $code = 1;
    exec($command, $lines, $code);
    $output = implode("\n", $lines);
    $decoded = json_decode(trim($output), true);
    return ['code' => $code, 'output' => $output, 'json' => is_array($decoded) ? $decoded : null];
}

function purityTestMakeManifest(string $repoRoot, string $artifact, string $out): void
{
    $result = purityTestRun($repoRoot . '/tools/build-release-manifest.php', [
        '--src=' . $artifact,
        '--out=' . $out,
        '--package=purity-test',
    ]);
    if ($result['code'] !== 0 || !is_file($out) || filesize($out) === 0) {
        throw new RuntimeException('权威发行清单夹具生成失败：' . $result['output']);
    }
}



/** @param list<string> $objects @return array<string,mixed> */
function purityTestContractDocument(array $objects): array
{
    return [
        'namespaces' => [
            'host' => [
                'managed_objects' => $objects,
                'versions' => [
                    '0001' => [
                        'complete' => true,
                        'objects' => array_fill_keys($objects, []),
                    ],
                ],
            ],
        ],
    ];
}

/** @return array{tables:list<string>,evidence:string,migration_files:int,migration_sha256:array<string,string>} */
function purityTestSchemaEvidence(string $root, string $driver, array $tables): array
{
    $base = $root . '/server/plugin/sandadmin/database/migrations';
    $dir = $driver === 'mysql' ? $base . '/mysql' : $base;
    $hashes = [];
    foreach (glob($dir . '/[0-9][0-9][0-9][0-9]_*.sql') ?: [] as $file) {
        $baseName = basename($file);
        if (str_ends_with($baseName, '.down.sql')) {
            continue;
        }
        $hashes[substr($baseName, 0, 4)] = hash_file('sha256', $file);
    }
    ksort($hashes, SORT_STRING);
    return [
        'tables' => $tables,
        'evidence' => 'actual-empty-install-migration-probe',
        'migration_files' => count($hashes),
        'migration_sha256' => $hashes,
    ];
}

/** @param list<string> $codes */
function purityTestHasCodes(?array $report, array $codes): bool
{
    if (!is_array($report)) {
        return false;
    }
    $seen = [];
    foreach (($report['violations'] ?? []) as $violation) {
        if (is_array($violation) && is_string($violation['code'] ?? null)) {
            $seen[$violation['code']] = true;
        }
    }
    foreach ($codes as $code) {
        if (!isset($seen[$code])) {
            return false;
        }
    }
    return true;
}

$failures = [];
$passed = 0;

/**
 * @param callable(array<string,mixed>):bool $extraAssert
 */
function purityTestCase(
    string $name,
    callable $prepare,
    string $script,
    array $args,
    int $expectCode,
    bool $expectPassed,
    array $expectViolationCodes,
    callable|null $extraAssert,
    array &$failures,
    int &$passed,
): void {
    $base = $GLOBALS['scratchRoot'] . '/case-' . substr(md5($name), 0, 12);
    mkdir($base, 0700, true);
    $target = $prepare($base);
    if (!is_string($target)) {
        $target = $base;
    }
    $cliArgs = [];
    foreach ($args as $arg) {
        $cliArgs[] = str_replace('{target}', $target, $arg);
    }
    $result = purityTestRun($script, $cliArgs);
    $ok = $result['code'] === $expectCode
        && is_array($result['json'])
        && ($result['json']['passed'] ?? null) === $expectPassed
        && purityTestHasCodes($result['json'], $expectViolationCodes);
    if ($ok && $extraAssert !== null) {
        $ok = $extraAssert($result);
    }
    if ($ok) {
        echo "PASS {$name}\n";
        $passed++;
        return;
    }
    echo "FAIL {$name}\n";
    echo '  exit=' . $result['code'] . ' expect=' . $expectCode . "\n";
    if (!is_array($result['json'])) {
        echo '  输出不是合法 JSON：' . substr($result['output'], 0, 500) . "\n";
    } else {
        echo '  passed=' . var_export($result['json']['passed'] ?? null, true)
            . ' codes=' . implode(',', array_keys($result['json']['summary']['by_code'] ?? [])) . "\n";
    }
    $failures[] = $name;
}

try {
    $cleanCore = $scratchRoot . '/clean-core';
    purityTestCleanCore($cleanCore);
    $cleanArtifact = $scratchRoot . '/clean-artifact';
    purityTestCleanArtifact($cleanArtifact);

    $coreScript = $repoRoot . '/tools/check-core-purity.php';
    $releaseScript = $repoRoot . '/tools/check-release-artifact.php';

    purityTestCase(
        'strict 缺双库空安装证据被拦截',
        static function () use ($cleanCore): string {
            return $cleanCore;
        },
        $coreScript,
        ['--root={target}', '--mode=strict', '--json'],
        1,
        false,
        ['DB_SCHEMA_DUMP_MISSING'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '合法生产发行包携带权威清单通过',
        static function (string $base) use ($cleanArtifact, $scratchRoot, $repoRoot): string {
            purityTestCopyTree($cleanArtifact, $base . '/artifact');
            purityTestMakeManifest($repoRoot, $base . '/artifact', $scratchRoot . '/authoritative-release-manifest.json');
            return $base . '/artifact';
        },
        $releaseScript,
        ['--artifact={target}', '--json', '--release-manifest=' . $scratchRoot . '/authoritative-release-manifest.json'],
        0,
        true,
        [],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '权威发行清单 sha256 漂移被拦截',
        static function (string $base) use ($cleanArtifact, $scratchRoot, $repoRoot): string {
            purityTestCopyTree($cleanArtifact, $base . '/artifact');
            purityTestMakeManifest($repoRoot, $base . '/artifact', $scratchRoot . '/hash-release-manifest.json');
            purityTestWrite($base . '/artifact/server/config/app.php', "<?php\n\nreturn ['debug' => true];\n");
            return $base . '/artifact';
        },
        $releaseScript,
        ['--artifact={target}', '--json', '--release-manifest=' . $scratchRoot . '/hash-release-manifest.json'],
        1,
        false,
        ['RELEASE_MANIFEST_HASH_MISMATCH'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '权威发行清单未登记新增文件被拦截',
        static function (string $base) use ($cleanArtifact, $scratchRoot, $repoRoot): string {
            purityTestCopyTree($cleanArtifact, $base . '/artifact');
            purityTestMakeManifest($repoRoot, $base . '/artifact', $scratchRoot . '/unlisted-release-manifest.json');
            purityTestWrite($base . '/artifact/server/plugin/sandadmin/src/Extra.php', "<?php\n");
            return $base . '/artifact';
        },
        $releaseScript,
        ['--artifact={target}', '--json', '--release-manifest=' . $scratchRoot . '/unlisted-release-manifest.json'],
        1,
        false,
        ['RELEASE_MANIFEST_UNLISTED_FILE'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '权威发行清单缺开发 CRUD MCP 校验声明被拦截',
        static function (string $base) use ($cleanArtifact, $scratchRoot, $repoRoot): string {
            purityTestCopyTree($cleanArtifact, $base . '/artifact');
            $manifestFile = $scratchRoot . '/no-dev-check-release-manifest.json';
            purityTestMakeManifest($repoRoot, $base . '/artifact', $manifestFile);
            $manifest = json_decode((string) file_get_contents($manifestFile), true);
            unset($manifest['dev_crud_mcp_zero']);
            purityTestWrite($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
            return $base . '/artifact';
        },
        $releaseScript,
        ['--artifact={target}', '--json', '--release-manifest=' . $scratchRoot . '/no-dev-check-release-manifest.json'],
        1,
        false,
        ['RELEASE_MANIFEST_INVALID'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        'composer.json 只读 require-dev 声明不误判发行载荷',
        static function (string $base) use ($cleanArtifact): string {
            purityTestCopyTree($cleanArtifact, $base . '/artifact');
            purityTestWrite($base . '/artifact/server/composer.json', "{\"require\":{},\"require-dev\":{\"phpunit/phpunit\":\"^11.0\"}}\n");
            purityTestWrite($base . '/artifact/server/composer.lock', "{\"packages\":[],\"packages-dev\":[{\"name\":\"phpunit/phpunit\"}]}\n");
            purityTestWrite($base . '/artifact/server/vendor/composer/installed.json', "{\"packages\":[],\"dev\":false,\"dev-package-names\":[\"phpunit/phpunit\"]}\n");
            return $base . '/artifact';
        },
        $releaseScript,
        ['--artifact={target}', '--json'],
        0,
        true,
        [],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '真实 tar.gz 合规发行包端到端通过',
        static function (string $base) use ($cleanArtifact): string {
            mkdir($base . '/payload', 0700, true);
            purityTestCopyTree($cleanArtifact, $base . '/payload/package');
            $archive = $base . '/artifact.tar.gz';
            exec('tar -czf ' . escapeshellarg($archive) . ' -C ' . escapeshellarg($base . '/payload') . ' package 2>/dev/null', $lines, $code);
            if ($code !== 0 || !is_file($archive)) {
                throw new RuntimeException('测试 tar.gz 构造失败');
            }
            return $archive;
        },
        $releaseScript,
        ['--artifact={target}', '--json'],
        0,
        true,
        [],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '契约设计文档提到 mcp:dev 不误判执行载荷',
        static function (string $base) use ($cleanArtifact): string {
            purityTestCopyTree($cleanArtifact, $base . '/artifact');
            purityTestWrite($base . '/artifact/contract/api-conventions.md', 'mcp:dev 是开发 scope 说明' . "\n");
            purityTestWrite($base . '/artifact/server/plugin/sandadmin/contract/kernel-api-surface.json', '{"dev_crud_mcp_contract":{}}' . "\n");
            return $base . '/artifact';
        },
        $releaseScript,
        ['--artifact={target}', '--json'],
        0,
        true,
        [],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '未知扩展名文件不再静默跳过',
        static function (string $base) use ($cleanCore): string {
            purityTestCopyTree($cleanCore, $base . '/root');
            purityTestWrite($base . '/root/server/plugin/sandadmin/src/Module/System/payload.dat', "binary\n");
            return $base . '/root';
        },
        $coreScript,
        ['--root={target}', '--mode=strict', '--json'],
        1,
        false,
        ['CORE_UNREGISTERED_FILE_TYPE'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '未登记脚本文件不再静默跳过',
        static function (string $base) use ($cleanCore): string {
            purityTestCopyTree($cleanCore, $base . '/root');
            purityTestWrite($base . '/root/server/plugin/sandadmin/src/Module/System/helper.sh', "#!/bin/sh\necho helper\n");
            return $base . '/root';
        },
        $coreScript,
        ['--root={target}', '--mode=strict', '--json'],
        1,
        false,
        ['CORE_UNREGISTERED_FILE_TYPE'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        'SandAI 文件残留被 strict 拦截',
        static function (string $base) use ($cleanCore): string {
            purityTestCopyTree($cleanCore, $base . '/root');
            purityTestWrite(
                $base . '/root/server/plugin/sandadmin/src/Domain/Ai/ProviderService.php',
                "<?php\n\nuse plugin\\sandadmin\\src\\Domain\\Ai\\Provider;\n",
            );
            return $base . '/root';
        },
        $coreScript,
        ['--root={target}', '--mode=strict', '--json'],
        1,
        false,
        ['AI_PATH_RESIDUE', 'AI_NAMESPACE_RESIDUE'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '回归测试里的历史 AI 标识不误判业务残留',
        static function (string $base) use ($cleanCore): string {
            purityTestCopyTree($cleanCore, $base . '/root');
            purityTestWrite(
                $base . '/root/server/plugin/sandadmin/tests/Unit/Module/Menu/MenuServiceTest.php',
                "<?php\n\nself::assertStringStartsNotWith('ai:', \$code);\nself::assertNull(\$this->find(\$items, 'ai'));\n",
            );
            purityTestWrite(
                $base . '/root/admin-web/src/routes/index.test.tsx',
                "expect(patterns.some((path) => path === '/ai/workbench')).toBe(false);\n",
            );
            return $base . '/root';
        },
        $coreScript,
        ['--root={target}', '--mode=strict', '--json'],
        1,
        false,
        ['DB_SCHEMA_DUMP_MISSING'],
        static function (array $result): bool {
            $codes = array_keys($result['json']['summary']['by_code'] ?? []);
            foreach ($codes as $code) {
                if (str_starts_with((string) $code, 'AI_')) {
                    return false;
                }
            }
            return true;
        },
        $failures,
        $passed,
    );

    purityTestCase(
        '插件目录 gitignore 按登记文本识别',
        static function (string $base) use ($cleanCore): string {
            purityTestCopyTree($cleanCore, $base . '/root');
            purityTestWrite($base . '/root/admin-web/src/plugins/.gitignore', ".managed-manifest.json\n");
            return $base . '/root';
        },
        $coreScript,
        ['--root={target}', '--mode=strict', '--json'],
        1,
        false,
        ['DB_SCHEMA_DUMP_MISSING'],
        static function (array $result): bool {
            $codes = array_keys($result['json']['summary']['by_code'] ?? []);
            return !in_array('CORE_UNREGISTERED_FILE_TYPE', $codes, true);
        },
        $failures,
        $passed,
    );

    purityTestCase(
        'D01 冻结号段复用被拦截',
        static function (string $base) use ($cleanCore): string {
            purityTestCopyTree($cleanCore, $base . '/root');
            $sql = "CREATE TABLE sand_system_host_extra (id bigint PRIMARY KEY);\n";
            purityTestWrite($base . '/root/server/plugin/sandadmin/database/migrations/0015_create_host_table.sql', $sql);
            purityTestWrite($base . '/root/server/plugin/sandadmin/database/migrations/mysql/0015_create_host_table.sql', $sql);
            return $base . '/root';
        },
        $coreScript,
        ['--root={target}', '--mode=strict', '--json'],
        1,
        false,
        ['DB_FROZEN_RANGE_REUSED'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '未发包组件塞入 vendor 被拦截',
        static function (string $base) use ($cleanCore): string {
            purityTestCopyTree($cleanCore, $base . '/root');
            purityTestWrite($base . '/root/server/vendor/acme/unpublished/Class.php', "<?php\n");
            return $base . '/root';
        },
        $coreScript,
        ['--root={target}', '--mode=strict', '--json'],
        1,
        false,
        ['VENDOR_UNPUBLISHED_COMPONENT'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '前端 AI 菜单残留被拦截',
        static function (string $base) use ($cleanCore): string {
            purityTestCopyTree($cleanCore, $base . '/root');
            purityTestWrite(
                $base . '/root/admin-web/src/router/index.ts',
                "export const routes = [{ path: '/ai/assistant', name: 'ai', menu: 'ai' }];\n",
            );
            return $base . '/root';
        },
        $coreScript,
        ['--root={target}', '--mode=strict', '--json'],
        1,
        false,
        ['AI_ROUTE_RESIDUE', 'AI_MENU_RESIDUE'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '.env.example 高熵密钥被拦截',
        static function (string $base) use ($cleanArtifact): string {
            purityTestCopyTree($cleanArtifact, $base . '/artifact');
            purityTestWrite($base . '/artifact/server/.env.example', 'DB_PASSWORD=9f27cdef15ab48c990aa77d218aa3311' . "\n");
            return $base . '/artifact';
        },
        $releaseScript,
        ['--artifact={target}', '--json'],
        1,
        false,
        ['RELEASE_SECRET_VALUE_RESIDUE'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '发行包残留 Infra/Mcp/Dev 被拦截',
        static function (string $base) use ($cleanArtifact): string {
            purityTestCopyTree($cleanArtifact, $base . '/artifact');
            purityTestWrite(
                $base . '/artifact/server/plugin/sandadmin/src/Infra/Mcp/Dev/DevCatalog.php',
                "<?php\n\nfinal class DevCatalog {}\n",
            );
            return $base . '/artifact';
        },
        $releaseScript,
        ['--artifact={target}', '--json'],
        1,
        false,
        ['RELEASE_DEV_MCP_PATH_RESIDUE'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '发行包残留 .env 密钥被拦截',
        static function (string $base) use ($cleanArtifact): string {
            purityTestCopyTree($cleanArtifact, $base . '/artifact');
            purityTestWrite($base . '/artifact/server/.env', "APP_DEBUG=true\nDB_PASSWORD=super-secret\n");
            return $base . '/artifact';
        },
        $releaseScript,
        ['--artifact={target}', '--json'],
        1,
        false,
        ['RELEASE_ENV_SECRET_RESIDUE', 'RELEASE_APP_DEBUG_ENABLED', 'RELEASE_SECRET_VALUE_RESIDUE'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '剔除清单交叉比对能报残留',
        static function (string $base) use ($cleanArtifact, $scratchRoot): string {
            purityTestCopyTree($cleanArtifact, $base . '/artifact');
            purityTestWrite($base . '/artifact/server/plugin/sandadmin/src/Infra/Mcp/Dev/DevCatalog.php', "<?php\n");
            purityTestWrite($scratchRoot . '/strip-manifest.txt', "rm server/plugin/sandadmin/src/Infra/Mcp/Dev\n");
            return $base . '/artifact';
        },
        $releaseScript,
        ['--artifact={target}', '--json', '--strip-manifest=' . $scratchRoot . '/strip-manifest.txt'],
        1,
        false,
        ['RELEASE_STRIP_MANIFEST_RESIDUE'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        'D01 冻结迁移内容复写被拦截',
        static function (string $base) use ($cleanCore): string {
            purityTestCopyTree($cleanCore, $base . '/root');
            $sql = "CREATE TABLE sand_ai_usage (id bigint PRIMARY KEY);\n";
            purityTestWrite($base . '/root/server/plugin/sandadmin/database/migrations/0015_create_ai_usage.sql', $sql);
            purityTestWrite($base . '/root/server/plugin/sandadmin/database/migrations/mysql/0015_create_ai_usage.sql', $sql);
            foreach (['', 'mysql/'] as $dialectDir) {
                $contract = [
                    'namespaces' => [
                        'host' => [
                            'managed_objects' => ['table:public.sand_system_user'],
                            'files' => [
                                '0015' => [
                                    'up' => ['name' => '0015_create_ai_usage.sql', 'sha256' => hash('sha256', $sql)],
                                    'down' => ['name' => '0015_create_ai_usage.down.sql', 'sha256' => str_repeat('0', 64)],
                                ],
                            ],
                        ],
                    ],
                ];
                purityTestWrite(
                    $base . '/root/server/plugin/sandadmin/database/migrations/' . $dialectDir . 'schema-contract.json',
                    json_encode($contract, JSON_UNESCAPED_SLASHES) . "\n",
                );
            }
            return $base . '/root';
        },
        $coreScript,
        ['--root={target}', '--mode=strict', '--json'],
        1,
        false,
        ['DB_FROZEN_MIGRATION_REWRITTEN'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '前端硬编码插件死链被拦截',
        static function (string $base) use ($cleanCore): string {
            purityTestCopyTree($cleanCore, $base . '/root');
            purityTestWrite(
                $base . '/root/admin-web/src/router/index.ts',
                "export const routes = [{ path: '/plugin/sand-ai/dashboard', name: 'sand-ai' }, { path: '/plugin/sand-ai?from=menu', name: 'sand-ai-home' }];\n",
            );
            return $base . '/root';
        },
        $coreScript,
        ['--root={target}', '--mode=strict', '--json'],
        1,
        false,
        ['FRONTEND_PLUGIN_DEADLINK'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        'output 临时截图垃圾被拦截',
        static function (string $base) use ($cleanCore): string {
            purityTestCopyTree($cleanCore, $base . '/root');
            purityTestWrite($base . '/root/output/screenshot.png', "png\n");
            return $base . '/root';
        },
        $coreScript,
        ['--root={target}', '--mode=strict', '--json'],
        1,
        false,
        ['GENERATED_OUTPUT_RESIDUE', 'TEMP_SCREENSHOT_COMMITTED'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '插件表混入宿主迁移被拦截',
        static function (string $base) use ($cleanCore): string {
            purityTestCopyTree($cleanCore, $base . '/root');
            $sql = "CREATE TABLE sand_oa_asset (id bigint PRIMARY KEY);\n";
            purityTestWrite($base . '/root/server/plugin/sandadmin/database/migrations/0041_create_oa_asset.sql', $sql);
            purityTestWrite($base . '/root/server/plugin/sandadmin/database/migrations/mysql/0041_create_oa_asset.sql', $sql);
            return $base . '/root';
        },
        $coreScript,
        ['--root={target}', '--mode=strict', '--json'],
        1,
        false,
        ['DB_UNREGISTERED_PLUGIN_TABLE'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '历史 AI 表 drop 后不按 managed_objects 全集误拦',
        static function (string $base) use ($cleanCore): string {
            purityTestCopyTree($cleanCore, $base . '/root');
            foreach (['' => 'public', 'mysql/' => 'mysql'] as $dialectDir => $schema) {
                $contract = purityTestContractDocument(["table:{$schema}.sand_system_user"]);
                $contract['namespaces']['host']['managed_objects'][] = "table:{$schema}.sand_ai_usage";
                purityTestWrite(
                    $base . '/root/server/plugin/sandadmin/database/migrations/' . $dialectDir . 'schema-contract.json',
                    json_encode($contract, JSON_UNESCAPED_SLASHES) . "\n",
                );
            }
            return $base . '/root';
        },
        $coreScript,
        ['--root={target}', '--mode=strict', '--json'],
        1,
        false,
        ['DB_SCHEMA_DUMP_MISSING'],
        static fn (array $result): bool => !purityTestHasCodes($result['json'] ?? null, ['DB_AI_TABLE_IN_SCHEMA']),
        $failures,
        $passed,
    );

    purityTestCase(
        '双库核心表清单不一致被拦截',
        static function (string $base) use ($cleanCore): string {
            purityTestCopyTree($cleanCore, $base . '/root');
            purityTestWrite(
                $base . '/root/server/plugin/sandadmin/database/migrations/mysql/schema-contract.json',
                json_encode(purityTestContractDocument(['table:mysql.sand_system_user', 'table:mysql.sand_system_extra']), JSON_UNESCAPED_SLASHES) . "\n",
            );
            return $base . '/root';
        },
        $coreScript,
        ['--root={target}', '--mode=strict', '--json'],
        1,
        false,
        ['DB_CORE_TABLE_MISMATCH'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '手写表名数组不能冒充真实空安装证据',
        static function (string $base) use ($cleanCore, $scratchRoot): string {
            purityTestWrite($scratchRoot . '/handwritten-schema-dump.json', json_encode(['pgsql' => ['sand_system_user'], 'mysql' => ['sand_system_user']], JSON_UNESCAPED_SLASHES) . "\n");
            return $cleanCore;
        },
        $coreScript,
        ['--root={target}', '--mode=strict', '--json', '--schema-dump=' . $scratchRoot . '/handwritten-schema-dump.json'],
        1,
        false,
        ['DB_SCHEMA_DUMP_EVIDENCE_INVALID'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '空安装 schema dump 与契约不一致被拦截',
        static function (string $base) use ($cleanCore, $scratchRoot): string {
            purityTestWrite($scratchRoot . '/bad-schema-dump.json', json_encode([
                'pgsql' => purityTestSchemaEvidence($cleanCore, 'pgsql', ['sand_system_wrong']),
                'mysql' => purityTestSchemaEvidence($cleanCore, 'mysql', ['sand_system_user']),
            ], JSON_UNESCAPED_SLASHES) . "\n");
            return $cleanCore;
        },
        $coreScript,
        ['--root={target}', '--mode=strict', '--json', '--schema-dump=' . $scratchRoot . '/bad-schema-dump.json'],
        1,
        false,
        ['DB_EMPTY_INSTALL_TABLE_MISMATCH'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '发行包测试夹具残留被拦截',
        static function (string $base) use ($cleanArtifact): string {
            purityTestCopyTree($cleanArtifact, $base . '/artifact');
            purityTestWrite($base . '/artifact/server/plugin/sandadmin/tests/Unit/FooTest.php', "<?php\n");
            return $base . '/artifact';
        },
        $releaseScript,
        ['--artifact={target}', '--json'],
        1,
        false,
        ['RELEASE_TEST_FIXTURE_RESIDUE'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '发行包实际安装 composer 开发依赖被拦截',
        static function (string $base) use ($cleanArtifact): string {
            purityTestCopyTree($cleanArtifact, $base . '/artifact');
            purityTestWrite($base . '/artifact/server/composer.json', "{\"require\":{},\"require-dev\":{\"phpunit/phpunit\":\"^11.0\"}}\n");
            purityTestWrite($base . '/artifact/server/vendor/composer/installed.json', "{\"packages\":[{\"name\":\"phpunit/phpunit\"}],\"dev\":true,\"dev-package-names\":[\"phpunit/phpunit\"]}\n");
            purityTestWrite($base . '/artifact/server/vendor/phpunit/phpunit/PHPUnit.php', "<?php\n");
            return $base . '/artifact';
        },
        $releaseScript,
        ['--artifact={target}', '--json'],
        1,
        false,
        ['RELEASE_DEV_COMPOSER_DEPENDENCY'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '发行包 Webman 目录缺口被拦截',
        static function (string $base) use ($cleanArtifact): string {
            purityTestCopyTree($cleanArtifact, $base . '/artifact');
            purityTestDeleteTree($base . '/artifact/server/plugin/sandadmin/src');
            return $base . '/artifact';
        },
        $releaseScript,
        ['--artifact={target}', '--json'],
        1,
        false,
        ['RELEASE_LAYOUT_MISSING'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '发行包越界软链接被拦截',
        static function (string $base) use ($cleanArtifact): string {
            purityTestCopyTree($cleanArtifact, $base . '/artifact');
            mkdir($base . '/artifact-evil/server', 0700, true);
            symlink($base . '/artifact-evil', $base . '/artifact/server/escape-link');
            return $base . '/artifact';
        },
        $releaseScript,
        ['--artifact={target}', '--json'],
        1,
        false,
        ['RELEASE_SYMLINK_ESCAPE'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '顶层软链接不能绕过制品边界',
        static function (string $base): string {
            mkdir($base . '/wrapper', 0700, true);
            mkdir($base . '/outside/server/plugin/sandadmin/src', 0700, true);
            symlink($base . '/outside', $base . '/wrapper/package');
            return $base . '/wrapper';
        },
        $releaseScript,
        ['--artifact={target}', '--json'],
        1,
        false,
        ['RELEASE_SYMLINK_ESCAPE'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '只有 webman 没有 start.php 被拦截',
        static function (string $base) use ($cleanArtifact): string {
            purityTestCopyTree($cleanArtifact, $base . '/artifact');
            unlink($base . '/artifact/server/start.php');
            return $base . '/artifact';
        },
        $releaseScript,
        ['--artifact={target}', '--json'],
        1,
        false,
        ['RELEASE_START_ENTRY_MISSING'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        'release manifest 必需缺失与禁止残留被拦截',
        static function (string $base) use ($cleanArtifact, $scratchRoot): string {
            purityTestCopyTree($cleanArtifact, $base . '/artifact');
            purityTestWrite($base . '/artifact/server/plugin/sandadmin/tests/Unit/FooTest.php', "<?php\n");
            purityTestWrite(
                $scratchRoot . '/release-manifest.json',
                json_encode([
                    'required' => ['server/bin/missing.php'],
                    'forbidden' => ['server/plugin/sandadmin/tests/**'],
                ], JSON_UNESCAPED_SLASHES) . "\n",
            );
            return $base . '/artifact';
        },
        $releaseScript,
        ['--artifact={target}', '--json', '--release-manifest=' . $scratchRoot . '/release-manifest.json'],
        1,
        false,
        ['RELEASE_MANIFEST_REQUIRED_MISSING', 'RELEASE_MANIFEST_FORBIDDEN_RESIDUE'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '发行包超扫描上限文件 fail-closed',
        static function (string $base) use ($cleanArtifact): string {
            purityTestCopyTree($cleanArtifact, $base . '/artifact');
            $oversize = fopen($base . '/artifact/server/public/oversize.bin', 'wb');
            if ($oversize === false || ftruncate($oversize, 64_000_001) === false) {
                throw new RuntimeException('超大文件夹具构造失败');
            }
            fclose($oversize);
            return $base . '/artifact';
        },
        $releaseScript,
        ['--artifact={target}', '--json'],
        1,
        false,
        ['RELEASE_FILE_SCAN_LIMIT_EXCEEDED'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        'installed.json 损坏 fail-closed',
        static function (string $base) use ($cleanArtifact): string {
            purityTestCopyTree($cleanArtifact, $base . '/artifact');
            purityTestWrite($base . '/artifact/server/vendor/composer/installed.json', "{bad json
");
            return $base . '/artifact';
        },
        $releaseScript,
        ['--artifact={target}', '--json'],
        1,
        false,
        ['RELEASE_INSTALLED_MANIFEST_INVALID'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        'strip manifest 损坏 fail-closed',
        static function (string $base) use ($cleanArtifact, $scratchRoot): string {
            purityTestCopyTree($cleanArtifact, $base . '/artifact');
            purityTestWrite($scratchRoot . '/bad-strip-manifest.txt', "not-a-directive server/x
");
            return $base . '/artifact';
        },
        $releaseScript,
        ['--artifact={target}', '--json', '--strip-manifest=' . $scratchRoot . '/bad-strip-manifest.txt'],
        1,
        false,
        ['RELEASE_STRIP_MANIFEST_INVALID'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        '发行清单缺结构 fail-closed',
        static function (string $base) use ($cleanArtifact, $scratchRoot): string {
            purityTestCopyTree($cleanArtifact, $base . '/artifact');
            purityTestWrite($scratchRoot . '/empty-release-manifest.json', "{}
");
            return $base . '/artifact';
        },
        $releaseScript,
        ['--artifact={target}', '--json', '--release-manifest=' . $scratchRoot . '/empty-release-manifest.json'],
        1,
        false,
        ['RELEASE_MANIFEST_INVALID'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        'schema-contract 清单结构缺失 fail-closed',
        static function (string $base) use ($cleanCore): string {
            purityTestCopyTree($cleanCore, $base . '/root');
            purityTestWrite($base . '/root/server/plugin/sandadmin/database/migrations/schema-contract.json', "{}
");
            return $base . '/root';
        },
        $coreScript,
        ['--root={target}', '--mode=strict', '--json'],
        1,
        false,
        ['DB_SCHEMA_CONTRACT_SHAPE_INVALID', 'DB_SCHEMA_DUMP_MISSING'],
        null,
        $failures,
        $passed,
    );

    purityTestCase(
        'audit 模式如实报告但不拦截',
        static function (string $base) use ($cleanCore): string {
            purityTestCopyTree($cleanCore, $base . '/root');
            purityTestWrite(
                $base . '/root/server/plugin/sandadmin/src/Domain/Ai/ProviderService.php',
                "<?php\n\nuse plugin\\sandadmin\\src\\Domain\\Ai\\Provider;\n",
            );
            return $base . '/root';
        },
        $coreScript,
        ['--root={target}', '--mode=audit', '--json'],
        0,
        false,
        ['AI_PATH_RESIDUE'],
        null,
        $failures,
        $passed,
    );
    $corruptArchive = $scratchRoot . '/corrupt.tar.gz';
    purityTestWrite($corruptArchive, "not a valid gzip tar
");
    $corruptResult = purityTestRun($releaseScript, ['--artifact=' . $corruptArchive, '--json']);
    if ($corruptResult['code'] === 2 && str_contains($corruptResult['output'], 'FAIL')) {
        echo "PASS 损坏归档解包异常 fail-closed
";
        $passed++;
    } else {
        echo "FAIL 损坏归档解包异常 fail-closed
";
        echo '  exit=' . $corruptResult['code'] . ' output=' . substr($corruptResult['output'], 0, 200) . "
";
        $failures[] = '损坏归档解包异常 fail-closed';
    }
} finally {
    if ($failures !== []) {
        echo 'FAIL 总数：' . count($failures) . '；PASS：' . $passed . "\n";
    } else {
        echo 'PASS 全部用例通过：' . $passed . " 个\n";
    }
    purityTestDeleteTree($scratchRoot);
    if (file_exists($scratchRoot)) {
        echo "FAIL 临时目录清理失败：{$scratchRoot}\n";
        exit(1);
    }
}

exit($failures === [] ? 0 : 1);
