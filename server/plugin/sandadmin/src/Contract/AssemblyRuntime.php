<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Contract;

use Sandadmin\Contract\Build\AssemblyVerification;
use support\AssemblyRuntimeStore;

/**
 * 当前 Worker 已验证的装配代次。启动期只挂载一次；路由、插件执行目录、
 * 错误文案、前端清单和健康上报都从这个进程级快照读取，不再各自读指针。
 */
final class AssemblyRuntime
{
    /**
     * @param array<string, mixed> $manifest
     * @param array<string, mixed> $pluginRoutes
     * @param array<string, mixed> $frontendManifest
     */
    private function __construct(
        public readonly string $assemblyRoot,
        public readonly string $releaseDir,
        public readonly array $manifest,
        public readonly array $pluginRoutes,
        public readonly array $frontendManifest,
    ) {
    }

    public static function mount(string $pointerFile, ?AssemblyVerification $verification = null): self
    {
        $manifest = GeneratedIntegrity::assertAssembly($pointerFile, $verification);
        $assemblyRoot = dirname($pointerFile);
        $releaseId = is_string($manifest['release_id'] ?? null) ? $manifest['release_id'] : '';
        if ($releaseId === '') {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配清单缺少 release_id');
        }
        $releaseDir = Build\AssemblyPublisher::releaseDir($assemblyRoot, $releaseId);
        $runtime = new self(
            assemblyRoot: $assemblyRoot,
            releaseDir: $releaseDir,
            manifest: $manifest,
            pluginRoutes: self::readJsonArtifact($releaseDir, 'plugin-routes.json'),
            frontendManifest: self::readJsonArtifact($releaseDir, 'frontend-manifest.json'),
        );

        AssemblyRuntimeStore::mount($runtime);

        return $runtime;
    }

    public static function current(): ?self
    {
        return AssemblyRuntimeStore::current();
    }

    /** 测试进程显式清理；生产 Worker 不调用，换代次靠进程重载。 */
    public static function resetForTest(): void
    {
        AssemblyRuntimeStore::resetForTest();
    }

    public function releaseId(): string
    {
        $releaseId = $this->manifest['release_id'] ?? '';

        return is_string($releaseId) ? $releaseId : '';
    }

    public function buildKind(): string
    {
        $kind = $this->manifest['build_kind'] ?? '';

        return is_string($kind) ? $kind : '';
    }

    /** @return list<string> */
    public function routeEntries(): array
    {
        $routes = $this->pluginRoutes['routes'] ?? [];
        if (!is_array($routes)) {
            return [];
        }
        $entries = [];
        foreach ($routes as $entry) {
            if (is_string($entry) && $entry !== '') {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /** @return array<string, mixed> */
    public function pluginRouteDocument(): array
    {
        return $this->pluginRoutes;
    }

    /** @return array<string, mixed> */
    public function frontendManifest(): array
    {
        return $this->frontendManifest;
    }

    public function artifactPath(string $relative): string
    {
        if ($relative === '' || str_contains($relative, '..') || str_starts_with($relative, '/')) {
            throw new \RuntimeException('装配成员路径非法');
        }

        return $this->releaseDir . '/' . $relative;
    }

    public function translationRoot(): string
    {
        return $this->releaseDir . '/translations';
    }

    /** @return array<string, mixed> */
    private static function readJsonArtifact(string $releaseDir, string $relative): array
    {
        $raw = @file_get_contents($releaseDir . '/' . $relative);
        if (!is_string($raw)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配成员不可读：' . $relative);
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配成员 JSON 非法：' . $relative);
        }

        $normalized = [];
        foreach ($decoded as $key => $value) {
            if (!is_string($key)) {
                throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 装配成员必须是 JSON 对象：' . $relative);
            }
            $normalized[$key] = $value;
        }

        return $normalized;
    }
}
