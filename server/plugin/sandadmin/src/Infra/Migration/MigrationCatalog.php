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
    /** @var list<MigrationFile> host 优先，其余按命名空间、版本排序 */
    private array $files = [];

    /**
     * @param array<string, string> $sources 命名空间 => 迁移目录
     */
    public static function load(array $sources): self
    {
        $catalog = new self();
        uksort($sources, static function (string $left, string $right): int {
            if ($left === 'host') {
                return $right === 'host' ? 0 : -1;
            }
            if ($right === 'host') {
                return 1;
            }

            return strcmp($left, $right);
        });
        foreach ($sources as $namespace => $dir) {
            if (preg_match('/^[a-z0-9][a-z0-9\-]*$/', $namespace) !== 1) {
                throw new \InvalidArgumentException("迁移命名空间非法：{$namespace}");
            }
            if (!is_dir($dir)) {
                throw new \InvalidArgumentException("迁移目录不存在：{$dir}");
            }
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
                $namespaceFiles[] = $file;
                $catalog->files[] = $file;
            }
            if ($downNames !== []) {
                throw new \InvalidArgumentException(
                    '存在没有对应升级文件的回退文件：' . implode(', ', array_keys($downNames))
                );
            }
            self::assertVersionRules($namespace, $namespaceFiles);
        }

        return $catalog;
    }

    /** @return list<MigrationFile> */
    public function all(): array
    {
        return $this->files;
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
     */
    private static function assertVersionRules(string $namespace, array $files): void
    {
        $expected = 1;
        foreach ($files as $file) {
            $actual = (int) $file->version;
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
}
