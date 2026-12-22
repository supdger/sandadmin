<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra;

/**
 * Composer 正式发包内核适配实现（模式 V）。
 *
 * D04 采取 fail-closed 口径：只有宿主 composer.json 明确依赖指定官方包、
 * composer.lock 与 vendor/composer/installed.json 均有同版本锁定/安装记录、
 * 安装路径真实约束在受信任 vendor/ 根内、Composer 自动加载来源指向同一目录，
 * 才允许按 vendor 模式启动。任何未登记目录或冒名 Sandadmin\ 映射都只用于
 * 识别风险并拒绝启动，绝不作为可用内核放行。
 */
final class ComposerKernelAdapter implements KernelPackageAdapterInterface
{
    public const DEFAULT_PACKAGE_NAME = 'supdger/sandadmin-kernel';

    /** @var list<string> */
    private const CANDIDATE_PACKAGES = [
        self::DEFAULT_PACKAGE_NAME,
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
        $normalizedHost = rtrim(str_replace('\\', '/', $hostRoot), '/');
        $vendorDir = $normalizedHost . '/vendor';
        if (!is_dir($vendorDir)) {
            return null;
        }

        $installedEntry = $this->findInstalledPackageEntry($normalizedHost);
        if ($installedEntry !== null) {
            return $this->resolveInstalledPackagePath($vendorDir, $installedEntry);
        }

        $impostorEntry = $this->findUnauthorizedSandadminPackageEntry($normalizedHost);
        if ($impostorEntry !== null) {
            return $this->resolveInstalledPackagePath($vendorDir, $impostorEntry);
        }

        foreach ($this->candidatePackages as $package) {
            $candidate = $vendorDir . '/' . $package;
            if (is_dir($candidate) || is_link($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    public function readVersion(string $hostRoot, string $packageRoot): string
    {
        $normalizedHost = rtrim(str_replace('\\', '/', $hostRoot), '/');
        $installedEntry = $this->findInstalledPackageEntry($normalizedHost) ?? $this->findUnauthorizedSandadminPackageEntry($normalizedHost);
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
        $normalizedHost = rtrim(str_replace('\\', '/', $hostRoot), '/');
        $vendorDir = $normalizedHost . '/vendor';
        $vendorReal = realpath($vendorDir);
        if (!is_string($vendorReal)) {
            return 'vendor/ 目录不存在或不可读，无法证明内核来自正式 Composer 发包';
        }
        $vendorReal = rtrim(str_replace('\\', '/', $vendorReal), '/');

        if ($this->findUnauthorizedSandadminPackageEntry($normalizedHost) !== null) {
            return '检测到非指定官方内核包登记或冒名 Sandadmin\\ 命名空间映射';
        }

        $installedEntry = $this->findInstalledPackageEntry($normalizedHost);
        if ($installedEntry === null) {
            return 'vendor/composer/installed.json 缺少指定官方内核包安装记录';
        }

        $packageName = $installedEntry['name'] ?? null;
        if (!is_string($packageName) || !in_array($packageName, $this->candidatePackages, true)) {
            return 'installed.json 中的内核包名不在指定官方包白名单内';
        }

        $hostComposer = $this->readJsonFile($normalizedHost . '/composer.json');
        if ($hostComposer === null) {
            return '宿主 composer.json 缺失或 JSON 损坏，无法核验正式依赖声明';
        }
        $require = $hostComposer['require'] ?? null;
        $constraint = is_array($require) ? ($require[$packageName] ?? null) : null;
        if (!is_string($constraint) || trim($constraint) === '') {
            return '宿主 composer.json 未在 require 中声明指定官方内核包，vendor 模式拒启';
        }
        if ($this->hasForbiddenComposerRepository($hostComposer)) {
            return '宿主 Composer 仓库配置包含 path 或 artifact 仓，不能证明 vendor 内核来自正式 Packagist 发包';
        }

        $lockPackage = $this->findLockedPackage($normalizedHost, $packageName);
        if ($lockPackage === null) {
            return 'composer.lock 缺少指定官方内核包锁定记录';
        }
        $lockedVersion = $lockPackage['version'] ?? null;
        $installedVersion = $installedEntry['version'] ?? null;
        if (!is_string($lockedVersion) || !is_string($installedVersion) || !hash_equals($lockedVersion, $installedVersion)) {
            return 'composer.lock 锁定版本与 installed.json 安装版本不一致';
        }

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
        $dist = $installedEntry['dist'] ?? null;
        $distType = is_array($dist) ? ($dist['type'] ?? null) : null;
        if ($distType !== 'zip') {
            return '正式发包内核必须具有 Composer zip dist 安装记录';
        }

        $packageReal = realpath($packageRoot);
        if (!is_string($packageReal)) {
            return 'vendor 内核真实路径不存在或不可读';
        }
        $packageReal = rtrim(str_replace('\\', '/', $packageReal), '/');
        if (!$this->isWithin($vendorReal, $packageReal) || $this->hasEscapingSymlink($vendorDir, $vendorReal, $packageRoot)) {
            return 'vendor 内核路径经符号链接或相对路径逃逸出受信任 vendor/ 根';
        }

        $expectedInstallPath = $this->canonicalInstallPath($vendorDir, $installedEntry);
        if ($expectedInstallPath === null) {
            return 'installed.json 的 install-path 缺失、越界或指向不存在路径';
        }
        if (!$this->isWithin($vendorReal, $expectedInstallPath) || !hash_equals($expectedInstallPath, $packageReal)) {
            return 'installed.json 安装记录与实际 vendor 内核路径不一致';
        }

        $packageComposer = $this->readJsonFile($packageReal . '/composer.json');
        if (($packageComposer['name'] ?? null) !== $packageName) {
            return 'vendor 内核包内 composer.json 包名与正式安装记录不一致';
        }

        $autoloadReason = $this->autoloadViolation($vendorDir, $vendorReal, $packageReal, $installedEntry);
        if ($autoloadReason !== null) {
            return $autoloadReason;
        }

        if (!is_file($packageReal . '/src/Infra/KernelPaths.php')) {
            return 'vendor 内核缺少 Sandadmin\\Infra\\KernelPaths 类源文件，无法证明实际类加载来源';
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function findInstalledPackageEntry(string $hostRoot): ?array
    {
        foreach ($this->installedPackages($hostRoot) as $entry) {
            $name = $entry['name'] ?? null;
            if (is_string($name) && in_array($name, $this->candidatePackages, true)) {
                return $entry;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function findUnauthorizedSandadminPackageEntry(string $hostRoot): ?array
    {
        foreach ($this->installedPackages($hostRoot) as $entry) {
            $name = $entry['name'] ?? null;
            if (is_string($name) && in_array($name, $this->candidatePackages, true)) {
                continue;
            }
            $autoload = $entry['autoload'] ?? null;
            if (is_array($autoload) && is_array($autoload['psr-4'] ?? null) && array_key_exists('Sandadmin\\', $autoload['psr-4'])) {
                return $entry;
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    private function installedPackages(string $hostRoot): array
    {
        $decoded = $this->readJsonFile($hostRoot . '/vendor/composer/installed.json');
        if ($decoded === null) {
            return [];
        }
        $packages = isset($decoded['packages']) && is_array($decoded['packages']) ? $decoded['packages'] : $decoded;
        $result = [];
        foreach ($packages as $entry) {
            if (is_array($entry)) {
                $result[] = $this->normalizeEntry($entry);
            }
        }

        return $result;
    }

    /** @param array<string, mixed> $hostComposer */
    private function hasForbiddenComposerRepository(array $hostComposer): bool
    {
        $repositories = $hostComposer['repositories'] ?? null;
        if (!is_array($repositories)) {
            return false;
        }
        foreach ($repositories as $repository) {
            if (!is_array($repository)) {
                continue;
            }
            $type = $repository['type'] ?? null;
            if (is_string($type) && in_array(strtolower($type), self::FORBIDDEN_REPO_TYPES, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed>|null */
    private function findLockedPackage(string $hostRoot, string $packageName): ?array
    {
        $lock = $this->readJsonFile($hostRoot . '/composer.lock');
        if ($lock === null || !is_array($lock['packages'] ?? null)) {
            return null;
        }
        foreach ($lock['packages'] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $normalized = $this->normalizeEntry($entry);
            if (($normalized['name'] ?? null) === $packageName) {
                return $normalized;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $entry */
    private function resolveInstalledPackagePath(string $vendorDir, array $entry): ?string
    {
        $installPath = $entry['install-path'] ?? null;
        if (is_string($installPath) && $installPath !== '') {
            return $this->normalizeRelativeDots($vendorDir . '/composer/' . ltrim($installPath, '/\\'));
        }

        $name = $entry['name'] ?? null;
        if (is_string($name) && $name !== '') {
            return $vendorDir . '/' . $name;
        }

        return null;
    }

    /** @param array<string, mixed> $entry */
    private function canonicalInstallPath(string $vendorDir, array $entry): ?string
    {
        $path = $this->resolveInstalledPackagePath($vendorDir, $entry);
        if ($path === null) {
            return null;
        }
        $real = realpath($path);
        if (!is_string($real)) {
            return null;
        }

        return rtrim(str_replace('\\', '/', $real), '/');
    }

    /**
     * @param array<string, mixed> $installedEntry
     */
    private function autoloadViolation(string $vendorDir, string $vendorReal, string $packageReal, array $installedEntry): ?string
    {
        $autoload = $installedEntry['autoload'] ?? null;
        $psr4 = is_array($autoload) && is_array($autoload['psr-4'] ?? null) ? $autoload['psr-4'] : null;
        $mapped = is_array($psr4) ? ($psr4['Sandadmin\\'] ?? null) : null;
        if (!is_string($mapped) && !is_array($mapped)) {
            return '正式内核安装记录缺少 Sandadmin\\ PSR-4 自动加载映射';
        }
        $mappedList = is_string($mapped) ? [$mapped] : $mapped;
        $mapsToSrc = false;
        foreach ($mappedList as $relative) {
            if (!is_string($relative)) {
                continue;
            }
            $normalized = trim(str_replace('\\', '/', $relative), '/');
            if ($normalized === 'src') {
                $mapsToSrc = true;
            }
        }
        if (!$mapsToSrc) {
            return '正式内核 Sandadmin\\ PSR-4 映射必须指向包内 src/ 目录';
        }

        $autoloadFile = $vendorDir . '/composer/autoload_psr4.php';
        if (!is_file($autoloadFile) || !is_readable($autoloadFile)) {
            return '缺少 vendor/composer/autoload_psr4.php，无法核验实际类加载来源';
        }
        $rawAutoload = file_get_contents($autoloadFile);
        if (!is_string($rawAutoload)) {
            return 'vendor/composer/autoload_psr4.php 不可读，无法核验实际类加载来源';
        }
        $keyNeedle = "'Sandadmin" . str_repeat('\\', 2) . "'";
        $keyPosition = strpos($rawAutoload, $keyNeedle);
        if ($keyPosition === false) {
            return 'vendor/composer/autoload_psr4.php 缺少 Sandadmin\\ 实际加载映射';
        }
        $mappingSlice = substr($rawAutoload, $keyPosition, 800);
        if (preg_match('/\$vendorDir\s*\.\s*\'([^\']+)\'/', $mappingSlice, $match) !== 1) {
            return 'vendor/composer/autoload_psr4.php 的 Sandadmin\\ 映射不是 vendor 内静态路径';
        }
        $real = realpath($vendorDir . '/' . ltrim($match[1], '/'));
        $expectedSrc = $packageReal . '/src';
        if (is_string($real) && hash_equals(rtrim(str_replace('\\', '/', $real), '/'), $expectedSrc)) {
            return null;
        }

        return 'Composer 实际 Sandadmin\\ 类加载路径与正式内核包 src/ 不一致';
    }

    private function isWithin(string $root, string $path): bool
    {
        return $path === $root || str_starts_with($path, rtrim($root, '/') . '/');
    }

    private function hasEscapingSymlink(string $vendorDir, string $vendorReal, string $packageRoot): bool
    {
        $relative = substr(str_replace('\\', '/', $packageRoot), strlen(rtrim(str_replace('\\', '/', $vendorDir), '/')));
        $cursor = rtrim(str_replace('\\', '/', $vendorDir), '/');
        foreach (array_filter(explode('/', $relative), static fn (string $part): bool => $part !== '') as $part) {
            $cursor .= '/' . $part;
            if (!is_link($cursor)) {
                continue;
            }
            $resolved = realpath($cursor);
            if (!is_string($resolved) || !$this->isWithin($vendorReal, rtrim(str_replace('\\', '/', $resolved), '/'))) {
                return true;
            }
        }

        return false;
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
