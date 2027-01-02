<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Contract;

use Composer\Autoload\ClassLoader;
use Sandadmin\Contract\Build\ContractBuild;
use Sandadmin\Infra\BuildKind;

/**
 * 宿主启动读取的已提交契约代次。
 * 插件发布会逐个替换宿主文件，替换期间或中断后磁盘上是混合代次；启动因此不读这些文件，
 * 而是跟随单个原子指针读取不可变代次目录，进程内固定同一代次。
 * 没有可用代次（从未用过包命令、契约已随宿主更新）时返回 null，调用方读宿主文件并走完整校验。
 */
final class HostGeneration
{
    /** 插件命令激活的代次。 */
    public const ACTIVE_POINTER = 'active-release';

    /** 首次发布前的宿主原状；还没有激活代次时启动读它。 */
    public const BASELINE_POINTER = 'baseline-release';

    private const EMBEDDED_CONTRACT = 'server/plugin/sandadmin/contract/openapi.yaml';

    private const CLASS_DIR = 'server/plugin/sandadmin/src/Contract/Generated/';

    private const CLASS_PREFIX = 'Sandadmin\\Contract\\Generated\\';

    /** 每个代次都含此类；它登记在哪个代次目录，本进程就固定在哪个代次。 */
    private const PINNED_CLASS = self::CLASS_PREFIX . 'ErrorCodeRegistry';

    /** @param array<string, string> $artifacts 产物路径（仓内相对、仓外插件根为绝对）=> sha256 */
    private function __construct(
        public readonly string $releaseId,
        private readonly string $artifactRoot,
        private readonly array $artifacts,
    ) {
    }

    public static function directory(string $serverRoot): string
    {
        return $serverRoot . '/runtime/package-ops/assembly';
    }

    /**
     * 启动入口调用：把本进程固定到当前已提交代次。生成类一旦载入就不能更换，
     * 所以此后的重复调用（含 fork 出的 Worker）沿用同一代次。
     */
    public static function pin(string $serverRoot, ?string $pluginRoot = null): ?self
    {
        $live = self::generatedClasses(dirname($serverRoot));
        foreach (array_keys($live) as $class) {
            if (class_exists($class, false)) {
                return self::pinned();
            }
        }
        $next = self::resolve($serverRoot, $pluginRoot);
        if ($next === null && self::pinned() === null) {
            return null;
        }
        $map = $live;
        foreach (array_keys($next->artifacts ?? []) as $rel) {
            $class = self::classOf($rel);
            $file = $next?->file($rel);
            if ($class !== null && $file !== null) {
                $map[$class] = $file;
            }
        }
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $loader->addClassMap($map);
        }

        return $next;
    }

    /** 本进程已固定的代次；以类加载表为准，不另存进程状态。摘要在固定时已核过，这里只读清单。 */
    public static function pinned(): ?self
    {
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $file = $loader->getClassMap()[self::PINNED_CLASS] ?? '';
            if (preg_match('#^(.+/releases/(rel-[a-f0-9]{32}))/artifacts/#', $file, $match) === 1) {
                $manifest = self::manifestOf($match[1]);

                return $manifest === null ? null : new self($match[2], $match[1] . '/artifacts', self::artifactsOf($manifest));
            }
        }

        return null;
    }

    /**
     * 本进程载入的某插件内容是否仍是已激活的那一代；读不出任何一侧时按不一致处理。
     * 其他插件发布也会换代次号，只比较该插件自己的成员摘要；任一代次查不到它都证明不了没变。
     */
    public static function isPluginCurrent(string $serverRoot, string $pluginRoot, string $app): bool
    {
        $baseline = self::pointer($serverRoot, self::BASELINE_POINTER);
        $active = self::pointer($serverRoot, self::ACTIVE_POINTER) ?? $baseline;
        $pinned = self::pinned()?->releaseId;
        if ($active === null || $active === ($pinned ?? $baseline)) {
            return true;
        }
        // 没固定代次的进程读的是宿主文件：代次已不适用于宿主时没有可比对象，否则以首次发布前的封存为准
        if ($pinned === null && self::resolve($serverRoot, $pluginRoot) === null) {
            return true;
        }
        $loaded = self::membersOf($serverRoot, $pinned ?? $baseline);
        $current = self::membersOf($serverRoot, $active);

        return isset($loaded[$app], $current[$app]) && $loaded[$app] === $current[$app];
    }

    private static function pointer(string $serverRoot, string $pointer): ?string
    {
        $file = self::directory($serverRoot) . '/' . $pointer;
        $raw = is_file($file) ? file_get_contents($file) : false;
        $releaseId = is_string($raw) ? trim($raw) : '';

        return $releaseId === '' ? null : $releaseId;
    }

    /** @return array<array-key, mixed>|null */
    private static function membersOf(string $serverRoot, ?string $releaseId): ?array
    {
        if ($releaseId === null || preg_match('/^rel-[a-f0-9]{32}$/', $releaseId) !== 1) {
            return null;
        }
        $members = self::manifestOf(self::directory($serverRoot) . '/releases/' . $releaseId)['plugins'] ?? null;

        return is_array($members) ? $members : null;
    }

    /** 已固定代次里的文件；未固定代次时返回宿主自己的文件。 */
    public static function path(string $rel, string $liveFile): string
    {
        return self::pinned()?->file($rel) ?? $liveFile;
    }

    /**
     * 读取并核验当前已提交代次；指针缺失、代次损坏或不属于当前宿主时返回 null。
     *
     * @phpstan-impure
     */
    public static function resolve(string $serverRoot, ?string $pluginRoot = null): ?self
    {
        if (BuildKind::compiledForHost($serverRoot)) {
            return null;
        }
        foreach ([self::ACTIVE_POINTER, self::BASELINE_POINTER] as $pointer) {
            $file = self::directory($serverRoot) . '/' . $pointer;
            $raw = is_file($file) ? file_get_contents($file) : false;
            $generation = is_string($raw) ? self::load($serverRoot, trim($raw), $pluginRoot ?? $serverRoot . '/plugin') : null;
            if ($generation !== null) {
                return $generation;
            }
        }

        return null;
    }

    /** 契约被直接重建后，旧代次不再代表宿主现状。 */
    public static function retire(string $serverRoot): void
    {
        foreach ([self::ACTIVE_POINTER, self::BASELINE_POINTER] as $pointer) {
            $file = self::directory($serverRoot) . '/' . $pointer;
            if (is_file($file) && !unlink($file)) {
                throw new \RuntimeException('无法作废旧契约代次指针：' . $file);
            }
        }
    }

    /** 生成器自身的指纹：宿主升级改了生成器时，旧代次即使契约相同也不再沿用。 */
    public static function generatorHash(string $serverRoot): string
    {
        $files = glob($serverRoot . '/plugin/sandadmin/src/Contract/Build/*.php');
        $lines = [];
        foreach ($files === false ? [] : $files as $file) {
            $lines[] = basename($file) . "\t" . (string) hash_file('sha256', $file);
        }

        return hash('sha256', implode("\n", $lines));
    }

    /** @return string|null 代次内文件绝对路径；该代次没有此产物时为 null */
    public function file(string $rel): ?string
    {
        return isset($this->artifacts[$rel]) ? $this->artifactRoot . '/' . self::storagePath($rel) : null;
    }

    public function manifestFile(): string
    {
        return dirname($this->artifactRoot) . '/assembly-manifest.json';
    }

    /** 路由清单条目（相对 server 根，自定义插件根时含 ../）对应的代次内文件。 */
    public function routeFile(string $serverRoot, string $entry): ?string
    {
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $serverRoot . '/' . $entry)) as $index => $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '.' && ($part !== '' || $index === 0)) {
                $parts[] = $part;
            }
        }

        return $this->file(ContractBuild::artifactKey(dirname($serverRoot), implode('/', $parts)));
    }

    /** 产物在代次目录内的存放位置；仓外插件根的绝对路径归入 external/。 */
    public static function storagePath(string $rel): string
    {
        $clean = str_replace('\\', '/', $rel);
        if ($clean === '' || in_array('..', explode('/', $clean), true)) {
            throw new \InvalidArgumentException('invalid assembly artifact path: ' . $rel);
        }

        return str_starts_with($clean, '/') ? 'external' . $clean : $clean;
    }

    private static function load(string $serverRoot, string $releaseId, string $pluginRoot): ?self
    {
        if (preg_match('/^rel-[a-f0-9]{32}$/', $releaseId) !== 1) {
            return null;
        }
        $dir = self::directory($serverRoot) . '/releases/' . $releaseId;
        $manifest = self::manifestOf($dir);
        if ($manifest === null
            || self::releaseIdOf($manifest) !== $releaseId
            || ($manifest['generator_hash'] ?? null) !== self::generatorHash($serverRoot)
            || ($manifest['plugin_root'] ?? null) !== ContractBuild::artifactKey(dirname($serverRoot), $pluginRoot)) {
            return null;
        }
        $artifacts = self::artifactsOf($manifest);
        foreach ($artifacts as $rel => $sha) {
            $file = $dir . '/artifacts/' . self::storagePath($rel);
            if (!is_file($file) || !hash_equals($sha, (string) hash_file('sha256', $file))) {
                return null;
            }
        }
        $repoContract = dirname($serverRoot) . '/contract/openapi.yaml';
        $contract = is_file($repoContract) ? $repoContract : dirname($serverRoot) . '/' . self::EMBEDDED_CONTRACT;
        $contractSha = is_file($contract) ? hash_file('sha256', $contract) : false;
        if (!is_string($contractSha) || ($artifacts[self::EMBEDDED_CONTRACT] ?? null) !== $contractSha) {
            return null;
        }

        return new self($releaseId, $dir . '/artifacts', $artifacts);
    }

    /** @param array<array-key, mixed> $manifest 代次清单；release_id 由其余字段的摘要决定 */
    public static function releaseIdOf(array $manifest): string
    {
        $identity = [
            'schema' => 1,
            'source_hash' => $manifest['source_hash'] ?? '',
            'generator_hash' => $manifest['generator_hash'] ?? '',
            'artifacts' => $manifest['artifacts'] ?? [],
            'plugins' => $manifest['plugins'] ?? [],
            'plugin_root' => $manifest['plugin_root'] ?? '',
        ];

        return 'rel-' . substr(hash('sha256', (string) json_encode($identity, JSON_UNESCAPED_SLASHES)), 0, 32);
    }

    /** @return array<array-key, mixed>|null */
    private static function manifestOf(string $releaseDir): ?array
    {
        $file = $releaseDir . '/assembly-manifest.json';
        $raw = is_file($file) ? file_get_contents($file) : false;
        $manifest = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($manifest) ? $manifest : null;
    }

    /**
     * @param array<array-key, mixed> $manifest
     * @return array<string, string>
     */
    private static function artifactsOf(array $manifest): array
    {
        $artifacts = [];
        foreach (is_array($manifest['artifacts'] ?? null) ? $manifest['artifacts'] : [] as $rel => $sha) {
            if (is_string($sha)) {
                $artifacts[(string) $rel] = $sha;
            }
        }

        return $artifacts;
    }

    /** @return array<string, string> 类名 => 宿主文件 */
    private static function generatedClasses(string $repoRoot): array
    {
        $files = glob($repoRoot . '/' . self::CLASS_DIR . '*.php');
        $classes = [];
        foreach ($files === false ? [] : $files as $file) {
            $class = self::classOf(self::CLASS_DIR . basename($file));
            if ($class !== null) {
                $classes[$class] = $file;
            }
        }

        return $classes;
    }

    private static function classOf(string $rel): ?string
    {
        return str_starts_with($rel, self::CLASS_DIR) && str_ends_with($rel, '.php')
            ? self::CLASS_PREFIX . basename($rel, '.php')
            : null;
    }
}
