<?php

declare(strict_types=1);

// SPDX-License-Identifier: MIT

namespace App\Mcp\Dev;

/**
 * 生成区允许清单的唯一权威实现。
 *
 * 公开范围必须与 docs/mcp-dev-kit/AGENT_GUIDE.md「生成区速查」保持一致；
 * 登记和提交都只许通过这里判定，不再按文件名标记扩张范围。
 */
final class GeneratedZonePolicy
{
    /** @return list<string> */
    public static function publicPatterns(): array
    {
        return [
            'server/plugin/*/src/Contract/Generated/**',
            'server/plugin/*/tests/Contract/Generated/**',
            'server/plugin/*/config/*.generated.*',
            'admin-web/src/api/v1/contract.generated.ts',
            'server/plugin/*/database/migrations/**/schema-contract.json',
            '新编号迁移文件（只能新增，不能覆盖旧文件）',
        ];
    }

    public static function isGeneratedFile(string $relativePath): bool
    {
        $path = str_replace('\\', '/', $relativePath);
        if (preg_match('#^server/plugin/[^/]+/src/Contract/Generated/[^/]+(?:/[^/]+)*$#', $path) === 1) {
            return true;
        }
        if (preg_match('#^server/plugin/[^/]+/tests/Contract/Generated/[^/]+(?:/[^/]+)*$#', $path) === 1) {
            return true;
        }
        if (preg_match('#^server/plugin/[^/]+/config/[^/]*\.generated\.[^/]+$#', $path) === 1) {
            return true;
        }
        if ($path === 'admin-web/src/api/v1/contract.generated.ts') {
            return true;
        }

        return preg_match(
            '#^server/plugin/[^/]+/database/migrations/(?:[^/]+/)*schema-contract\.json$#',
            $path,
        ) === 1;
    }

    public static function allowsControlledWrite(string $relativePath): bool
    {
        return self::isGeneratedFile($relativePath) || PathPolicy::isMigrationPath($relativePath);
    }
}
