<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra;

/**
 * 默认的 Composer 正式发包内核适配实现（模式 V 预留接口）。
 *
 * 探测顺序：
 * 1. 先检查 vendor/composer/installed.json 中登记的内核包或提供 Sandadmin\ 命名空间的包；
 * 2. 再检查 vendor/supdger/sandadmin-kernel 与 vendor/supdger/sandadmin 物理目录。
 *
 * 严格落实 D04：若检测到软链、Composer path 仓或本地 artifact 仓，给出明确违规原因。
 */
final class ComposerKernelAdapter implements KernelPackageAdapterInterface
{
    public const DEFAULT_PACKAGE_NAME = 'supdger/sandadmin-kernel';

    /** @var list<string> */
    private const CANDIDATE_PACKAGES = [
        self::DEFAULT_PACKAGE_NAME,
        'supdger/sandadmin',
    ];

    /** @var list<string> */
    private const FORBIDDEN_REPO_TYPES = ['path', 'artifact'];

    /** @param list<string> $candidatePackages */
    public function __construct(
        private readonly string $primaryPackageName = self::DEFAULT_PACKAGE_NAME,
        private readonly array $candidatePackages = self::CANDIDATE_PACKAGES,
    ) {
    }

    public function packageName(): string
    {
        return $this->primaryPackageName;
    }

    public function locateInHost(string $hostRoot): ?string
    {
        $normalizedHost = rtrim($hostRoot, '/\\');
        $vendorDir = $normalizedHost . '/vendor';
        if (!is_dir($vendorDir)) {
            return null;
        }

        $installedEntry = $this->findInstalledPackageEntry($normalizedHost);
        if ($installedEntry !== null) {
            $path = $this->resolveInstalledPackagePath($vendorDir, $installedEntry);
            if ($path !== null && (is_dir($path) || is_link($path))) {
                return $path;
            }
        }

        foreach ($this->candidatePackages as $package) {
            $candidate = $vendorDir . '/' . $package;
            if (!is_dir($candidate) && !is_link($candidate)) {
                continue;
            }
            if ($this->looksLikeKernelPackage($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    public function readVersion(string $hostRoot, string $packageRoot): string
    {
        $normalizedHost = rtrim($hostRoot, '/\\');
        $installedEntry = $this->findInstalledPackageEntry($normalizedHost);
        if ($installedEntry !== null) {
            $pretty = $installedEntry['pretty_version'] ?? null;
            if (is_string($pretty) && $pretty !== '') {
                return $pretty;
            }
            $version = $installedEntry['version'] ?? null;
            if (is_string($version) && $version !== '') {
                return $version;
            }
        }

        $composerJson = $this->readJsonFile($packageRoot . '/composer.json');
        if ($composerJson !== null && is_string($composerJson['version'] ?? null) && $composerJson['version'] !== '') {
            return $composerJson['version'];
        }

        $surface = $this->readJsonFile($packageRoot . '/contract/kernel-api-surface.json');
        if ($surface !== null && is_string($surface['kernel_api_version'] ?? null) && $surface['kernel_api_version'] !== '') {
            return $surface['kernel_api_version'];
        }

        return 'unknown';
    }

    public function violationReason(string $hostRoot, string $packageRoot): ?string
    {
        if (is_link($packageRoot)) {
            return '禁止通过软链或 Composer path 仓将未发包内核接入 vendor/';
        }

        $normalizedHost = rtrim($hostRoot, '/\\');
        $installedEntry = $this->findInstalledPackageEntry($normalizedHost);
        if ($installedEntry !== null) {
            foreach (['dist', 'source'] as $section) {
                $meta = $installedEntry[$section] ?? null;
                if (!is_array($meta)) {
                    continue;
                }
                $type = $meta['type'] ?? null;
                if (is_string($type) && in_array(strtolower($type), self::FORBIDDEN_REPO_TYPES, true)) {
                    return sprintf('禁止通过 Composer %s 仓将未发包内核安装进 vendor/', $type);
                }
            }
        }

        return null;
    }

    private function looksLikeKernelPackage(string $packageRoot): bool
    {
        return is_dir($packageRoot . '/src')
            || is_file($packageRoot . '/composer.json')
            || is_file($packageRoot . '/contract/kernel-api-surface.json');
    }

    /** @return array<string, mixed>|null */
    private function findInstalledPackageEntry(string $hostRoot): ?array
    {
        $installedFile = $hostRoot . '/vendor/composer/installed.json';
        $decoded = $this->readJsonFile($installedFile);
        if ($decoded === null) {
            return null;
        }

        $packages = isset($decoded['packages']) && is_array($decoded['packages'])
            ? $decoded['packages']
            : $decoded;

        foreach ($packages as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $name = $entry['name'] ?? null;
            if (is_string($name) && in_array($name, $this->candidatePackages, true)) {
                return $this->normalizeEntry($entry);
            }
            $autoload = $entry['autoload'] ?? null;
            if (is_array($autoload) && is_array($autoload['psr-4'] ?? null)) {
                if (array_key_exists('Sandadmin\\', $autoload['psr-4'])) {
                    return $this->normalizeEntry($entry);
                }
            }
        }

        return null;
    }

    /** @param array<string, mixed> $entry */
    private function resolveInstalledPackagePath(string $vendorDir, array $entry): ?string
    {
        $installPath = $entry['install-path'] ?? null;
        if (is_string($installPath) && $installPath !== '') {
            $combined = $vendorDir . '/composer/' . ltrim($installPath, '/\\');
            $canonical = realpath($combined);
            if (is_string($canonical) && !is_link($combined)) {
                return $canonical;
            }

            return $this->normalizeRelativeDots($combined);
        }

        $name = $entry['name'] ?? null;
        if (is_string($name) && $name !== '') {
            return $vendorDir . '/' . $name;
        }

        return null;
    }

    /**
     * @param array<mixed, mixed> $entry
     * @return array<string, mixed>
     */
    private function normalizeEntry(array $entry): array
    {
        $normalized = [];
        foreach ($entry as $key => $value) {
            if (is_string($key)) {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }

    /** @return array<string, mixed>|null */
    private function readJsonFile(string $file): ?array
    {
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }
        $raw = file_get_contents($file);
        if (!is_string($raw)) {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }

        return $this->normalizeEntry($decoded);
    }

    private function normalizeRelativeDots(string $path): string
    {
        $isAbsolute = str_starts_with($path, '/');
        $segments = explode('/', str_replace('\\', '/', $path));
        $stack = [];
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($stack);
                continue;
            }
            $stack[] = $segment;
        }

        return ($isAbsolute ? '/' : '') . implode('/', $stack);
    }
}
