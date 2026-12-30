<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra;

use Composer\Autoload\ClassLoader;
use Sandadmin\Bootstrap\KernelLocationGuard;

/**
 * Composer 正式发包内核适配实现（模式 V）。
 *
 * 只核验来源，不决定 vendor 模式是否开放（见 KernelPaths）：composer.json、
 * composer.lock、installed.json 须指向同一官方发行，且运行时类文件都落在该包目录。
 * 未登记目录或冒名 Sandadmin\ 映射也会被定位出来，仅用于报告并拒启。
 */
final class ComposerKernelAdapter implements KernelPackageAdapterInterface
{
    public const DEFAULT_PACKAGE_NAME = 'supdger/sandadmin-kernel';

    private const OFFICIAL_SOURCE_URL = 'https://github.com/' . self::DEFAULT_PACKAGE_NAME . '.git';
    private const OFFICIAL_DIST_PREFIX = 'https://api.github.com/repos/' . self::DEFAULT_PACKAGE_NAME . '/zipball/';
    private const PACKAGIST_NOTIFICATION_URL = 'https://packagist.org/downloads/';

    /** @var list<string> */
    private const PACKAGIST_REPOSITORY_URLS = ['https://repo.packagist.org', 'https://packagist.org'];

    /** @var list<string> Composer 计算 content-hash 时纳入的 composer.json 字段 */
    private const CONTENT_HASH_KEYS = [
        'name', 'version', 'require', 'require-dev', 'conflict', 'replace', 'provide',
        'minimum-stability', 'prefer-stable', 'repositories', 'extra',
    ];

    /** @var list<class-string> 决定内核落位与装配校验结果的类 */
    private const KEY_CLASSES = [
        KernelPaths::class,
        self::class,
        KernelLocationGuard::class,
        AssemblyIntegrityGuard::class,
        AssemblyConfig::class,
        BuildKind::class,
    ];

    public function packageName(): string
    {
        return self::DEFAULT_PACKAGE_NAME;
    }

    public function locateInHost(string $hostRoot): ?string
    {
        $normalizedHost = rtrim(str_replace('\\', '/', $hostRoot), '/');
        $vendorDir = $normalizedHost . '/vendor';
        if (!is_dir($vendorDir)) {
            return null;
        }

        $entry = $this->findInstalledPackageEntry($normalizedHost) ?? $this->findImpostorPackageEntry($normalizedHost);
        if ($entry !== null) {
            // 安装路径缺失时只报出登记文件位置，不按包名猜目录；violationReason 随后拒启。
            return $this->installPath($vendorDir, $entry) ?? $vendorDir . '/composer/installed.json';
        }

        $candidate = $vendorDir . '/' . self::DEFAULT_PACKAGE_NAME;

        return is_dir($candidate) || is_link($candidate) ? $candidate : null;
    }

    public function readVersion(string $hostRoot, string $packageRoot): string
    {
        $normalizedHost = rtrim(str_replace('\\', '/', $hostRoot), '/');
        $installedEntry = $this->findInstalledPackageEntry($normalizedHost) ?? $this->findImpostorPackageEntry($normalizedHost);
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

        if ($this->findImpostorPackageEntry($normalizedHost) !== null) {
            return '检测到非指定官方内核包登记或冒名 Sandadmin\\ 命名空间映射';
        }

        $installedEntry = $this->findInstalledPackageEntry($normalizedHost);
        if ($installedEntry === null) {
            return 'vendor/composer/installed.json 缺少指定官方内核包安装记录';
        }

        $expectedPath = $this->installPath($vendorDir, $installedEntry);
        if ($expectedPath === null) {
            return 'installed.json 的 install-path 缺失或非法，拒绝推断内核安装路径';
        }

        $sourceReason = $this->sourceViolation($normalizedHost, $installedEntry);
        if ($sourceReason !== null) {
            return $sourceReason;
        }

        $packageReal = realpath($packageRoot);
        if (!is_string($packageReal)) {
            return 'vendor 内核真实路径不存在或不可读';
        }
        $packageReal = rtrim(str_replace('\\', '/', $packageReal), '/');
        if (!$this->isWithin($vendorReal, $packageReal) || $this->hasEscapingSymlink($vendorDir, $vendorReal, $packageRoot)) {
            return 'vendor 内核路径经符号链接或相对路径逃逸出受信任 vendor/ 根';
        }
        if (realpath($expectedPath) !== realpath($packageRoot) || $packageReal !== $vendorReal . '/' . self::DEFAULT_PACKAGE_NAME) {
            return 'installed.json 安装记录与实际 vendor 内核路径不一致';
        }

        $packageComposer = $this->readJsonFile($packageReal . '/composer.json');
        if (($packageComposer['name'] ?? null) !== self::DEFAULT_PACKAGE_NAME) {
            return 'vendor 内核包内 composer.json 包名与正式安装记录不一致';
        }
        if (realpath($packageReal . '/config') !== $packageReal . '/config') {
            return 'vendor 内核 config/ 真实路径不在正式包目录内';
        }

        return $this->loadedClassViolation($vendorReal, $packageReal);
    }

    /**
     * 三份 Composer 记录必须指向同一个 Packagist 官方发行。
     *
     * @param array<string, mixed> $installedEntry
     */
    private function sourceViolation(string $hostRoot, array $installedEntry): ?string
    {
        $hostComposer = $this->readJsonFile($hostRoot . '/composer.json');
        if ($hostComposer === null) {
            return '宿主 composer.json 缺失或 JSON 损坏，无法核验正式依赖声明';
        }
        $require = $hostComposer['require'] ?? null;
        $constraint = is_array($require) ? ($require[self::DEFAULT_PACKAGE_NAME] ?? null) : null;
        if (!is_string($constraint) || trim($constraint) === '') {
            return '宿主 composer.json 未在 require 中声明指定官方内核包，vendor 模式拒启';
        }
        $repositoryReason = $this->repositoryViolation($hostComposer);
        if ($repositoryReason !== null) {
            return $repositoryReason;
        }

        $lock = $this->readJsonFile($hostRoot . '/composer.lock');
        $lockedEntry = $lock === null ? null : $this->findLockedPackage($lock);
        if ($lock === null || $lockedEntry === null) {
            return 'composer.lock 缺少指定官方内核包锁定记录';
        }
        if (($lock['content-hash'] ?? null) !== $this->contentHash($hostComposer)) {
            return 'composer.lock 的 content-hash 与宿主 composer.json 不一致';
        }

        foreach (['composer.lock' => $lockedEntry, 'installed.json' => $installedEntry] as $label => $entry) {
            $releaseReason = $this->releaseViolation($entry);
            if ($releaseReason !== null) {
                return $label . ' ' . $releaseReason;
            }
        }
        if ($lockedEntry['version'] !== $installedEntry['version']) {
            return 'composer.lock 锁定版本与 installed.json 安装版本不一致';
        }
        if ($lockedEntry['dist'] !== $installedEntry['dist'] || $lockedEntry['source'] !== $installedEntry['source']) {
            return 'composer.lock 与 installed.json 的发行来源不一致';
        }
        if (($installedEntry['installation-source'] ?? null) !== 'dist') {
            return 'installed.json 未记录内核以 dist 发行包安装';
        }

        return null;
    }

    /** @param array<string, mixed> $entry */
    private function releaseViolation(array $entry): ?string
    {
        $version = $entry['version'] ?? null;
        if (!is_string($version) || preg_match('/^v?\d+\.\d+\.\d+$/', $version) !== 1) {
            return '记录的内核不是稳定正式版本';
        }
        $dist = $entry['dist'] ?? null;
        $source = $entry['source'] ?? null;
        $distType = is_array($dist) ? ($dist['type'] ?? null) : null;
        if (!is_array($dist) || $distType !== 'zip') {
            return sprintf('记录的内核 dist 类型是 %s，只接受 Packagist zip 发行', is_string($distType) ? $distType : '空');
        }
        $reference = $dist['reference'] ?? null;
        if (!is_string($reference) || preg_match('/^[a-f0-9]{40}$/', $reference) !== 1) {
            return '记录的内核缺少合法发行引用';
        }
        if (($dist['url'] ?? null) !== self::OFFICIAL_DIST_PREFIX . $reference || ($dist['mirrors'] ?? []) !== []) {
            return '记录的内核 dist 地址不是获准的官方发行地址';
        }
        if (
            !is_array($source)
            || ($source['type'] ?? null) !== 'git'
            || ($source['url'] ?? null) !== self::OFFICIAL_SOURCE_URL
            || ($source['reference'] ?? null) !== $reference
        ) {
            return '记录的内核源码仓库或引用与官方发行不一致';
        }
        if (($entry['notification-url'] ?? null) !== self::PACKAGIST_NOTIFICATION_URL) {
            return '记录的内核不是由 Packagist 解析得到';
        }

        return null;
    }

    /**
     * 类文件以运行时为准：全部已注册加载器的解析结果与已加载类的实际文件都必须在包内。
     */
    private function loadedClassViolation(string $vendorReal, string $packageReal): ?string
    {
        $loaders = [];
        foreach (ClassLoader::getRegisteredLoaders() as $loaderDir => $loader) {
            $loaders[str_replace('\\', '/', (string) realpath($loaderDir))] = $loader;
        }
        if (!isset($loaders[$vendorReal])) {
            return '宿主 vendor/ 的 Composer 类加载器未注册，无法核验实际类加载来源';
        }
        foreach (self::KEY_CLASSES as $class) {
            $expected = $packageReal . '/src/' . str_replace('\\', '/', substr($class, strlen('Sandadmin\\'))) . '.php';
            $sources = $loaders[$vendorReal]->findFile($class) === false ? [''] : [];
            foreach ($loaders as $loader) {
                $file = $loader->findFile($class);
                if (is_string($file)) {
                    $sources[] = $file;
                }
            }
            if (class_exists($class, false)) {
                $sources[] = (string) (new \ReflectionClass($class))->getFileName();
            }
            foreach ($sources as $file) {
                $resolved = $file === '' ? false : realpath($file);
                if (!is_string($resolved) || str_replace('\\', '/', $resolved) !== $expected) {
                    return sprintf('%s 的实际类文件不在正式内核包内：%s', $class, $file === '' ? '未找到' : $file);
                }
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function findInstalledPackageEntry(string $hostRoot): ?array
    {
        foreach ($this->installedPackages($hostRoot) as $entry) {
            if (($entry['name'] ?? null) === self::DEFAULT_PACKAGE_NAME) {
                return $entry;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function findImpostorPackageEntry(string $hostRoot): ?array
    {
        foreach ($this->installedPackages($hostRoot) as $entry) {
            if (($entry['name'] ?? null) === self::DEFAULT_PACKAGE_NAME) {
                continue;
            }
            $autoload = $entry['autoload'] ?? null;
            $prefixes = is_array($autoload) && is_array($autoload['psr-4'] ?? null) ? array_keys($autoload['psr-4']) : [];
            foreach ($prefixes as $prefix) {
                if (str_starts_with((string) $prefix, 'Sandadmin\\')) {
                    return $entry;
                }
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

    /**
     * 任何额外仓库都可能顶替同名包，因此只放行 Packagist 自身。
     *
     * @param array<string, mixed> $hostComposer
     */
    private function repositoryViolation(array $hostComposer): ?string
    {
        $repositories = $hostComposer['repositories'] ?? [];
        if (!is_array($repositories)) {
            return '宿主 composer.json 的 repositories 格式非法';
        }
        foreach ($repositories as $repository) {
            $type = is_array($repository) ? ($repository['type'] ?? null) : null;
            $url = is_array($repository) ? ($repository['url'] ?? null) : null;
            if ($type !== 'composer' || !is_string($url) || !in_array(rtrim($url, '/'), self::PACKAGIST_REPOSITORY_URLS, true)) {
                return sprintf('宿主 Composer 仓库配置含未获准来源（%s），只允许 Packagist', is_string($type) ? $type : '非法配置');
            }
        }

        return null;
    }

    /**
     * 与 Composer Locker::getContentHash 同算法，证明 lock 由当前 composer.json 生成。
     *
     * @param array<string, mixed> $hostComposer
     */
    private function contentHash(array $hostComposer): string
    {
        $relevant = array_intersect_key($hostComposer, array_flip(self::CONTENT_HASH_KEYS));
        $config = $hostComposer['config'] ?? null;
        if (is_array($config) && isset($config['platform'])) {
            $relevant['config'] = ['platform' => $config['platform']];
        }
        ksort($relevant);

        return hash('md5', (string) json_encode($relevant));
    }

    /**
     * @param array<string, mixed> $lock
     * @return array<string, mixed>|null
     */
    private function findLockedPackage(array $lock): ?array
    {
        foreach (is_array($lock['packages'] ?? null) ? $lock['packages'] : [] as $entry) {
            if (is_array($entry) && ($entry['name'] ?? null) === self::DEFAULT_PACKAGE_NAME) {
                return $this->normalizeEntry($entry);
            }
        }

        return null;
    }

    /** @param array<string, mixed> $entry */
    private function installPath(string $vendorDir, array $entry): ?string
    {
        $path = $entry['install-path'] ?? null;
        if (!is_string($path) || !str_starts_with(str_replace('\\', '/', $path), '../')) {
            return null;
        }

        return $this->normalizeRelativeDots($vendorDir . '/composer/' . $path);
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
