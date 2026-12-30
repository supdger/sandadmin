<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Contract\Build;

use Sandadmin\Contract\SourceHash;
use Sandadmin\Contract\KernelApi\RuntimeCheck;

/**
 * 契约构建编排：收集（宿主契约 + 插件片段）→ 解析 → 冲突检查 → 发射产物。
 * tools/contract-build 只是薄壳，全部逻辑在这里，测试直接调本类。
 *
 * build 产物落位：
 *   server/plugin/sandadmin/contract/openapi.yaml                server 独立部署自包含契约副本
 *   server/plugin/sandadmin/config/route.generated.php            宿主路由表
 *   server/plugin/sandadmin/config/plugin-routes.generated.json   插件路由入口清单
 *   server/plugin/sandadmin/src/Contract/Generated/*.php          三张注册表
 *   server/plugin/sandadmin/resource/translations/zh_CN/error.php 错误码默认文案包
 *   admin-web/src/api/v1/contract.generated.ts         前端契约类型
 *   server/plugin/sandadmin/tests/Contract/Generated/*.php        测试骨架
 *   server/plugin/<app>/config/route.*           契约插件的自身路由表
 *
 * @phpstan-import-type ParsedDoc from ContractDoc
 */
final class ContractBuild
{
    /**
     * @param list<string>|null $managedPlugins 受管插件集合；非 null 时严格按集合收集，不扫描目录
     * @return array{
     *   result: string,
     *   conflicts: list<string>,
     *   problems: list<string>,
     *   warnings: list<string>,
     *   artifacts: list<array{path: string, status: string}>,
     *   incomplete_operations: list<string>,
     *   named_connections: list<array{plugin: string, name: string, connections_per_process: int}>,
     *   source_hash: string,
     * }
     */
    public static function build(string $repoRoot, bool $write = true, ?array $managedPlugins = null, bool $runtimeOnly = false): array
    {
        $serverRoot = $repoRoot . '/server';
        $report = [
            'result' => 'ok',
            'conflicts' => [],
            'problems' => [],
            'warnings' => [],
            'artifacts' => [],
            'incomplete_operations' => [],
            'named_connections' => [],
            'source_hash' => '',
        ];

        $collection = $managedPlugins !== null
            ? self::collectManaged($repoRoot, $serverRoot, $managedPlugins)
            : self::collect($repoRoot, $serverRoot);
        $report['problems'] = $collection['problems'];
        $report['warnings'] = $collection['warnings'];
        $docs = $collection['docs'];
        $pluginStems = $collection['plugin_stems'];

        if ($collection['problems'] !== []) {
            $report['result'] = 'failed';
            return $report;
        }

        $conflicts = ConflictCheck::check($docs, $pluginStems);
        $report['conflicts'] = $conflicts;
        if ($conflicts !== []) {
            $report['result'] = 'failed';
            return $report;
        }

        $sourceHash = SourceHash::compute($collection['sources']);
        $report['source_hash'] = $sourceHash;
        $sourceLabels = array_map(
            static fn(string $rel): string => $rel,
            array_keys($collection['sources']),
        );

        $hostOps = [];
        $pluginOps = [];
        $connectionRows = [];
        $routeBindings = [];
        foreach ($docs as $source => $doc) {
            if ($source !== 'host') {
                $pluginOps[$source] ??= [];
            }
            foreach ($doc['operations'] as $op) {
                if ($source === 'host') {
                    $hostOps[] = $op;
                } else {
                    $pluginOps[$source][] = $op;
                    $routeBindings[] = [
                        'plugin' => $source,
                        'method' => strtoupper($op['method']),
                        'path' => $op['path'],
                        'handler' => $op['handler'],
                        'permission_kind' => $op['permission_kind'],
                        'permission_codes' => $op['permission_codes'],
                    ];
                }
            }
            foreach ($doc['connections'] as $conn) {
                $connectionRows[] = [
                    'plugin' => $source,
                    'name' => $conn['name'],
                    'connections_per_process' => $conn['connections_per_process'],
                ];
            }
        }
        $report['named_connections'] = $connectionRows;

        $permissions = ConflictCheck::collectPermissions($docs);
        $catalog = ConflictCheck::collectErrors($docs);
        $tools = ConflictCheck::collectTools($docs);
        $tree = [];
        foreach ($docs as $doc) {
            foreach ($doc['tree'] as $node) {
                $tree[] = $node;
            }
        }
        $sidebar = $docs['host']['sidebar'] ?? [];
        $adminCodes = $docs['host']['admin'] ?? [];

        $allOps = array_merge($hostOps, ...array_values($pluginOps === [] ? [[]] : $pluginOps));
        $report['incomplete_operations'] = array_values(array_map(
            static fn(array $op): string => $op['operation_id'],
            array_filter($allOps, static fn(array $op): bool => $op['operation_id'] !== ''),
        ));

        $artifacts = [];
        $embeddedContract = file_get_contents($repoRoot . '/contract/openapi.yaml');
        if ($embeddedContract === false) {
            throw new \RuntimeException('契约源文件不可读：' . $repoRoot . '/contract/openapi.yaml');
        }
        // server/ 独立部署包携带同字节契约副本；启动校验用它复算产物源哈希。
        $artifacts['server/plugin/sandadmin/contract/openapi.yaml'] = $embeddedContract;
        $artifacts['server/plugin/sandadmin/config/route.generated.php'] =
            PhpEmit::emitRoutes($hostOps, $sourceLabels, $sourceHash);
        $artifacts['server/plugin/sandadmin/config/plugin-routes.generated.json'] =
            PhpEmit::emitPluginRoutes($collection['route_entries'], $routeBindings, $sourceLabels, $sourceHash);
        $artifacts['server/plugin/sandadmin/src/Contract/Generated/PluginHttpInvoker.php'] =
            PhpEmit::emitPluginHttpInvoker($routeBindings, $sourceLabels, $sourceHash);
        $artifacts['server/plugin/sandadmin/config/connection-budget.generated.json'] =
            PhpEmit::emitConnectionBudget($connectionRows, $sourceLabels, $sourceHash);
        $artifacts['server/plugin/sandadmin/src/Contract/Generated/PermissionRegistry.php'] =
            PhpEmit::emitPermissionRegistry($permissions, $tree, $adminCodes, $sidebar, $sourceLabels, $sourceHash);
        $artifacts['server/plugin/sandadmin/src/Contract/Generated/McpToolRegistry.php'] =
            PhpEmit::emitMcpRegistry($tools, $sourceLabels, $sourceHash);
        $artifacts['server/plugin/sandadmin/src/Contract/Generated/ErrorCodeRegistry.php'] =
            PhpEmit::emitErrorRegistry($catalog, $sourceLabels, $sourceHash);
        $artifacts['server/plugin/sandadmin/resource/translations/zh_CN/error.php'] =
            PhpEmit::emitErrorTranslations($catalog, $sourceLabels, $sourceHash);
        $artifacts['admin-web/src/api/v1/contract.generated.ts'] =
            TsEmit::emit($allOps, $catalog, $permissions, $tools, $sourceLabels, $sourceHash);

        foreach (SkeletonEmit::emitAll($docs, $sourceLabels, $sourceHash) as $rel => $content) {
            $artifacts['server/plugin/sandadmin/tests/Contract/Generated/' . $rel] = $content;
        }

        foreach ($pluginOps as $app => $ops) {
            $pluginBase = "server/plugin/{$app}/config";
            $artifacts["{$pluginBase}/route.generated.php"] =
                PhpEmit::emitPluginRouteTable($ops, $sourceLabels, $sourceHash);
            $artifacts["{$pluginBase}/route.php"] =
                PhpEmit::emitPluginRouteShell($app, $sourceLabels, $sourceHash);
        }

        if ($runtimeOnly) {
            $runtimePaths = array_flip(self::runtimeArtifactPaths(array_keys($pluginOps)));
            foreach (array_keys($artifacts) as $rel) {
                if (!isset($runtimePaths[$rel])) {
                    unset($artifacts[$rel]);
                }
            }
        }

        if ($write) {
            foreach ($artifacts as $rel => $content) {
                $absolute = $repoRoot . '/' . $rel;
                self::writeFile($absolute, $content);
                $report['artifacts'][] = ['path' => $rel, 'status' => 'written'];
            }
            // 契约已不产出的旧生成物一并清掉，重建才算完成，
            // 否则 --check 立即报孤儿要求手工清理；删不掉不能装没看见
            foreach ($runtimeOnly ? [] : self::listOrphanArtifacts($repoRoot, $artifacts) as $rel) {
                if (unlink($repoRoot . '/' . $rel)) {
                    $report['artifacts'][] = ['path' => $rel, 'status' => 'removed'];
                } else {
                    $report['warnings'][] = '无法删除孤儿产物：' . $rel;
                    $report['result'] = 'failed';
                }
            }
        } else {
            $stale = self::compareArtifacts($repoRoot, $artifacts);
            foreach ($artifacts as $rel => $content) {
                $report['artifacts'][] = [
                    'path' => $rel,
                    'status' => in_array($rel, $stale, true) ? 'mismatch' : 'unchanged',
                ];
            }
            foreach ($stale as $rel) {
                $report['warnings'][] = "产物与契约不一致：{$rel}";
            }
            if ($stale !== []) {
                $report['result'] = 'failed';
            }
        }

        return $report;
    }

    /**
     * 仅在内存中渲染运行期契约产物，不改写任何现役磁盘文件。
     * 用于装配候选构建与签名阶段，彻底避免切指针前污染现役代次。
     *
     * @param list<string>|null $managedPlugins
     * @return array{
     *   result: string,
     *   conflicts: list<string>,
     *   problems: list<string>,
     *   warnings: list<string>,
     *   files: array<string, string>,
     *   source_hash: string,
     * }
     */
    public static function renderRuntimeArtifacts(string $repoRoot, ?array $managedPlugins = null): array
    {
        $serverRoot = $repoRoot . '/server';
        $report = [
            'result' => 'ok',
            'conflicts' => [],
            'problems' => [],
            'warnings' => [],
            'files' => [],
            'source_hash' => '',
        ];

        $collection = $managedPlugins !== null
            ? self::collectManaged($repoRoot, $serverRoot, $managedPlugins)
            : self::collect($repoRoot, $serverRoot);
        $report['problems'] = $collection['problems'];
        $report['warnings'] = $collection['warnings'];
        if ($collection['problems'] !== []) {
            $report['result'] = 'failed';
            return $report;
        }

        $docs = $collection['docs'];
        $conflicts = ConflictCheck::check($docs, $collection['plugin_stems']);
        $report['conflicts'] = $conflicts;
        if ($conflicts !== []) {
            $report['result'] = 'failed';
            return $report;
        }

        $sourceHash = SourceHash::compute($collection['sources']);
        $report['source_hash'] = $sourceHash;
        $sourceLabels = array_keys($collection['sources']);

        $hostOps = [];
        $pluginOps = [];
        $connectionRows = [];
        $routeBindings = [];
        foreach ($docs as $source => $doc) {
            if ($source !== 'host') {
                $pluginOps[$source] ??= [];
            }
            foreach ($doc['operations'] as $op) {
                if ($source === 'host') {
                    $hostOps[] = $op;
                } else {
                    $pluginOps[$source][] = $op;
                    $routeBindings[] = [
                        'plugin' => $source,
                        'method' => strtoupper($op['method']),
                        'path' => $op['path'],
                        'handler' => $op['handler'],
                        'permission_kind' => $op['permission_kind'],
                        'permission_codes' => $op['permission_codes'],
                    ];
                }
            }
            foreach ($doc['connections'] as $conn) {
                $connectionRows[] = [
                    'plugin' => $source,
                    'name' => $conn['name'],
                    'connections_per_process' => $conn['connections_per_process'],
                ];
            }
        }

        $permissions = ConflictCheck::collectPermissions($docs);
        $catalog = ConflictCheck::collectErrors($docs);
        $tools = ConflictCheck::collectTools($docs);
        $tree = [];
        foreach ($docs as $doc) {
            foreach ($doc['tree'] as $node) {
                $tree[] = $node;
            }
        }
        $sidebar = $docs['host']['sidebar'] ?? [];
        $adminCodes = $docs['host']['admin'] ?? [];

        $embeddedContract = file_get_contents($repoRoot . '/contract/openapi.yaml');
        if ($embeddedContract === false) {
            throw new \RuntimeException('契约源文件不可读：' . $repoRoot . '/contract/openapi.yaml');
        }
        $files = [
            'server/plugin/sandadmin/contract/openapi.yaml' => $embeddedContract,
            'server/plugin/sandadmin/config/route.generated.php' => PhpEmit::emitRoutes($hostOps, $sourceLabels, $sourceHash),
            'server/plugin/sandadmin/config/plugin-routes.generated.json' => PhpEmit::emitPluginRoutes($collection['route_entries'], $routeBindings, $sourceLabels, $sourceHash),
            'server/plugin/sandadmin/src/Contract/Generated/PluginHttpInvoker.php' => PhpEmit::emitPluginHttpInvoker($routeBindings, $sourceLabels, $sourceHash),
            'server/plugin/sandadmin/config/connection-budget.generated.json' => PhpEmit::emitConnectionBudget($connectionRows, $sourceLabels, $sourceHash),
            'server/plugin/sandadmin/src/Contract/Generated/PermissionRegistry.php' => PhpEmit::emitPermissionRegistry($permissions, $tree, $adminCodes, $sidebar, $sourceLabels, $sourceHash),
            'server/plugin/sandadmin/src/Contract/Generated/McpToolRegistry.php' => PhpEmit::emitMcpRegistry($tools, $sourceLabels, $sourceHash),
            'server/plugin/sandadmin/src/Contract/Generated/ErrorCodeRegistry.php' => PhpEmit::emitErrorRegistry($catalog, $sourceLabels, $sourceHash),
            'server/plugin/sandadmin/resource/translations/zh_CN/error.php' => PhpEmit::emitErrorTranslations($catalog, $sourceLabels, $sourceHash),
        ];
        foreach ($pluginOps as $app => $ops) {
            $pluginBase = "server/plugin/{$app}/config";
            $files["{$pluginBase}/route.generated.php"] = PhpEmit::emitPluginRouteTable($ops, $sourceLabels, $sourceHash);
            $files["{$pluginBase}/route.php"] = PhpEmit::emitPluginRouteShell($app, $sourceLabels, $sourceHash);
        }

        $runtimePaths = array_flip(self::runtimeArtifactPaths(array_keys($pluginOps)));
        foreach (array_keys($files) as $rel) {
            if (!isset($runtimePaths[$rel])) {
                unset($files[$rel]);
            }
        }
        ksort($files, SORT_STRING);
        $report['files'] = $files;

        return $report;
    }

    /**
     * --check：产物与当前源逐字节比对，不写任何文件。
     * @return array{result: string, mismatches: list<string>, warnings: list<string>, problems: list<string>}
     */
    public static function check(string $repoRoot): array
    {
        $report = self::build($repoRoot, write: false);
        $mismatches = [];
        foreach ($report['artifacts'] as $artifact) {
            if ($artifact['status'] === 'mismatch') {
                $mismatches[] = $artifact['path'];
            }
        }

        return [
            'result' => $report['result'],
            'mismatches' => $mismatches,
            'warnings' => $report['warnings'],
            'problems' => array_merge($report['problems'], $report['conflicts']),
        ];
    }

    /**
     * 插件装/升/卸后由生命周期调用：重跑收集与产物落位。
     * @param list<string>|null $managedPlugins 受管插件集合（非 null 时严格按集合收集）
     * @return array{result: string, problems: list<string>, conflicts: list<string>, warnings: list<string>}
     */
    public static function collectPlugins(string $repoRoot, ?array $managedPlugins = null): array
    {
        $report = self::build($repoRoot, write: true, managedPlugins: $managedPlugins);

        return [
            'result' => $report['result'],
            'problems' => $report['problems'],
            'conflicts' => $report['conflicts'],
            'warnings' => array_merge($report['warnings'], $report['problems'], $report['conflicts']),
        ];
    }

    /**
     * kernel_api 模式：检查插件容器目录下各包的契约片段（只校验不落产物）。
     * $pluginRoot 是各插件包的上级目录（如 kernel_api 仓的 plugin/ 或
     * server/plugin）；缺片段 fail-closed；片段之间跑互冲突。
     * @return array{result: string, problems: list<string>, fragments: list<string>}
     */
    public static function checkKernelApi(string $pluginRoot, ?string $hostContractFile = null): array
    {
        $problems = [];
        $fragments = [];
        $docs = [];

        if ($hostContractFile !== null && is_file($hostContractFile)) {
            // 宿主契约并入：插件引用宿主已登记码不算未登记，撞宿主路由也算冲突
            $docs['host'] = ContractDoc::parse($hostContractFile, 'host');
        }

        if (!is_dir($pluginRoot)) {
            $problems[] = "插件目录不存在：{$pluginRoot}";
            return ['result' => 'failed', 'problems' => $problems, 'fragments' => []];
        }

        $apps = glob($pluginRoot . '/*', GLOB_ONLYDIR);
        if ($apps === false) {
            $apps = [];
        }
        sort($apps);
        foreach ($apps as $appDir) {
            $app = basename($appDir);
            if ($app === 'sandadmin') {
                // sandadmin 是宿主自包含业务插件：contract/openapi.yaml 是宿主契约副本，
                // 不作为第三方插件片段解析。
                continue;
            }
            $fragment = $appDir . '/contract/openapi.yaml';
            if (!is_file($fragment)) {
                $problems[] = "插件 {$app} 缺少契约片段：{$fragment}";
                continue;
            }
            $fragments[] = $app;
            $doc = ContractDoc::parse($fragment, $app);
            foreach ($doc['problems'] as $problem) {
                $problems[] = $problem;
            }
            // 有片段的包顺带核运行时对齐（薄壳/路由表/注解码/x-handler 文件）
            foreach (RuntimeCheck::check($appDir, $doc) as $problem) {
                $problems[] = $problem;
            }
            $docs[$app] = $doc;
        }

        if ($fragments === []) {
            $problems[] = "kernel_api 下没有任何契约片段（期望 <插件包>/contract/openapi.yaml）";
            return ['result' => 'failed', 'problems' => $problems, 'fragments' => $fragments];
        }

        $stems = [];
        foreach ($fragments as $app) {
            $stems[$app] = self::pluginStem($app);
        }
        foreach (ConflictCheck::check($docs, $stems) as $conflict) {
            $problems[] = $conflict;
        }

        return [
            'result' => $problems === [] ? 'ok' : 'failed',
            'problems' => $problems,
            'fragments' => $fragments,
        ];
    }

    /**
     * 严格按受管插件集合收集宿主契约与插件片段（零目录扫描兜底、绝不修改插件目录）。
     * @param list<string> $managedPlugins 受管插件 app 集合（空数组表示零插件纯核心）
     * @return array{
     *   docs: array<string, ParsedDoc>,
     *   plugin_stems: array<string, string>,
     *   sources: array<string, string>,
     *   route_entries: list<string>,
     *   problems: list<string>,
     *   warnings: list<string>,
     * }
     */
    public static function collectManaged(string $repoRoot, string $serverRoot, array $managedPlugins): array
    {
        $docs = [];
        $stems = [];
        $warnings = [];
        $problems = [];
        $routeEntries = [];

        $hostFile = $repoRoot . '/contract/openapi.yaml';
        $docs['host'] = ContractDoc::parse($hostFile, 'host');
        foreach ($docs['host']['problems'] as $problem) {
            $problems[] = $problem;
        }

        if (is_file($serverRoot . '/plugin/sandadmin/config/route.php')) {
            $routeEntries[] = 'plugin/sandadmin/config/route.php';
        }

        $apps = array_values(array_unique(array_filter(
            $managedPlugins,
            static fn(string $app): bool => $app !== '' && $app !== 'sandadmin',
        )));
        sort($apps);

        $sources = ['contract/openapi.yaml' => $hostFile];
        foreach ($apps as $app) {
            if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $app) !== 1) {
                $problems[] = "受管插件标识非法：{$app}";
                continue;
            }
            $appDir = $serverRoot . '/plugin/' . $app;
            if (!is_dir($appDir)) {
                $problems[] = "受管插件目录不存在：{$app}";
                continue;
            }
            $fragment = $appDir . '/contract/openapi.yaml';
            if (!is_file($fragment)) {
                $problems[] = "受管插件 {$app} 缺少契约片段，已禁止走旧机制 config/route.php 兜底";
                continue;
            }
            $docs[$app] = ContractDoc::parse($fragment, $app);
            $stems[$app] = self::pluginStem($app);
            foreach ($docs[$app]['problems'] as $problem) {
                $problems[] = $problem;
            }
            $routeEntries[] = "plugin/{$app}/config/route.php";
            $sources['server/plugin/' . $app . '/contract/openapi.yaml'] = $fragment;
        }

        return [
            'docs' => $docs,
            'plugin_stems' => $stems,
            'sources' => $sources,
            'route_entries' => $routeEntries,
            'problems' => $problems,
            'warnings' => $warnings,
        ];
    }

    /**
     * 收集宿主契约 + server/plugin 下片段；已彻底移除无契约插件走旧 config/route.php 的扫描兜底。
     * @return array{
     *   docs: array<string, ParsedDoc>,
     *   plugin_stems: array<string, string>,
     *   sources: array<string, string>,
     *   route_entries: list<string>,
     *   problems: list<string>,
     *   warnings: list<string>,
     * }
     */
    private static function collect(string $repoRoot, string $serverRoot): array
    {
        $pluginRoot = $serverRoot . '/plugin';
        $apps = is_dir($pluginRoot) ? glob($pluginRoot . '/*', GLOB_ONLYDIR) : [];
        if ($apps === false) {
            $apps = [];
        }
        sort($apps);

        $managed = [];
        $legacyProblems = [];
        foreach ($apps as $appDir) {
            $app = basename($appDir);
            if ($app === 'sandadmin') {
                continue;
            }
            if (is_file($appDir . '/contract/openapi.yaml')) {
                $managed[] = $app;
                continue;
            }
            if (is_file($appDir . '/config/route.php')) {
                $legacyProblems[] = "插件 {$app} 缺少契约片段，已禁止走旧机制 config/route.php 兜底";
            }
        }

        $result = self::collectManaged($repoRoot, $serverRoot, $managed);
        if ($legacyProblems !== []) {
            $result['problems'] = array_merge($result['problems'], $legacyProblems);
        }

        return $result;
    }

    // route.php 的哨兵结构与「哨兵段外不挂路由」断言在 tools/check-dev-refs.php：
    // 构建器不感知 dev 哨兵，那条是 dev 链门禁自己的职责。

    /**
     * @param array<string, string> $artifacts 相对路径 => 期望内容
     * @return list<string> 不一致（或缺失）的相对路径
     */
    private static function compareArtifacts(string $repoRoot, array $artifacts): array
    {
        $stale = [];
        foreach ($artifacts as $rel => $expected) {
            $absolute = $repoRoot . '/' . $rel;
            $actual = is_file($absolute) ? file_get_contents($absolute) : false;
            if ($actual === false || $actual !== $expected) {
                $stale[] = $rel;
            }
        }
        // 反向：生成目录里多出孤儿文件（如已删 tag 的骨架）也算不一致
        foreach (self::listOrphanArtifacts($repoRoot, $artifacts) as $rel) {
            $stale[] = $rel . '（孤儿产物，应删除）';
        }

        return $stale;
    }

    /**
     * 生成目录里存在、但本次契约不再产出的产物相对路径。
     * @param array<string, string> $artifacts
     * @return list<string>
     */
    private static function listOrphanArtifacts(string $repoRoot, array $artifacts): array
    {
        $orphans = [];
        $generatedDir = $repoRoot . '/server/plugin/sandadmin/tests/Contract/Generated';
        if (!is_dir($generatedDir)) {
            return $orphans;
        }
        $files = glob($generatedDir . '/*.php');
        if ($files === false) {
            return $orphans;
        }
        foreach ($files as $file) {
            $rel = 'server/plugin/sandadmin/tests/Contract/Generated/' . basename($file);
            if (!isset($artifacts[$rel])) {
                $orphans[] = $rel;
            }
        }

        return $orphans;
    }

    /**
     * 生产实例升级会重写的运行期契约产物。宿主聚合产物与受管插件的生成路由
     * 必须按同一源哈希一起刷新；插件契约、源码、清单、前端源码和测试骨架不在此列。
     *
     * @param list<string> $managedPlugins
     * @return list<string>
     */
    public static function runtimeArtifactPaths(array $managedPlugins = []): array
    {
        $paths = [
            'server/plugin/sandadmin/contract/openapi.yaml',
            'server/plugin/sandadmin/config/route.generated.php',
            'server/plugin/sandadmin/config/plugin-routes.generated.json',
            'server/plugin/sandadmin/src/Contract/Generated/PluginHttpInvoker.php',
            'server/plugin/sandadmin/config/connection-budget.generated.json',
            'server/plugin/sandadmin/src/Contract/Generated/PermissionRegistry.php',
            'server/plugin/sandadmin/src/Contract/Generated/McpToolRegistry.php',
            'server/plugin/sandadmin/src/Contract/Generated/ErrorCodeRegistry.php',
            'server/plugin/sandadmin/resource/translations/zh_CN/error.php',
        ];
        foreach ($managedPlugins as $app) {
            if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $app) !== 1 || $app === 'sandadmin') {
                continue;
            }
            $paths[] = 'server/plugin/' . $app . '/config/route.generated.php';
            $paths[] = 'server/plugin/' . $app . '/config/route.php';
        }

        return array_values(array_unique($paths));
    }

    private static function writeFile(string $absolute, string $content): void
    {
        $dir = dirname($absolute);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('无法创建目录：' . $dir);
        }
        if (file_put_contents($absolute, $content) === false) {
            throw new \RuntimeException('无法写产物：' . $absolute);
        }
    }

    /**
     * 插件 app → 权限域词干：sand-foo → foo（域 sand_foo:，工具前缀 sand_foo_）。
     * 不带 sand- 前缀的 app 整体作词干（连字符转下划线）。
     */
    public static function pluginStem(string $app): string
    {
        $stem = str_starts_with($app, 'sand-') ? substr($app, 5) : $app;

        return str_replace('-', '_', $stem);
    }
}
