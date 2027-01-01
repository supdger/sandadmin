<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

/**
 * 迁移目录清单：命名空间 → 目录的扫描结果。
 * 版本必须从 0001 连续；宿主已发布 0001–0003 是唯一固化的无 down 例外。
 */
final class MigrationCatalog
{
    /** @var list<MigrationFile> 按命名空间、版本排序 */
    private array $files = [];

    /** @var array<string, string> 命名空间 => 目录路径 */
    private array $directories = [];

    /** @var array<string, list<RetiredVersionRange>> 命名空间 => 已审定退役区间 */
    private array $retiredRanges = [];

    /** @var array<string, list<MigrationFile>> 命名空间 => 经 checksum 核验但不进入活动序列的冻结历史文件 */
    private array $retiredFiles = [];

    /**
     * @param array<string, string> $sources 命名空间 => 迁移目录
     * @param array<string, list<RetiredVersionRange>> $retiredRangeMap 仅宿主允许声明的退役区间
     */
    public static function load(array $sources, array $retiredRangeMap = []): self
    {
        $catalog = new self();
        foreach ($retiredRangeMap as $ns => $ranges) {
            if ($ranges === []) {
                continue;
            }
            if ($ns !== 'host') {
                throw new \InvalidArgumentException(
                    "只有宿主命名空间 host 允许声明退役编号区间，拒绝插件声明：{$ns}"
                );
            }
        }
        ksort($sources, SORT_STRING);
        foreach ($sources as $namespace => $dir) {
            if (preg_match('/^[a-z0-9][a-z0-9\-]*$/', $namespace) !== 1) {
                throw new \InvalidArgumentException("迁移命名空间非法：{$namespace}");
            }
            if (!is_dir($dir)) {
                throw new \InvalidArgumentException("迁移目录不存在：{$dir}");
            }
            $catalog->directories[$namespace] = $dir;
            $retired = $retiredRangeMap[$namespace] ?? [];
            usort($retired, static fn (RetiredVersionRange $a, RetiredVersionRange $b): int => $a->from <=> $b->from);
            $catalog->retiredRanges[$namespace] = $retired;

            $upNames = [];
            $downNames = [];
            foreach (glob($dir . '/*.sql') ?: [] as $path) {
                $name = basename($path);
                if (str_ends_with($name, '.down.sql')) {
                    $downNames[$name] = true;
                } elseif (preg_match('/^\d{4}_[a-z0-9_]+\.sql$/', $name) === 1) {
                    $upNames[$name] = true;
                } else {
                    throw new \InvalidArgumentException("迁移目录里出现不合规范的文件名：{$name}");
                }
            }
            ksort($upNames, SORT_STRING);
            $presentUpNames = $upNames;
            $presentDownNames = $downNames;
            $seen = [];
            $namespaceFiles = [];
            foreach (array_keys($upNames) as $name) {
                $file = MigrationFile::fromPath($namespace, $dir, $name);
                if (isset($seen[$file->version])) {
                    throw new \InvalidArgumentException(
                        "命名空间 {$namespace} 版本 {$file->version} 重复：{$name}"
                    );
                }
                $seen[$file->version] = true;
                if ($file->hasDown()) {
                    unset($downNames[$file->downName]);
                }
                $retiredRange = null;
                foreach ($retired as $range) {
                    if ($range->contains((int) $file->version)) {
                        $retiredRange = $range;
                        break;
                    }
                }
                if ($retiredRange instanceof RetiredVersionRange) {
                    if (!$retiredRange->isVerifiedFrozenFile($file)) {
                        throw new \InvalidArgumentException(
                            "命名空间 {$namespace} 禁止包含已退役编号区间 {$retiredRange->label()} 内未通过可信清单 checksum 核验的迁移文件：{$file->name}"
                        );
                    }
                    $catalog->retiredFiles[$namespace][] = $file;
                    continue;
                }
                $namespaceFiles[] = $file;
                $catalog->files[] = $file;
            }
            if ($downNames !== []) {
                throw new \InvalidArgumentException(
                    '存在没有对应升级文件的回退文件：' . implode(', ', array_keys($downNames))
                );
            }
            $missingFrozen = [];
            foreach ($retired as $range) {
                foreach ($range->expectedFrozenFileNames() as $frozenName) {
                    if (!isset($presentUpNames[$frozenName]) && !isset($presentDownNames[$frozenName])) {
                        $missingFrozen[] = $frozenName;
                    }
                }
            }
            // 发行包整体剔除冻结 SQL，由清单摘要核验历史；只缺一部分说明目录被改动
            if ($missingFrozen !== [] && isset($catalog->retiredFiles[$namespace])) {
                throw new \InvalidArgumentException(
                    '可信退役清单登记的冻结历史文件缺失：' . implode(', ', $missingFrozen)
                );
            }
            self::assertVersionRules($namespace, $namespaceFiles, $retired);
        }

        return $catalog;
    }

    /** @return list<MigrationFile> */
    public function all(): array
    {
        return $this->files;
    }

    /** @return list<string> */
    public function namespaces(): array
    {
        return array_keys($this->directories);
    }

    public function directoryForNamespace(string $namespace): ?string
    {
        return $this->directories[$namespace] ?? null;
    }

    /** @return list<RetiredVersionRange> */
    public function retiredRangesForNamespace(string $namespace): array
    {
        return $this->retiredRanges[$namespace] ?? [];
    }

    /** @return list<MigrationFile> 冻结历史文件只用于接管核验，绝不进入普通迁移计划 */
    public function retiredFilesForNamespace(string $namespace): array
    {
        return $this->retiredFiles[$namespace] ?? [];
    }

    /** @return list<MigrationFile> 活动文件与冻结历史文件合并后的版本顺序，仅用于旧账本接管核验 */
    public function historicalFilesForNamespace(string $namespace): array
    {
        $files = array_merge($this->forNamespace($namespace), $this->retiredFilesForNamespace($namespace));
        usort($files, static fn (MigrationFile $a, MigrationFile $b): int => strcmp($a->version, $b->version));

        return $files;
    }

    public function isRetiredVersion(string $namespace, string $version): bool
    {
        foreach ($this->retiredRangesForNamespace($namespace) as $range) {
            if ($range->containsVersion($version)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 按实际目录顺序查询前序版本（P0-09）：不再简单减一，支持退役编号区间跨跳。
     * 首版本前序为 '0000'。
     */
    public function previousVersion(string $namespace, string $version): string
    {
        $files = $this->forNamespace($namespace);
        $previous = '0000';
        foreach ($files as $file) {
            if ($file->version === $version) {
                return $previous;
            }
            $previous = $file->version;
        }
        $number = (int) $version;
        if ($number < 1) {
            throw new \InvalidArgumentException("非法迁移版本：{$version}");
        }

        return str_pad((string) ($number - 1), 4, '0', STR_PAD_LEFT);
    }

    /** @return list<MigrationFile> */
    public function forNamespace(string $namespace): array
    {
        return array_values(array_filter(
            $this->files,
            static fn (MigrationFile $file): bool => $file->namespace === $namespace,
        ));
    }

    /**
     * @param list<MigrationFile> $files
     * @param list<RetiredVersionRange> $retiredRanges
     */
    private static function assertVersionRules(string $namespace, array $files, array $retiredRanges = []): void
    {
        $expected = 1;
        foreach ($files as $file) {
            $actual = (int) $file->version;
            foreach ($retiredRanges as $range) {
                if ($range->contains($actual)) {
                    throw new \InvalidArgumentException(
                        "命名空间 {$namespace} 禁止包含已退役编号区间 {$range->label()} 内的迁移文件：{$file->name}"
                    );
                }
            }
            $expected = self::skipRetired($expected, $retiredRanges);
            if ($actual !== $expected) {
                throw new \InvalidArgumentException(
                    "命名空间 {$namespace} 的迁移版本必须从 0001 连续，"
                    . "期望 {$file->version} 位置为 " . str_pad((string) $expected, 4, '0', STR_PAD_LEFT)
                );
            }
            $historicalHostException = $namespace === 'host' && $actual <= 3;
            if (!$file->hasDown() && !$historicalHostException) {
                throw new \InvalidArgumentException(
                    "迁移 {$namespace}/{$file->version} 缺少回退文件；"
                    . '只有宿主已发布 0001–0003 允许无 down'
                );
            }
            ++$expected;
        }
    }

    /** @param list<RetiredVersionRange> $retiredRanges */
    private static function skipRetired(int $version, array $retiredRanges): int
    {
        $advanced = true;
        while ($advanced) {
            $advanced = false;
            foreach ($retiredRanges as $range) {
                if ($range->contains($version)) {
                    $version = $range->to + 1;
                    $advanced = true;
                }
            }
        }

        return $version;
    }
}
