<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Contract\Build;

use Sandadmin\Contract\SourceHash;

/**
 * 不可变装配清单模型与全量产物摘要校验（fail-closed）。
 *
 * @phpstan-type ManifestPayload array{contract_version: string, release_id: string, kernel_version: string, kernel_api_version: string, generator_version: string, host_contract_sha256: string, plugin_set_sha256: string, plugin_versions: array<string, string>, plugin_manifest_sha256: array<string, string>, source_hash: string, artifact_paths: list<string>, artifact_sha256: array<string, string>, build_kind: string, signature?: string}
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
    ];

    /**
     * 对清单核心载荷计算 HMAC-SHA256 签名（排除 signature 字段自身）。
     * @param array<string, mixed> $payload
     */
    public static function signPayload(array $payload, string $secret): string
    {
        unset($payload['signature']);
        $canonical = self::encodeJson($payload);

        return hash_hmac('sha256', $canonical, $secret);
    }

    /**
     * 编码规范化 JSON（确定性键序与 UTF-8 输出）。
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
     * @param list<string>|null $expectedPlugins 若非空，校验清单不得静默降级为缺插件模式
     * @return array<string, mixed>
     */
    public static function verifyDirectory(
        string $releaseDir,
        ?string $signingSecret = null,
        ?array $expectedPlugins = null,
        bool $requireSignature = false,
    ): array {
        if (!is_dir($releaseDir)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配代次目录不存在：' . $releaseDir);
        }

        $manifestPath = $releaseDir . '/' . self::MANIFEST_FILE;
        if (!is_file($manifestPath)) {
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
        $sortedPaths = $artifactPaths;
        sort($sortedPaths);
        if ($hashKeys !== $sortedPaths) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: artifact_paths 与 artifact_sha256 键集合不一致');
        }

        foreach ($artifactHashes as $rel => $expectedHash) {
            self::assertSafeRelative($rel);
            $fullPath = $releaseDir . '/' . $rel;
            if (!is_file($fullPath)) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配成员文件缺失：' . $rel);
            }
            $digest = SourceHash::hashFile($fullPath);
            if (!hash_equals($expectedHash, $digest)) {
                throw new \RuntimeException(
                    "ASSEMBLY_INTEGRITY_FAILED: 成员摘要不一致：{$rel}（期望 {$expectedHash}，观测 {$digest}）",
                );
            }
        }

        self::assertNoExtraPhp($releaseDir, $artifactPaths);
        self::assertInvokerMatchesRoutes($releaseDir);

        if ($expectedPlugins !== null) {
            $wantPlugins = array_values(array_unique(array_filter(
                $expectedPlugins,
                static fn(string $app): bool => $app !== '' && $app !== 'sandadmin',
            )));
            sort($wantPlugins);
            /** @var array<string, string> $versions */
            $versions = $manifest['plugin_versions'];
            $havePlugins = array_keys($versions);
            sort($havePlugins);
            if ($wantPlugins !== $havePlugins) {
                throw new \RuntimeException(
                    'ASSEMBLY_INTEGRITY_FAILED: 已声明插件集合与装配清单不一致，禁止静默降级',
                );
            }
        }

        $signature = $manifest['signature'] ?? null;
        if ($requireSignature && (!is_string($signature) || $signature === '')) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配清单缺少必需签名');
        }
        if ($signingSecret !== null && $signingSecret !== '') {
            if (!is_string($signature) || $signature === '') {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配清单未签名');
            }
            $expectedSig = self::signPayload($manifest, $signingSecret);
            if (!hash_equals($expectedSig, $signature)) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配清单签名校验未通过');
            }
        }

        return $manifest;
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
            'source_hash',
            'build_kind',
        ];
        foreach ($stringFields as $field) {
            if (!isset($manifest[$field]) || !is_string($manifest[$field]) || $manifest[$field] === '') {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配清单缺少有效字段：' . $field);
            }
        }
        foreach (['plugin_versions', 'plugin_manifest_sha256', 'artifact_sha256'] as $mapField) {
            if (!isset($manifest[$mapField]) || !is_array($manifest[$mapField])) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配清单字段非映射：' . $mapField);
            }
            foreach ($manifest[$mapField] as $key => $item) {
                if (!is_string($key) || !is_string($item)) {
                    throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配清单映射项类型非法：' . $mapField);
                }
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
    }

    /**
     * 防止路径穿越或绝对路径伪装成员文件。
     */
    private static function assertSafeRelative(string $relative): void
    {
        if ($relative === '' || str_starts_with($relative, '/') || str_contains($relative, '..')) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 非法成员路径：' . $relative);
        }
    }

    /**
     * 扫描代次目录，拒绝出现任何未登记在 artifact_paths 中的额外 PHP 执行载荷。
     * @param list<string> $artifactPaths
     */
    private static function assertNoExtraPhp(string $releaseDir, array $artifactPaths): void
    {
        $allowed = array_fill_keys($artifactPaths, true);
        $prefixLen = strlen(rtrim($releaseDir, '/')) + 1;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($releaseDir, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), $prefixLen));
            if ($relative === self::MANIFEST_FILE) {
                continue;
            }
            if (str_ends_with(strtolower($relative), '.php') && !isset($allowed[$relative])) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 发现未登记的额外 PHP 执行载荷：' . $relative);
            }
        }
    }

    /**
     * 校验静态 PluginHttpInvoker.php 与 plugin-routes.json 的 bindings 处理器集合完全一致。
     */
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

        $invokerHandlers = self::parseInvokerHandlers($invokerRaw);
        if ($expectedHandlers !== $invokerHandlers) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 静态调用器与插件路由绑定不一致');
        }
    }
}
