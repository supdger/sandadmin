<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Contract;

/**
 * 启动期产物完整性校验（fail-closed）：
 * 复算当前契约源哈希，与每个产物头部记录的源哈希比对；
 * 改过契约没重跑构建、装了带契约的插件没重新收集，都会在这里拒启。
 * 只比头部哈希，不重新生成——启动路径不做写操作。
 * 进程已固定到已提交代次时，产物摘要在固定时逐份核过，这里只核路由入口是否齐全。
 */
final class GeneratedIntegrity
{
    /**
     * @param list<string>|null $artifactFiles 覆盖校验清单（测试用）；默认六份产物
     * @param string|null $pluginRoot 插件根，须与契约生成时一致；缺省 <serverRoot>/plugin
     * @throws \RuntimeException 不一致即抛，调用方负责拒启
     */
    public static function assert(string $serverRoot, ?array $artifactFiles = null, ?string $pluginRoot = null): void
    {
        $generation = $artifactFiles === null ? HostGeneration::pinned() : null;
        if ($generation !== null) {
            self::assertGenerationRoutes($serverRoot, $generation);

            return;
        }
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
            // 契约面整体缺席（极简部署形态）：没有可比对的源，放行；
            // route.php 自身缺 require 时由路由加载报错
            return;
        }

        // server/ 独立部署没有上级源码仓契约。正常发布包带 server/plugin/sandadmin/contract/openapi.yaml
        // 精确副本，仍按同一份源哈希校验；副本也缺席时只校验产物完整性，跳过源码一致性。
        $expected = null;
        if ($hasContract) {
            $sources = SourceHash::sourcesOf($repoRoot, $serverRoot, $pluginRoot);
            $sources['contract/openapi.yaml'] = $contractFile;
            $expected = SourceHash::compute($sources);
        }

        $files = $artifactFiles ?? [
            $serverRoot . '/plugin/sandadmin/config/route.generated.php',
            $serverRoot . '/plugin/sandadmin/config/plugin-routes.generated.json',
            $serverRoot . '/plugin/sandadmin/src/Contract/Generated/PermissionRegistry.php',
            $serverRoot . '/plugin/sandadmin/src/Contract/Generated/McpToolRegistry.php',
            $serverRoot . '/plugin/sandadmin/src/Contract/Generated/ErrorCodeRegistry.php',
            $serverRoot . '/plugin/sandadmin/config/connection-budget.generated.json',
        ];
        foreach ($files as $file) {
            if (!is_file($file)) {
                throw new \RuntimeException("契约产物缺失：{$file}，请运行 php tools/contract-build");
            }
            $content = file_get_contents($file);
            $hash = $content === false ? null : SourceHash::parseHeader($content);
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

        // 清单是纯数据 JSON：装载点不允许 require 变量路径（TypePHP 门禁）
        foreach (self::routeEntries($serverRoot . '/plugin/sandadmin/config/plugin-routes.generated.json') as $entry) {
            if (!is_string($entry) || !is_file($serverRoot . '/' . $entry)) {
                throw new \RuntimeException(
                    '插件路由入口缺失：' . (is_string($entry) ? $entry : gettype($entry))
                    . '，请运行 php tools/contract-build 重新收集',
                );
            }
        }
    }

    private static function assertGenerationRoutes(string $serverRoot, HostGeneration $generation): void
    {
        $rel = 'server/plugin/sandadmin/config/plugin-routes.generated.json';
        $listFile = $generation->file($rel);
        if ($listFile === null) {
            throw new \RuntimeException("已提交契约代次 {$generation->releaseId} 缺少 {$rel}");
        }
        foreach (self::routeEntries($listFile) as $entry) {
            if (!is_string($entry)) {
                throw new \RuntimeException('插件路由入口缺失：' . gettype($entry));
            }
            // 插件目录整体不在，说明升级或卸载正停在替换途中；它此刻没有执行资格，不拦宿主启动
            if ($generation->routeFile($serverRoot, $entry) === null
                && !is_file($serverRoot . '/' . $entry)
                && is_dir(dirname($serverRoot . '/' . $entry, 2))) {
                throw new \RuntimeException("插件路由入口缺失：{$entry}，请运行 php tools/contract-build 重新收集");
            }
        }
    }

    /** @return array<array-key, mixed> */
    private static function routeEntries(string $listFile): array
    {
        $manifestRaw = file_get_contents($listFile);
        $manifest = $manifestRaw === false ? null : json_decode($manifestRaw, true);
        $entries = is_array($manifest) ? ($manifest['routes'] ?? null) : null;
        if (!is_array($entries)) {
            throw new \RuntimeException('plugin-routes.generated.json 的 routes 不是 list 结构');
        }

        return $entries;
    }
}
