<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Contract;

use Composer\Autoload\ClassLoader;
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

    private static ?self $pinned = null;

    /** @param array<string, string> $artifacts 仓内相对路径 => sha256 */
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
    public static function pin(string $serverRoot): ?self
    {
        $live = self::generatedClasses(dirname($serverRoot));
        foreach (array_keys($live) as $class) {
            if (class_exists($class, false)) {
                return self::$pinned;
            }
        }
        $next = self::resolve($serverRoot);
        if ($next === null && self::$pinned === null) {
            return null;
        }
        self::$pinned = $next;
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

    /** 本进程已固定的代次。 */
    public static function pinned(): ?self
    {
        return self::$pinned;
    }

    /** 已固定代次里的文件；未固定代次时返回宿主自己的文件。 */
    public static function path(string $rel, string $liveFile): string
    {
        return self::$pinned?->file($rel) ?? $liveFile;
    }

    /** 读取并核验当前已提交代次；指针缺失、代次损坏或不属于当前宿主时返回 null。 */
    public static function resolve(string $serverRoot): ?self
    {
        if (BuildKind::compiledForHost($serverRoot)) {
            return null;
        }
        foreach ([self::ACTIVE_POINTER, self::BASELINE_POINTER] as $pointer) {
            $file = self::directory($serverRoot) . '/' . $pointer;
            $raw = is_file($file) ? file_get_contents($file) : false;
            $generation = is_string($raw) ? self::load($serverRoot, trim($raw)) : null;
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
        return isset($this->artifacts[$rel]) ? $this->artifactRoot . '/' . $rel : null;
    }

    private static function load(string $serverRoot, string $releaseId): ?self
    {
        if (preg_match('/^rel-[a-f0-9]{32}$/', $releaseId) !== 1) {
            return null;
        }
        $dir = self::directory($serverRoot) . '/releases/' . $releaseId;
        $raw = is_file($dir . '/assembly-manifest.json') ? file_get_contents($dir . '/assembly-manifest.json') : false;
        $manifest = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($manifest)
            || self::releaseIdOf($manifest) !== $releaseId
            || ($manifest['generator_hash'] ?? null) !== self::generatorHash($serverRoot)) {
            return null;
        }
        $artifacts = [];
        foreach (is_array($manifest['artifacts'] ?? null) ? $manifest['artifacts'] : [] as $rel => $sha) {
            $file = $dir . '/artifacts/' . $rel;
            if (!is_string($sha) || str_contains((string) $rel, '..')
                || !is_file($file) || !hash_equals($sha, (string) hash_file('sha256', $file))) {
                return null;
            }
            $artifacts[(string) $rel] = $sha;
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
        ];

        return 'rel-' . substr(hash('sha256', (string) json_encode($identity, JSON_UNESCAPED_SLASHES)), 0, 32);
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
