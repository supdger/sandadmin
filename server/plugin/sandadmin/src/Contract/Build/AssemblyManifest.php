<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Contract\Build;

use Sandadmin\Contract\KernelApi\KernelApiVersion;
use Sandadmin\Contract\SourceHash;

/**
 * 不可变装配清单模型与共享验证器。构建、发布、回退和启动只走这一个入口，
 * 校验成员摘要、Ed25519 受信签名、宿主文件摘要、路由归属、插件集合和连接预算。
 *
 * @phpstan-type ManifestPayload array{contract_version: string, release_id: string, kernel_version: string, kernel_api_version: string, generator_version: string, host_contract_sha256: string, plugin_set_sha256: string, plugin_set_mode: string, plugin_versions: array<string, string>, plugin_manifest_sha256: array<string, string>, source_hash: string, artifact_paths: list<string>, artifact_sha256: array<string, string>, host_file_sha256: array<string, string>, build_kind: string, max_connections?: int, signature?: array{alg: string, kid: string, sig: string}}
 */
final class AssemblyManifest
{
    public const CONTRACT_VERSION = '1.0.0';
    public const GENERATOR_VERSION = 'contract-build v1';
    public const MANIFEST_FILE = 'assembly-manifest.json';

    /** @var list<string> 必需成员（相对代次目录） */
    public const REQUIRED_MEMBERS = [
        'routes.json',
        'plugin-routes.json',
        'permissions.json',
        'permission-tree.json',
        'errors.json',
        'mcp-tools.json',
        'connection-budget.json',
        'frontend-manifest.json',
        'translations/zh_CN/error.php',
        'PluginHttpInvoker.php',
        'host-route.generated.php',
        'PermissionRegistry.php',
        'McpToolRegistry.php',
        'ErrorCodeRegistry.php',
    ];

    /**
     * 编码稳定 JSON（人可读、UTF-8 原样输出；签名使用 AssemblySignature::canonicalJson）。
     * @param array<string, mixed> $payload
     */
    public static function encodeJson(array $payload): string
    {
        $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            throw new \RuntimeException('装配清单 JSON 编码失败');
        }

        return $encoded . "\n";
    }

    /**
     * 从代次目录读取并做全量 fail-closed 校验，返回解析后的清单数组。
     * @return array<string, mixed>
     */
    public static function verifyDirectory(string $releaseDir, ?AssemblyVerification $verification = null): array
    {
        $verification ??= new AssemblyVerification();
        if (!is_dir($releaseDir)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配代次目录不存在：' . $releaseDir);
        }
        if (is_link($releaseDir)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配代次目录禁止符号链接');
        }
        $releaseReal = realpath($releaseDir);
        if (!is_string($releaseReal)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配代次真实路径不可解析');
        }
        $releaseReal = str_replace('\\', '/', $releaseReal);

        $manifestPath = $releaseReal . '/' . self::MANIFEST_FILE;
        if (!is_file($manifestPath) || is_link($manifestPath)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 缺少装配清单：' . $manifestPath);
        }
        $raw = @file_get_contents($manifestPath);
        if ($raw === false) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配清单不可读：' . $manifestPath);
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配清单 JSON 格式非法');
        }

        /** @var array<string, mixed> $manifest */
        $manifest = $decoded;
        self::assertRequiredFields($manifest);
        $observedBuildKind = $manifest['build_kind'] ?? null;
        if (!is_string($observedBuildKind)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配构建形态非法');
        }
        if ($verification->expectedBuildKind !== null && $observedBuildKind !== $verification->expectedBuildKind) {
            throw new \RuntimeException(
                'ASSEMBLY_INTEGRITY_FAILED: 装配构建形态不符，期望 ' . $verification->expectedBuildKind
                . '，观测 ' . $observedBuildKind,
            );
        }

        /** @var list<string> $artifactPaths */
        $artifactPaths = $manifest['artifact_paths'];
        /** @var array<string, string> $artifactHashes */
        $artifactHashes = $manifest['artifact_sha256'];
        foreach (self::REQUIRED_MEMBERS as $member) {
            if (!in_array($member, $artifactPaths, true) || !isset($artifactHashes[$member])) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配清单缺少必需成员：' . $member);
            }
        }

        $hashKeys = array_keys($artifactHashes);
        sort($hashKeys);
        $sortedPaths = array_values(array_unique($artifactPaths));
        sort($sortedPaths);
        if ($hashKeys !== $sortedPaths || count($artifactPaths) !== count($sortedPaths)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: artifact_paths 与 artifact_sha256 键集合不一致');
        }

        foreach ($artifactHashes as $rel => $expectedHash) {
            self::assertSafeRelative($rel);
            if (preg_match('/^[a-f0-9]{64}$/', $expectedHash) !== 1) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 成员摘要格式非法：' . $rel);
            }
            $fullPath = $releaseReal . '/' . $rel;
            if (!is_file($fullPath) || is_link($fullPath)) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配成员文件缺失或非法：' . $rel);
            }
            $memberReal = realpath($fullPath);
            if (!is_string($memberReal) || str_replace('\\', '/', $memberReal) !== $fullPath) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配成员真实路径越界：' . $rel);
            }
            $digest = SourceHash::hashFile($fullPath);
            if (!hash_equals($expectedHash, $digest)) {
                throw new \RuntimeException(
                    "ASSEMBLY_INTEGRITY_FAILED: 成员摘要不一致：{$rel}（期望 {$expectedHash}，观测 {$digest}）",
                );
            }
        }

        self::assertNoExtraFiles($releaseReal, $artifactPaths);
        self::assertJsonMembers($releaseReal);
        self::assertInvokerMatchesRoutes($releaseReal);
        self::assertRouteOwnership($releaseReal, $manifest, $verification->serverRoot, $verification->hostFileContents);
        self::assertConnectionBudget($releaseReal, $manifest, $verification);
        self::assertPluginSet($manifest, $verification->expectedPlugins);
        self::assertHostFiles($releaseReal, $manifest, $verification);

        if ($verification->requireSignature && !isset($manifest['signature'])) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配清单缺少必需签名');
        }
        if ($verification->trustFile !== null) {
            if (!isset($manifest['signature'])) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配清单未签名');
            }
            AssemblySignature::verifyPayload($manifest, $verification->trustFile);
        } elseif ($verification->requireSignature) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 缺少装配签名受信配置');
        }

        return $manifest;
    }

    /** 必需 JSON 成员不仅要存在，还必须保持清单约定的对象与列表形状。 */
    private static function assertJsonMembers(string $releaseDir): void
    {
        $docs = [];
        foreach (['routes.json', 'permissions.json', 'permission-tree.json', 'errors.json', 'mcp-tools.json', 'frontend-manifest.json'] as $file) {
            $docs[$file] = self::jsonObjectMember($releaseDir, $file);
        }

        foreach (self::listField($docs['routes.json'], 'routes', 'routes.json') as $row) {
            if (!is_array($row) || !is_string($row['method'] ?? null) || !is_string($row['path'] ?? null) || !is_string($row['handler'] ?? null)) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: routes.json 含非法路由条目');
            }
        }
        $permissions = $docs['permissions.json']['permissions'] ?? null;
        if (!is_array($permissions)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: permissions.json 缺少 permissions');
        }
        foreach ($permissions as $code => $title) {
            if (!is_string($code) || !is_string($title)) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: permissions.json 权限映射非法');
            }
        }
        self::listField($docs['permission-tree.json'], 'tree', 'permission-tree.json');
        self::listField($docs['permission-tree.json'], 'sidebar', 'permission-tree.json');
        self::listField($docs['permission-tree.json'], 'admin_permissions', 'permission-tree.json');
        $errors = $docs['errors.json']['errors'] ?? null;
        if (!is_array($errors)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: errors.json 缺少 errors');
        }
        foreach ($errors as $code => $entry) {
            if (!is_string($code) || !is_array($entry) || !is_int($entry['http_status'] ?? null)) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: errors.json 错误条目非法');
            }
        }
        foreach (self::listField($docs['mcp-tools.json'], 'tools', 'mcp-tools.json') as $tool) {
            if (!is_array($tool) || !is_string($tool['name'] ?? null) || !is_string($tool['permission'] ?? null) || !is_string($tool['route'] ?? null)) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: mcp-tools.json 工具条目非法');
            }
        }
        $plugins = $docs['frontend-manifest.json']['plugins'] ?? null;
        if (!is_array($plugins)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: frontend-manifest.json 缺少 plugins');
        }
        foreach ($plugins as $app => $entry) {
            if (!is_string($app) || !is_array($entry)) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: frontend-manifest.json 插件条目非法');
            }
        }
    }

    /** @return array<string, mixed> */
    private static function jsonObjectMember(string $releaseDir, string $file): array
    {
        $raw = @file_get_contents($releaseDir . '/' . $file);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配 JSON 成员损坏：' . $file);
        }
        $normalized = [];
        foreach ($decoded as $key => $value) {
            if (!is_string($key)) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配 JSON 成员必须是对象：' . $file);
            }
            $normalized[$key] = $value;
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $doc
     * @return list<mixed>
     */
    private static function listField(array $doc, string $field, string $file): array
    {
        $value = $doc[$field] ?? null;
        if (!is_array($value) || !array_is_list($value)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: ' . $file . ' 缺少列表字段 ' . $field);
        }

        return $value;
    }

    /**
     * 从静态 PluginHttpInvoker.php 提取全部登记的 handlerKey 列表。
     * @return list<string>
     */
    public static function parseInvokerHandlers(string $invokerSource): array
    {
        if (preg_match_all("/case\s+'((?:[^'\\\\]|\\\\.)*)'\s*:/", $invokerSource, $matches) === false) {
            return [];
        }
        $handlers = [];
        foreach ($matches[1] as $rawKey) {
            $handlers[] = str_replace(["\\\\", "\\'"], ['\\', "'"], $rawKey);
        }
        $unique = array_values(array_unique($handlers));
        sort($unique);

        return $unique;
    }

    /**
     * 校验清单顶层必需字段与类型。
     * @param array<string, mixed> $manifest
     */
    private static function assertRequiredFields(array $manifest): void
    {
        $stringFields = [
            'contract_version',
            'release_id',
            'kernel_version',
            'kernel_api_version',
            'generator_version',
            'host_contract_sha256',
            'plugin_set_sha256',
            'plugin_set_mode',
            'source_hash',
            'build_kind',
        ];
        foreach ($stringFields as $field) {
            if (!isset($manifest[$field]) || !is_string($manifest[$field]) || $manifest[$field] === '') {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配清单缺少有效字段：' . $field);
            }
        }
        if ($manifest['contract_version'] !== self::CONTRACT_VERSION) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配协议版本不受支持');
        }
        if ($manifest['generator_version'] !== self::GENERATOR_VERSION) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配生成器版本与当前宿主不一致');
        }
        if ($manifest['kernel_api_version'] !== KernelApiVersion::CURRENT) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配 kernel_api 版本与当前宿主不一致');
        }
        if (!in_array($manifest['build_kind'], ['development', 'compiled'], true)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配构建形态非法');
        }
        if (!in_array($manifest['plugin_set_mode'], ['host_baseline', 'instance'], true)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配插件集合形态非法');
        }
        foreach (['plugin_versions', 'plugin_manifest_sha256', 'artifact_sha256', 'host_file_sha256'] as $mapField) {
            if (!isset($manifest[$mapField]) || !is_array($manifest[$mapField])) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配清单字段非映射：' . $mapField);
            }
            foreach ($manifest[$mapField] as $key => $item) {
                if (!is_string($key) || !is_string($item)) {
                    throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配清单映射项类型非法：' . $mapField);
                }
            }
        }
        /** @var array<string, string> $versions */
        $versions = $manifest['plugin_versions'];
        /** @var array<string, string> $digests */
        $digests = $manifest['plugin_manifest_sha256'];
        $versionApps = array_keys($versions);
        $digestApps = array_keys($digests);
        sort($versionApps);
        sort($digestApps);
        if ($versionApps !== $digestApps) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 插件版本与包清单摘要键集合不一致');
        }
        foreach ($versions as $app => $version) {
            if (!self::validPluginApp($app)) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 插件名非法：' . $app);
            }
            if (preg_match('/^(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/', $version) !== 1) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 插件版本不是有效语义版本：' . $app);
            }
        }
        foreach ($digests as $digest) {
            if (preg_match('/^[a-f0-9]{64}$/', $digest) !== 1) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 插件包清单摘要格式非法');
            }
        }
        if (!isset($manifest['artifact_paths']) || !is_array($manifest['artifact_paths'])) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配清单缺少 artifact_paths');
        }
        foreach ($manifest['artifact_paths'] as $item) {
            if (!is_string($item) || $item === '') {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: artifact_paths 含非法条目');
            }
        }
        $maxConnections = $manifest['max_connections'] ?? null;
        if ($maxConnections !== null && (!is_int($maxConnections) || $maxConnections < 1)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: max_connections 必须是正整数');
        }
    }

    private static function validPluginApp(string $app): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9-]*$/', $app) === 1 && $app !== 'sandadmin';
    }

    private static function assertSafeRelative(string $relative): void
    {
        if ($relative === '' || str_starts_with($relative, '/') || str_contains($relative, '\\') || str_contains($relative, '..')) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 非法成员路径：' . $relative);
        }
    }

    /**
     * 扫描代次目录，拒绝出现任何未登记在 artifact_paths 中的额外文件。
     * @param list<string> $artifactPaths
     */
    private static function assertNoExtraFiles(string $releaseDir, array $artifactPaths): void
    {
        $allowed = array_fill_keys($artifactPaths, true);
        $prefixLen = strlen(rtrim($releaseDir, '/')) + 1;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($releaseDir, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo) {
                continue;
            }
            if ($file->isLink()) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配成员禁止符号链接');
            }
            if (!$file->isFile()) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), $prefixLen));
            if ($relative === self::MANIFEST_FILE) {
                continue;
            }
            if (!isset($allowed[$relative])) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 发现未登记的装配文件：' . $relative);
            }
        }
    }

    /** 校验静态 PluginHttpInvoker.php 与 plugin-routes.json 的 bindings 处理器集合完全一致。 */
    private static function assertInvokerMatchesRoutes(string $releaseDir): void
    {
        $routesRaw = @file_get_contents($releaseDir . '/plugin-routes.json');
        $invokerRaw = @file_get_contents($releaseDir . '/PluginHttpInvoker.php');
        if ($routesRaw === false || $invokerRaw === false) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 无法读取插件路由清单或静态调用器');
        }
        $routesDoc = json_decode($routesRaw, true);
        if (!is_array($routesDoc) || !isset($routesDoc['bindings']) || !is_array($routesDoc['bindings'])) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: plugin-routes.json 缺少 bindings 字段');
        }

        $routeHandlers = [];
        foreach ($routesDoc['bindings'] as $binding) {
            if (!is_array($binding) || !isset($binding['handler']) || !is_string($binding['handler'])) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: plugin-routes.json 含非法 binding 条目');
            }
            $routeHandlers[$binding['handler']] = true;
        }
        $expectedHandlers = array_keys($routeHandlers);
        sort($expectedHandlers);

        if ($expectedHandlers !== self::parseInvokerHandlers($invokerRaw)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 静态调用器与插件路由绑定不一致');
        }
    }

    /**
     * 核对路由登记、插件归属和真实路径；没有 serverRoot 时只做清单内语义核对。
     * @param array<string, mixed> $manifest
     * @param array<string, string>|null $hostFileContents 候选构建期尚未落盘的宿主文件字节
     */
    private static function assertRouteOwnership(string $releaseDir, array $manifest, ?string $serverRoot, ?array $hostFileContents = null): void
    {
        $raw = @file_get_contents($releaseDir . '/plugin-routes.json');
        if (!is_string($raw)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 插件路由清单不可读');
        }
        $doc = json_decode($raw, true);
        if (!is_array($doc) || !isset($doc['routes'], $doc['bindings']) || !is_array($doc['routes']) || !is_array($doc['bindings'])) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 插件路由清单结构非法');
        }
        /** @var array<string, string> $versions */
        $versions = $manifest['plugin_versions'];
        $managed = array_fill_keys(array_keys($versions), true);

        $seen = [];
        foreach ($doc['routes'] as $entry) {
            if (!is_string($entry) || $entry === '' || str_contains($entry, '..') || str_starts_with($entry, '/')) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 路由登记含非法路径');
            }
            if (isset($seen[$entry])) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 路由登记重复：' . $entry);
            }
            $seen[$entry] = true;
            if (preg_match('/^plugin\/([^\/]+)\/config\/route\.php$/', $entry, $match) !== 1) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 路由登记不是插件 route.php：' . $entry);
            }
            $app = $match[1];
            if ($app !== 'sandadmin' && !isset($managed[$app])) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 路由登记指向未受管插件：' . $app);
            }
        }
        if (!isset($seen['plugin/sandadmin/config/route.php'])) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 缺少宿主路由登记入口');
        }
        foreach (array_keys($managed) as $app) {
            if (!isset($seen['plugin/' . $app . '/config/route.php'])) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 受管插件缺少路由登记入口：' . $app);
            }
        }

        foreach ($doc['bindings'] as $binding) {
            if (!is_array($binding)) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 插件路由 binding 非法');
            }
            $plugin = $binding['plugin'] ?? null;
            $method = $binding['method'] ?? null;
            $path = $binding['path'] ?? null;
            $handler = $binding['handler'] ?? null;
            if (!is_string($plugin) || !isset($managed[$plugin])) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 插件路由归属不在受管集合内');
            }
            if (!is_string($method) || !in_array(strtoupper($method), ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'], true)) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 插件路由方法非法');
            }
            if (!is_string($path) || !str_starts_with($path, '/api/admin/v1/plugin/' . $plugin . '/')) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 插件路由路径越出所属插件前缀');
            }
            if (!is_string($handler) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*::[A-Za-z_][A-Za-z0-9_]*$/', $handler) !== 1) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 插件路由处理器键非法');
            }
            $handlerPrefix = 'plugin\\' . str_replace('-', '', $plugin) . '\\';
            if (!str_starts_with($handler, $handlerPrefix)) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 插件路由处理器越出所属插件命名空间');
            }
        }

        if ($serverRoot === null) {
            return;
        }
        $rootReal = self::realServerRoot($serverRoot);
        $hostOverrides = self::normalizeHostContents($rootReal, $hostFileContents);
        foreach (array_keys($seen) as $entry) {
            if (array_key_exists($entry, $hostOverrides)) {
                continue;
            }
            self::verifyHostPath($rootReal, $entry);
        }
    }

    /**
     * 连接预算同时核对每进程声明与多进程总容量。
     * 启动环境没给容量时回落到构建期封入清单的容量，避免扩 worker 后检查静默消失。
     * @param array<string, mixed> $manifest
     */
    private static function assertConnectionBudget(string $releaseDir, array $manifest, AssemblyVerification $verification): void
    {
        $raw = @file_get_contents($releaseDir . '/connection-budget.json');
        if (!is_string($raw)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 连接预算成员不可读');
        }
        $doc = json_decode($raw, true);
        if (!is_array($doc)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 连接预算 JSON 非法');
        }
        $host = $doc['host_per_process'] ?? null;
        $plugin = $doc['plugin_per_process'] ?? null;
        $total = $doc['total_per_process'] ?? null;
        $connections = $doc['connections'] ?? null;
        if (!is_int($host) || !is_int($plugin) || !is_int($total) || !is_array($connections) || $host + $plugin !== $total) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 连接预算公式不一致');
        }
        $sum = 0;
        foreach ($connections as $row) {
            if (!is_array($row)) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 连接预算连接项非法');
            }
            $perProcess = $row['connections_per_process'] ?? null;
            if (!is_int($perProcess) || $perProcess < 0) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 连接预算连接项非法');
            }
            $sum += $perProcess;
        }
        if ($sum !== $plugin) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 插件连接预算求和不一致');
        }

        $manifestMax = $manifest['max_connections'] ?? null;
        $maxConnections = $verification->maxConnections ?? (is_int($manifestMax) ? $manifestMax : null);
        if ($maxConnections === null) {
            return;
        }
        $processes = $verification->workerProcesses ?? 1;
        if ($processes < 1) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: Worker 进程数非法');
        }
        $required = $total * $processes;
        if ($required > $maxConnections) {
            throw new \RuntimeException(
                "ASSEMBLY_INTEGRITY_FAILED: 多进程连接预算 {$required} 超出数据库容量 {$maxConnections}",
            );
        }
    }

    /**
     * 发行基线与实例装配分开判定：基线只允许干净宿主零插件启动；
     * 实例装配必须与权威安装账本逐项一致，仍禁止静默降级。
     *
     * @param array<string, mixed> $manifest
     * @param list<string>|null $expectedPlugins
     */
    private static function assertPluginSet(array $manifest, ?array $expectedPlugins): void
    {
        /** @var array<string, string> $versions */
        $versions = $manifest['plugin_versions'];
        $havePlugins = array_keys($versions);
        sort($havePlugins);
        $mode = $manifest['plugin_set_mode'];
        if ($mode === 'host_baseline' && $havePlugins !== []) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 干净宿主发行基线不得包含插件装配');
        }
        if ($expectedPlugins === null) {
            return;
        }
        $wantPlugins = array_values(array_unique(array_filter(
            $expectedPlugins,
            static fn(string $app): bool => $app !== '' && $app !== 'sandadmin',
        )));
        sort($wantPlugins);
        if ($mode === 'host_baseline') {
            if ($wantPlugins !== []) {
                throw new \RuntimeException(
                    'ASSEMBLY_INTEGRITY_FAILED: 当前制品是干净宿主发行基线，实例已安装插件；'
                    . '请先运行 tools/upgrade-assembly.sh 按实例插件账本重编并激活实例装配',
                );
            }
            return;
        }
        if ($wantPlugins !== $havePlugins) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 已声明插件集合与装配清单不一致，禁止静默降级');
        }
    }

    /** @param array<string, mixed> $manifest */
    private static function assertHostFiles(string $releaseReal, array $manifest, AssemblyVerification $verification): void
    {
        /** @var array<string, string> $digests */
        $digests = $manifest['host_file_sha256'];
        foreach ($digests as $path => $digest) {
            self::assertSafeRelative($path);
            if (preg_match('/^[a-f0-9]{64}$/', $digest) !== 1) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: host_file_sha256 摘要格式非法');
            }
        }
        if ($verification->serverRoot === null) {
            return;
        }
        if ($digests === [] && $verification->expectedBuildKind === 'compiled') {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: host_file_sha256 不能为空');
        }
        $rootReal = self::realServerRoot($verification->serverRoot);
        $assemblyRootReal = str_replace('\\', '/', dirname($releaseReal, 2));
        $assemblyPrefix = str_starts_with($assemblyRootReal, $rootReal . '/')
            ? substr($assemblyRootReal, strlen($rootReal) + 1)
            : null;
        $repoContract = dirname($rootReal) . '/contract/openapi.yaml';
        $embeddedContract = $rootReal . '/plugin/sandadmin/contract/openapi.yaml';
        $contractFile = is_file($repoContract) ? $repoContract : $embeddedContract;
        $expectedContractHash = $manifest['host_contract_sha256'] ?? null;
        if (!is_string($expectedContractHash)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配清单缺少宿主契约摘要');
        }
        $hostOverrides = self::normalizeHostContents($rootReal, $verification->hostFileContents);
        $contractHash = is_file($contractFile) ? SourceHash::hashFile($contractFile) : null;
        if ($contractHash === null && isset($hostOverrides['plugin/sandadmin/contract/openapi.yaml'])) {
            $contractHash = hash('sha256', $hostOverrides['plugin/sandadmin/contract/openapi.yaml']);
        }
        if ($contractHash === null || !hash_equals($expectedContractHash, $contractHash)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 宿主契约摘要与装配清单不一致');
        }
        foreach ($digests as $path => $expected) {
            if (isset($hostOverrides[$path])) {
                $actual = hash('sha256', $hostOverrides[$path]);
            } else {
                $file = self::verifyHostPath($rootReal, $path);
                $actual = SourceHash::hashFile($file);
            }
            if (!hash_equals($expected, $actual)) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 宿主文件摘要被篡改或不符：' . $path);
            }
        }

        /** @var array<string, string> $versions */
        $versions = $manifest['plugin_versions'];
        /** @var array<string, string> $packageDigests */
        $packageDigests = $manifest['plugin_manifest_sha256'];
        foreach ($versions as $app => $_version) {
            $manifestFile = self::verifyHostPath($rootReal, 'plugin/' . $app . '/manifest.json');
            $actualPackageHash = SourceHash::hashFile($manifestFile);
            if (!hash_equals($packageDigests[$app], $actualPackageHash)) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 插件包清单摘要与装配代次不一致：' . $app);
            }
        }

        self::assertGeneratedHostEquivalence($releaseReal, $rootReal, $digests, $manifest, $hostOverrides);
        $configRoots = ['config', 'plugin/sandadmin/config'];
        foreach (array_keys($versions) as $app) {
            $configRoots[] = 'plugin/' . $app . '/config';
        }
        foreach ($configRoots as $configRoot) {
            $dir = $rootReal . '/' . $configRoot;
            if (!is_dir($dir)) {
                continue;
            }
            if (is_link($dir)) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 配置目录禁止符号链接：' . $configRoot);
            }
            $prefixLen = strlen($rootReal) + 1;
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo) {
                    continue;
                }
                if ($file->isLink()) {
                    throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 配置文件禁止符号链接');
                }
                if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
                    continue;
                }
                $real = realpath($file->getPathname());
                if (!is_string($real)) {
                    throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 配置文件真实路径不可解析');
                }
                $relative = str_replace('\\', '/', substr(str_replace('\\', '/', $real), $prefixLen));
                if ($assemblyPrefix !== null && str_starts_with($relative, $assemblyPrefix . '/')) {
                    continue;
                }
                if (!isset($digests[$relative])) {
                    throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 存在未登记的宿主配置或路由入口：' . $relative);
                }
            }
        }
    }

    /**
     * 宿主契约生成物若参与运行，必须与装配成员同字节；不一致宁可拒启，也不许两套代次混跑。
     *
     * @param array<string, string> $digests
     * @param array<string, mixed> $manifest
     * @param array<string, string> $hostOverrides server 相对路径 => 冻结或待提交字节
     */
    private static function assertGeneratedHostEquivalence(
        string $releaseReal,
        string $rootReal,
        array $digests,
        array $manifest,
        array $hostOverrides = [],
    ): void {
        $sameBytes = [
            'plugin/sandadmin/config/route.generated.php' => 'host-route.generated.php',
            'plugin/sandadmin/config/plugin-routes.generated.json' => 'plugin-routes.json',
            'plugin/sandadmin/config/connection-budget.generated.json' => 'connection-budget.json',
            'plugin/sandadmin/src/Contract/Generated/PluginHttpInvoker.php' => 'PluginHttpInvoker.php',
            'plugin/sandadmin/src/Contract/Generated/PermissionRegistry.php' => 'PermissionRegistry.php',
            'plugin/sandadmin/src/Contract/Generated/McpToolRegistry.php' => 'McpToolRegistry.php',
            'plugin/sandadmin/src/Contract/Generated/ErrorCodeRegistry.php' => 'ErrorCodeRegistry.php',
            'plugin/sandadmin/resource/translations/zh_CN/error.php' => 'translations/zh_CN/error.php',
        ];
        /** @var array<string, string> $versions */
        $versions = $manifest['plugin_versions'];
        foreach (array_keys($versions) as $app) {
            $sameBytes['plugin/' . $app . '/config/route.generated.php'] = 'plugin-routes/' . $app . '/route.generated.php';
            $sameBytes['plugin/' . $app . '/config/route.php'] = 'plugin-routes/' . $app . '/route.php';
        }
        foreach ($sameBytes as $hostPath => $memberPath) {
            if (!isset($digests[$hostPath])) {
                continue;
            }
            $hostBytes = $hostOverrides[$hostPath] ?? @file_get_contents($rootReal . '/' . $hostPath);
            $memberBytes = @file_get_contents($releaseReal . '/' . $memberPath);
            if (!is_string($hostBytes) || !is_string($memberBytes) || !hash_equals(hash('sha256', $memberBytes), hash('sha256', $hostBytes))) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 宿主生成物与装配代次成员不一致：' . $hostPath);
            }
        }

        $sourceHash = $manifest['source_hash'] ?? null;
        if (!is_string($sourceHash)) {
            return;
        }
        foreach (array_keys($digests) as $path) {
            if (!str_ends_with($path, '.php') || (!str_contains($path, '/Generated/') && !str_ends_with($path, 'route.generated.php'))) {
                continue;
            }
            $raw = $hostOverrides[$path] ?? @file_get_contents($rootReal . '/' . $path);
            $observed = is_string($raw) ? SourceHash::parseHeader($raw) : null;
            if ($observed !== null && $observed !== $sourceHash) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 宿主生成物源哈希与装配代次不一致：' . $path);
            }
        }
    }

    /**
     * 把调用方提供的冻结/覆盖宿主字节统一规整为 server 相对路径键。
     *
     * @param array<string, string>|null $contents
     * @return array<string, string>
     */
    private static function normalizeHostContents(string $rootReal, ?array $contents): array
    {
        if ($contents === null) {
            return [];
        }
        $prefix = $rootReal . '/';
        $normalized = [];
        foreach ($contents as $path => $bytes) {
            $clean = str_replace('\\', '/', $path);
            if (str_starts_with($clean, $prefix)) {
                $clean = substr($clean, strlen($prefix));
            }
            $normalized[$clean] = $bytes;
        }

        return $normalized;
    }

    private static function realServerRoot(string $serverRoot): string
    {
        if (!is_dir($serverRoot) || is_link($serverRoot)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 宿主 server 根目录不存在或非法');
        }
        $real = realpath($serverRoot);
        if (!is_string($real)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 宿主 server 真实路径不可解析');
        }

        return str_replace('\\', '/', $real);
    }

    /** 返回 serverRoot 内经过真实路径确认的宿主文件绝对路径。 */
    private static function verifyHostPath(string $rootReal, string $relative): string
    {
        self::assertSafeRelative($relative);
        $path = $rootReal . '/' . $relative;
        if (!is_file($path) || is_link($path)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 宿主登记文件缺失或非法：' . $relative);
        }
        $real = realpath($path);
        if (!is_string($real)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 宿主登记文件真实路径不可解析：' . $relative);
        }
        $normalized = str_replace('\\', '/', $real);
        if ($normalized !== $path || !str_starts_with($normalized, $rootReal . '/')) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 宿主登记文件真实路径越界：' . $relative);
        }

        return $normalized;
    }
}
