<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Contract;

use Sandadmin\Contract\Build\AssemblyManifest;
use Sandadmin\Contract\Build\AssemblyPublisher;
use Sandadmin\Contract\Build\AssemblyVerification;
use Sandadmin\Infra\AssemblyConfig;
use Sandadmin\Infra\AssemblySnapshot;

/**
 * 启动期产物完整性校验（fail-closed）：
 * 复算当前契约源哈希，与全部生成产物头部记录的源哈希比对，
 * 并校验静态插件调用器、错误翻译包、插件路由表及不可变 assembly 清单摘要；
 * 任一成员缺失或摘要异常直接拒启。启动路径不做写操作。
 */
final class GeneratedIntegrity
{
    /**
     * @param list<string>|null $artifactFiles 覆盖校验清单（测试用）；默认全量核心产物
     * @throws \RuntimeException 不一致即抛，调用方负责拒启
     */
    public static function assert(string $serverRoot, ?array $artifactFiles = null): void
    {
        $repoRoot = dirname($serverRoot);
        $repoContractFile = $repoRoot . '/contract/openapi.yaml';
        $embeddedContractFile = $serverRoot . '/plugin/sandadmin/contract/openapi.yaml';
        $contractFile = is_file($repoContractFile) ? $repoContractFile : $embeddedContractFile;
        $hasContract = is_file($contractFile);
        $routeTable = $serverRoot . '/plugin/sandadmin/config/route.generated.php';

        if (!is_file($routeTable)) {
            if ($hasContract) {
                throw new \RuntimeException(
                    'server/plugin/sandadmin/config/route.generated.php 缺失，请先运行 php tools/contract-build',
                );
            }
            return;
        }

        $expected = null;
        if ($hasContract) {
            $managedPlugins = null;
            $runtime = AssemblyRuntime::current();
            if ($runtime !== null) {
                $versions = $runtime->manifest['plugin_versions'] ?? [];
                if (!is_array($versions)) {
                    throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配清单插件版本表非法');
                }
                $managedPlugins = [];
                foreach (array_keys($versions) as $app) {
                    if (!is_string($app)) {
                        throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配清单插件名非法');
                    }
                    $managedPlugins[] = $app;
                }
            }
            $sources = SourceHash::sourcesOf($repoRoot, $serverRoot, $managedPlugins);
            $sources['contract/openapi.yaml'] = $contractFile;
            $expected = SourceHash::compute($sources);
        }

        $snapshot = AssemblyConfig::snapshot();
        $checkFull = $artifactFiles === null;
        $files = $artifactFiles ?? [
            $serverRoot . '/plugin/sandadmin/config/route.generated.php',
            $serverRoot . '/plugin/sandadmin/config/plugin-routes.generated.json',
            $serverRoot . '/plugin/sandadmin/src/Contract/Generated/PluginHttpInvoker.php',
            $serverRoot . '/plugin/sandadmin/config/connection-budget.generated.json',
            $serverRoot . '/plugin/sandadmin/src/Contract/Generated/PermissionRegistry.php',
            $serverRoot . '/plugin/sandadmin/src/Contract/Generated/McpToolRegistry.php',
            $serverRoot . '/plugin/sandadmin/src/Contract/Generated/ErrorCodeRegistry.php',
            $serverRoot . '/plugin/sandadmin/resource/translations/zh_CN/error.php',
        ];
        foreach ($files as $file) {
            self::assertFileSourceHash($file, $expected, $snapshot);
        }

        $listFile = $serverRoot . '/plugin/sandadmin/config/plugin-routes.generated.json';
        $manifestRaw = self::readArtifactBytes($listFile, $snapshot);
        $manifest = $manifestRaw === null ? null : json_decode($manifestRaw, true);
        if (!is_array($manifest)) {
            throw new \RuntimeException('plugin-routes.generated.json 解析失败');
        }
        $entries = $manifest['routes'] ?? null;
        if (!is_array($entries)) {
            throw new \RuntimeException('plugin-routes.generated.json 的 routes 不是 list 结构');
        }
        foreach ($entries as $entry) {
            if (!is_string($entry) || (self::readArtifactBytes($serverRoot . '/' . $entry, $snapshot) === null && !is_file($serverRoot . '/' . $entry))) {
                throw new \RuntimeException(
                    '插件路由入口缺失：' . (is_string($entry) ? $entry : gettype($entry))
                    . '，请运行 php tools/contract-build 重新收集',
                );
            }
            if ($checkFull && $entry !== 'plugin/sandadmin/config/route.php') {
                self::assertFileSourceHash($serverRoot . '/' . $entry, $expected, $snapshot);
                $generatedRoute = dirname($serverRoot . '/' . $entry) . '/route.generated.php';
                self::assertFileSourceHash($generatedRoute, $expected, $snapshot);
            }
        }

        if ($checkFull) {
            $invokerFile = $serverRoot . '/plugin/sandadmin/src/Contract/Generated/PluginHttpInvoker.php';
            $invokerRaw = self::readArtifactBytes($invokerFile, $snapshot);
            if ($invokerRaw === null) {
                throw new \RuntimeException('静态插件调用器不可读：' . $invokerFile);
            }
            $bindings = $manifest['bindings'] ?? [];
            if (!is_array($bindings)) {
                throw new \RuntimeException('plugin-routes.generated.json 的 bindings 不是 list 结构');
            }
            $routeHandlers = [];
            foreach ($bindings as $binding) {
                if (is_array($binding) && isset($binding['handler']) && is_string($binding['handler'])) {
                    $routeHandlers[$binding['handler']] = true;
                }
            }
            $expectedHandlers = array_keys($routeHandlers);
            sort($expectedHandlers);
            if ($expectedHandlers !== AssemblyManifest::parseInvokerHandlers($invokerRaw)) {
                throw new \RuntimeException('静态插件调用器与 plugin-routes.generated.json 绑定不一致');
            }
        }
    }

    /**
     * 对统一指针 current.json 指向的不可变 assembly 代次执行全量校验（fail-closed）。
     * @return array<string, mixed>
     */
    public static function assertAssembly(
        string $pointerFile,
        ?AssemblyVerification $verification = null,
    ): array {
        $pointer = AssemblyPublisher::readPointer($pointerFile);
        if ($pointer === null) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配激活指针缺失：' . $pointerFile);
        }

        $assemblyRoot = dirname($pointerFile);
        $releaseDir = AssemblyPublisher::releaseDirFromPointer($assemblyRoot, $pointer);
        $manifestPath = $releaseDir . '/' . AssemblyManifest::MANIFEST_FILE;
        if (!is_file($manifestPath) || is_link($manifestPath)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 激活代次缺少装配清单：' . $manifestPath);
        }
        $observedHash = SourceHash::hashFile($manifestPath);
        if (!hash_equals($pointer['manifest_sha256'], $observedHash)) {
            throw new \RuntimeException(
                "ASSEMBLY_INTEGRITY_FAILED: 装配清单摘要与指针不一致（期望 {$pointer['manifest_sha256']}，观测 {$observedHash}）",
            );
        }

        $manifest = AssemblyManifest::verifyDirectory($releaseDir, $verification);
        if (($manifest['release_id'] ?? null) !== $pointer['release_id']) {
            throw new \RuntimeException('ASSEMBLY_MISMATCH: 激活指针 release_id 与装配清单不一致');
        }

        return $manifest;
    }

    private static function assertFileSourceHash(string $file, ?string $expected, ?AssemblySnapshot $snapshot = null): void
    {
        $content = self::readArtifactBytes($file, $snapshot);
        if ($content === null) {
            throw new \RuntimeException("契约产物缺失：{$file}，请运行 php tools/contract-build");
        }
        $hash = SourceHash::parseHeader($content);
        if ($hash === null) {
            throw new \RuntimeException("契约产物缺少源哈希头：{$file}");
        }
        if ($expected !== null && $hash !== $expected) {
            throw new \RuntimeException(
                "契约产物与源不一致：{$file}（产物头 sha256:{$hash}，当前源 sha256:{$expected}）。"
                . '改了契约或装了带契约的插件后必须重跑 php tools/contract-build',
            );
        }
    }

    private static function readArtifactBytes(string $file, ?AssemblySnapshot $snapshot): ?string
    {
        if ($snapshot !== null) {
            $frozen = $snapshot->content($file);
            if ($frozen !== null) {
                return $frozen;
            }
            $real = realpath($file);
            if (is_string($real)) {
                $frozenReal = $snapshot->content($real);
                if ($frozenReal !== null) {
                    return $frozenReal;
                }
            }
        }
        if (!is_file($file)) {
            return null;
        }
        $content = file_get_contents($file);

        return is_string($content) ? $content : null;
    }
}
