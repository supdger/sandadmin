<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra;

/**
 * 全仓唯一内核路径解析器（P0-16 / N04 / D04）。
 *
 * 职责边界：
 * - 统一解析本地模式（server/plugin/sandadmin/）与正式发包模式（server/vendor/<pkg>/）路径；
 * - 强制执行双份内核互斥、缺失内核与 D04 违规来源 fail-closed 拦截；
 * - 分离只读代码/配置目录与独立可写 runtime 目录，全程只读不落盘；
 * - 无可变静态状态，满足常驻进程与 TypePHP 约束。
 */
final readonly class KernelPaths
{
    private const RELEASE_ID_PATTERN = '/^[A-Za-z0-9._-]+$/';

    private function __construct(
        private KernelMode $mode,
        private string $hostRoot,
        private string $kernelRoot,
        private string $kernelVersion,
        private string $pluginDir,
        private string $runtimeRoot,
        private string $publicRoot,
        private string $assemblyRoot,
        private ?string $activeAssemblyOverride,
        private bool $assemblyEnabled,
    ) {
    }

    /**
     * 自动探测宿主根目录并解析内核路径；若内核缺失、重复或来源违规，直接 fail-closed 抛异常。
     */
    public static function detect(
        ?string $hostRoot = null,
        ?KernelPackageAdapterInterface $packageAdapter = null,
        ?KernelPathOptions $options = null,
    ): self {
        $resolvedHostRoot = $hostRoot !== null && $hostRoot !== ''
            ? self::normalizePath($hostRoot)
            : self::inferHostRoot();

        return self::fromHostRoot($resolvedHostRoot, $packageAdapter, $options);
    }

    /**
     * 基于显式宿主根目录解析内核路径，执行完整 fail-closed 位置校验。
     */
    public static function fromHostRoot(
        string $hostRoot,
        ?KernelPackageAdapterInterface $packageAdapter = null,
        ?KernelPathOptions $options = null,
    ): self {
        $adapter = $packageAdapter ?? new ComposerKernelAdapter();
        $opts = $options ?? new KernelPathOptions();
        $normalizedHost = self::normalizePath($hostRoot);

        $localRoot = $normalizedHost . '/plugin/sandadmin';
        $hasLocal = is_dir($localRoot . '/src');
        $vendorRoot = $adapter->locateInHost($normalizedHost);
        $hasVendor = $vendorRoot !== null;

        if ($hasLocal && $hasVendor) {
            throw KernelLocationException::duplicate(
                $localRoot,
                self::readLocalKernelVersion($normalizedHost, $localRoot),
                $vendorRoot,
                $adapter->readVersion($normalizedHost, $vendorRoot),
            );
        }

        if (!$hasLocal && !$hasVendor) {
            throw KernelLocationException::missing(
                $normalizedHost,
                $localRoot,
                $adapter->packageName(),
            );
        }

        if ($hasVendor) {
            $vendorVersion = $adapter->readVersion($normalizedHost, $vendorRoot);
            $violation = $adapter->violationReason($normalizedHost, $vendorRoot);
            if ($violation !== null) {
                throw KernelLocationException::forbiddenVendorSource($vendorRoot, $vendorVersion, $violation);
            }
            $mode = KernelMode::Vendor;
            $kernelRoot = self::normalizePath($vendorRoot);
            $kernelVersion = $vendorVersion;
        } else {
            $mode = KernelMode::Local;
            $kernelRoot = $localRoot;
            $kernelVersion = self::readLocalKernelVersion($normalizedHost, $localRoot);
        }

        if (!is_dir($kernelRoot . '/src')) {
            throw KernelLocationException::invalidLayout($kernelRoot, 'src/');
        }
        if (!is_dir($kernelRoot . '/config')) {
            throw KernelLocationException::invalidLayout($kernelRoot, 'config/');
        }

        $pluginDir = self::resolveDirectory(
            $normalizedHost,
            $opts->pluginDir,
            $opts->readEnvironment ? self::readEnvString('SAND_PLUGIN_DIR') : null,
            $normalizedHost . '/plugin',
        );
        $runtimeRoot = self::resolveDirectory(
            $normalizedHost,
            $opts->runtimeRoot,
            $opts->readEnvironment ? self::readEnvString('SAND_RUNTIME_PATH') : null,
            $normalizedHost . '/runtime',
        );
        $publicRoot = self::resolveDirectory(
            $normalizedHost,
            $opts->publicRoot,
            $opts->readEnvironment ? self::readEnvString('SAND_PUBLIC_PATH') : null,
            $normalizedHost . '/public',
        );

        $assemblyRoot = self::resolveAssemblyRoot($normalizedHost, $runtimeRoot, $opts);
        $activeAssemblyOverride = self::resolveActiveAssemblyOverride($normalizedHost, $assemblyRoot, $opts);
        $assemblyEnabled = self::resolveAssemblyEnabled($opts, $activeAssemblyOverride !== null);

        return new self(
            mode: $mode,
            hostRoot: $normalizedHost,
            kernelRoot: $kernelRoot,
            kernelVersion: $kernelVersion,
            pluginDir: $pluginDir,
            runtimeRoot: $runtimeRoot,
            publicRoot: $publicRoot,
            assemblyRoot: $assemblyRoot,
            activeAssemblyOverride: $activeAssemblyOverride,
            assemblyEnabled: $assemblyEnabled,
        );
    }

    public function mode(): KernelMode
    {
        return $this->mode;
    }

    public function isLocal(): bool
    {
        return $this->mode === KernelMode::Local;
    }

    public function isVendor(): bool
    {
        return $this->mode === KernelMode::Vendor;
    }

    public function kernelVersion(): string
    {
        return $this->kernelVersion;
    }

    public function hostRoot(string $sub = ''): string
    {
        return self::join($this->hostRoot, $sub);
    }

    public function kernelRoot(string $sub = ''): string
    {
        return self::join($this->kernelRoot, $sub);
    }

    public function kernelSrcDir(string $sub = ''): string
    {
        return self::join($this->kernelRoot . '/src', $sub);
    }

    public function kernelResourceDir(string $sub = ''): string
    {
        return self::join($this->kernelRoot . '/resource', $sub);
    }

    public function pluginDir(string $sub = ''): string
    {
        return self::join($this->pluginDir, $sub);
    }

    public function kernelConfigDir(string $sub = ''): string
    {
        return self::join($this->kernelRoot . '/config', $sub);
    }

    public function hostConfigDir(string $sub = ''): string
    {
        return self::join($this->hostRoot . '/config', $sub);
    }

    /**
     * 宿主权威 OpenAPI 契约文件路径：
     * 源码仓布局优先取上级 contract/openapi.yaml；独立/只读部署取内核随包副本。
     */
    public function hostContract(): string
    {
        $repoContract = dirname($this->hostRoot) . '/contract/openapi.yaml';
        if (is_file($repoContract)) {
            return $repoContract;
        }

        return $this->kernelRoot . '/contract/openapi.yaml';
    }

    public function hostContractDir(string $sub = ''): string
    {
        return self::join(dirname($this->hostContract()), $sub);
    }

    public function kernelContractDir(string $sub = ''): string
    {
        return self::join($this->kernelRoot . '/contract', $sub);
    }

    public function kernelMigrations(string $sub = ''): string
    {
        return self::join($this->kernelRoot . '/database/migrations', $sub);
    }

    public function assemblyRoot(string $sub = ''): string
    {
        return self::join($this->assemblyRoot, $sub);
    }

    /** 装配代次机制是否被显式启用；默认关闭。 */
    public function assemblyEnabled(): bool
    {
        return $this->assemblyEnabled;
    }

    /**
     * 当前激活的不可变装配代次目录；尚未显式启用装配代次机制时返回 null。
     * 若激活指针文件存在但格式损坏、目标缺失或真实路径越界，fail-closed 抛异常。
     */
    public function activeAssembly(string $sub = ''): ?string
    {
        if (!$this->assemblyEnabled) {
            return null;
        }
        self::assertSafeAssemblySubPath($sub);

        if ($this->activeAssemblyOverride !== null) {
            $resolvedOverride = $this->assertActiveAssemblyInsideRoot($this->activeAssemblyOverride, 'assembly override');

            return $this->joinActiveAssemblyPath($resolvedOverride, $sub);
        }

        $pointerFile = $this->assemblyRoot . '/current.json';
        if (!is_file($pointerFile)) {
            return null;
        }
        $this->assertAssemblyFileInsideRoot($pointerFile);
        if (!is_readable($pointerFile)) {
            throw KernelLocationException::invalidAssemblyPointer($pointerFile, '指针文件不可读');
        }
        $raw = file_get_contents($pointerFile);
        if (!is_string($raw)) {
            throw KernelLocationException::invalidAssemblyPointer($pointerFile, '读取指针文件失败');
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw KernelLocationException::invalidAssemblyPointer($pointerFile, 'JSON 格式无效');
        }

        $releaseId = $decoded['release_id'] ?? null;
        if (is_string($releaseId) && $releaseId !== '') {
            self::assertSafeReleaseId($releaseId, $pointerFile);

            $resolvedRelease = $this->assertActiveAssemblyInsideRoot($this->assemblyRoot . '/releases/' . $releaseId, $pointerFile);

            return $this->joinActiveAssemblyPath($resolvedRelease, $sub);
        }

        $activePath = $decoded['active_path'] ?? null;
        if (is_string($activePath) && $activePath !== '') {
            $resolved = self::resolveAssemblySubPath($this->assemblyRoot, $activePath, $pointerFile);

            $resolved = $this->assertActiveAssemblyInsideRoot($resolved, $pointerFile);

            return $this->joinActiveAssemblyPath($resolved, $sub);
        }

        throw KernelLocationException::invalidAssemblyPointer($pointerFile, '缺少有效的 release_id 或 active_path');
    }

    public function runtimeRoot(string $sub = ''): string
    {
        return self::join($this->runtimeRoot, $sub);
    }

    public function publicRoot(string $sub = ''): string
    {
        return self::join($this->publicRoot, $sub);
    }

    /**
     * 自动推断宿主根目录：兼容 Webman 运行期（base_path）与独立 CLI/测试，
     * 严禁按固定目录深度（如 dirname(__DIR__, 4)）硬编码。
     */
    private static function inferHostRoot(): string
    {
        if (function_exists('base_path')) {
            $base = base_path();
            if ($base !== '' && is_dir($base)) {
                return self::normalizePath($base);
            }
        }

        $cursor = __DIR__;
        for ($depth = 0; $depth < 10; $depth++) {
            $parent = dirname($cursor);
            if ($parent === $cursor) {
                break;
            }
            $cursor = $parent;
            if (is_file($cursor . '/start.php') && is_dir($cursor . '/config')) {
                return self::normalizePath($cursor);
            }
        }

        throw KernelLocationException::missing(
            __DIR__,
            __DIR__,
            ComposerKernelAdapter::DEFAULT_PACKAGE_NAME,
        );
    }


    private static function resolveAssemblyEnabled(KernelPathOptions $options, bool $hasExplicitActiveOverride): bool
    {
        if ($options->assemblyEnabled !== null) {
            return $options->assemblyEnabled;
        }
        if ($hasExplicitActiveOverride) {
            return true;
        }
        if (!function_exists('config')) {
            return false;
        }
        $value = config('plugin.sandadmin.assembly.enabled');
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
        }

        return false;
    }


    private function assertAssemblyFileInsideRoot(string $file): void
    {
        $rootReal = realpath($this->assemblyRoot);
        $fileReal = realpath($file);
        if (!is_string($rootReal) || !is_string($fileReal)) {
            throw KernelLocationException::invalidAssemblyPointer($file, '装配指针真实路径不可读');
        }
        $root = rtrim(str_replace('\\', '/', $rootReal), '/');
        $resolved = rtrim(str_replace('\\', '/', $fileReal), '/');
        if ($resolved !== $root && !str_starts_with($resolved, $root . '/')) {
            throw KernelLocationException::invalidAssemblyPointer($file, '装配指针真实路径越出装配根目录');
        }
    }

    private function assertActiveAssemblyInsideRoot(string $path, string $source): string
    {
        $rootReal = realpath($this->assemblyRoot);
        if (!is_string($rootReal)) {
            throw KernelLocationException::invalidAssemblyPointer($source, '装配根目录不存在或不可读');
        }
        $pathReal = realpath($path);
        if (!is_string($pathReal) || !is_dir($pathReal)) {
            throw KernelLocationException::invalidAssemblyPointer($source, '激活的装配代次目录不存在或不可读');
        }
        $root = rtrim(str_replace('\\', '/', $rootReal), '/');
        $resolved = rtrim(str_replace('\\', '/', $pathReal), '/');
        if ($resolved !== $root && !str_starts_with($resolved, $root . '/')) {
            throw KernelLocationException::invalidAssemblyPointer($source, '装配代次真实路径越出装配根目录');
        }

        return $resolved;
    }

    private function joinActiveAssemblyPath(string $activeRoot, string $sub): string
    {
        $joined = self::join($activeRoot, $sub);
        $real = realpath($joined);
        if (is_string($real)) {
            $resolved = rtrim(str_replace('\\', '/', $real), '/');
            if ($resolved !== $activeRoot && !str_starts_with($resolved, $activeRoot . '/')) {
                throw KernelLocationException::invalidAssemblyPointer($joined, '装配产物真实路径越出激活代次目录');
            }
        }

        return $joined;
    }

    private static function assertSafeAssemblySubPath(string $sub): void
    {
        if ($sub === '') {
            return;
        }
        if (str_starts_with($sub, '/') || str_starts_with($sub, '\\') || preg_match('/^[A-Za-z]:[\/\\\]/', $sub) === 1) {
            throw KernelLocationException::invalidAssemblyPointer('assembly sub path', '装配产物路径不允许使用绝对路径');
        }
        foreach (explode('/', str_replace('\\', '/', $sub)) as $segment) {
            if ($segment === '..') {
                throw KernelLocationException::invalidAssemblyPointer('assembly sub path', '装配产物路径不允许包含路径穿越');
            }
        }
    }

    private static function resolveAssemblyRoot(
        string $hostRoot,
        string $runtimeRoot,
        KernelPathOptions $options,
    ): string {
        if ($options->assemblyRoot !== null && $options->assemblyRoot !== '') {
            return self::resolveAgainstHost($hostRoot, $options->assemblyRoot);
        }

        if ($options->readEnvironment) {
            $envAssemblyRoot = self::readEnvString('SAND_ASSEMBLY_ROOT');
            if ($envAssemblyRoot !== null) {
                return self::resolveAgainstHost($hostRoot, $envAssemblyRoot);
            }
        }

        $configRoot = self::readAssemblyConfigString('root');
        if ($configRoot !== null) {
            return self::resolveAgainstHost($hostRoot, $configRoot);
        }

        // 只读部署/构建期固化装配目录优先于运行期可写装配目录
        $readonlyAssembly = $hostRoot . '/config/plugin/sandadmin/assembly';
        if (is_dir($readonlyAssembly)) {
            return $readonlyAssembly;
        }

        return $runtimeRoot . '/assembly';
    }

    private static function resolveActiveAssemblyOverride(
        string $hostRoot,
        string $assemblyRoot,
        KernelPathOptions $options,
    ): ?string {
        if ($options->activeReleaseId !== null && $options->activeReleaseId !== '') {
            self::assertSafeReleaseId($options->activeReleaseId, 'KernelPathOptions::activeReleaseId');

            return $assemblyRoot . '/releases/' . $options->activeReleaseId;
        }

        if ($options->activeAssemblyPath !== null && $options->activeAssemblyPath !== '') {
            return self::resolveAgainstHost($hostRoot, $options->activeAssemblyPath);
        }

        $configRelease = self::readAssemblyConfigString('active_release');
        if ($configRelease !== null) {
            self::assertSafeReleaseId($configRelease, 'config/plugin/sandadmin/assembly.php');

            return $assemblyRoot . '/releases/' . $configRelease;
        }

        $configPath = self::readAssemblyConfigString('active_path');
        if ($configPath !== null) {
            return self::resolveAgainstHost($hostRoot, $configPath);
        }

        return null;
    }

    private static function readAssemblyConfigString(string $key): ?string
    {
        if (!function_exists('config')) {
            return null;
        }
        $value = config('plugin.sandadmin.assembly.' . $key);
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }

    private static function assertSafeReleaseId(string $releaseId, string $source): void
    {
        if (
            $releaseId === '.'
            || $releaseId === '..'
            || str_contains($releaseId, '..')
            || preg_match(self::RELEASE_ID_PATTERN, $releaseId) !== 1
        ) {
            throw KernelLocationException::invalidAssemblyPointer(
                $source,
                sprintf('非法 release_id：%s', $releaseId),
            );
        }
    }

    private static function resolveAssemblySubPath(string $assemblyRoot, string $relativePath, string $source): string
    {
        if (str_starts_with($relativePath, '/') || str_starts_with($relativePath, '\\') || preg_match('/^[A-Za-z]:[\/\\\\]/', $relativePath) === 1) {
            throw KernelLocationException::invalidAssemblyPointer($source, 'active_path 不允许使用绝对路径');
        }
        $segments = explode('/', str_replace('\\', '/', $relativePath));
        foreach ($segments as $segment) {
            if ($segment === '..') {
                throw KernelLocationException::invalidAssemblyPointer($source, 'active_path 不允许包含路径穿越');
            }
        }

        return self::join($assemblyRoot, $relativePath);
    }

    private static function readLocalKernelVersion(string $hostRoot, string $localRoot): string
    {
        foreach ([$localRoot . '/composer.json', $hostRoot . '/composer.json'] as $composerFile) {
            $decoded = self::readJsonFile($composerFile);
            if ($decoded !== null && is_string($decoded['version'] ?? null) && $decoded['version'] !== '') {
                return $decoded['version'];
            }
        }

        $surface = self::readJsonFile($localRoot . '/contract/kernel-api-surface.json');
        if ($surface !== null && is_string($surface['kernel_api_version'] ?? null) && $surface['kernel_api_version'] !== '') {
            return $surface['kernel_api_version'];
        }

        return 'dev-local';
    }

    /** @return array<string, mixed>|null */
    private static function readJsonFile(string $file): ?array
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
        $result = [];
        foreach ($decoded as $k => $v) {
            if (is_string($k)) {
                $result[$k] = $v;
            }
        }

        return $result;
    }

    private static function resolveDirectory(
        string $hostRoot,
        ?string $explicit,
        ?string $fromEnv,
        string $default,
    ): string {
        if ($explicit !== null && $explicit !== '') {
            return self::resolveAgainstHost($hostRoot, $explicit);
        }
        if ($fromEnv !== null && $fromEnv !== '') {
            return self::resolveAgainstHost($hostRoot, $fromEnv);
        }

        return self::normalizePath($default);
    }

    private static function resolveAgainstHost(string $hostRoot, string $path): string
    {
        $trimmed = trim($path);
        if (str_starts_with($trimmed, '/') || preg_match('/^[A-Za-z]:[\/\\\\]/', $trimmed) === 1) {
            return self::normalizePath($trimmed);
        }

        return self::normalizePath($hostRoot . '/' . ltrim($trimmed, '/\\'));
    }

    private static function readEnvString(string $name): ?string
    {
        $raw = getenv($name);
        if (!is_string($raw)) {
            return null;
        }
        $trimmed = trim($raw);

        return $trimmed === '' ? null : $trimmed;
    }

    private static function normalizePath(string $path): string
    {
        $canonical = realpath($path);
        $target = is_string($canonical) ? $canonical : $path;

        return rtrim(str_replace('\\', '/', $target), '/');
    }

    private static function join(string $base, string $sub): string
    {
        if ($sub === '') {
            return $base;
        }

        return $base . '/' . ltrim(str_replace('\\', '/', $sub), '/');
    }
}
