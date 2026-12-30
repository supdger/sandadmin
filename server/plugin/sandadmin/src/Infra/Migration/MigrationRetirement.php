<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Migration;

/**
 * D01 历史退役区间：宿主旧 AI 迁移 0015–0040 冻结保留作接管证据，
 * 纯净核心新装与后续升级不再执行这些迁移，也不复用编号。
 */
final class MigrationRetirement
{
    public static function isRetiredHostVersion(string $namespace, string $version): bool
    {
        return $namespace === 'host' && $version >= '0015' && $version <= '0040';
    }

    public static function isRetired(MigrationFile $file): bool
    {
        return self::isRetiredHostVersion($file->namespace, $file->version);
    }

    /**
     * 执行、账本校验、就绪与恢复计划共用的版本序列：未退役版本全部保留；退役版本只保留到
     * $history（同命名空间的历史账本版本）里最高的退役版本为止，历史账本仍须连续。
     * 不传历史即为当前可执行序列。
     *
     * @param list<MigrationFile> $files
     * @param list<string> $history
     * @return list<MigrationFile>
     */
    public static function sequence(array $files, array $history = []): array
    {
        $through = '';
        foreach ($history as $version) {
            if ($version > $through && self::isRetiredHostVersion('host', $version)) {
                $through = $version;
            }
        }

        return array_values(array_filter(
            $files,
            static fn (MigrationFile $file): bool => !self::isRetired($file) || $file->version <= $through,
        ));
    }
}
