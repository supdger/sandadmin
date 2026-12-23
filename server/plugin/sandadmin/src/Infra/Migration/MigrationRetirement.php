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
}
