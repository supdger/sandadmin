<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Contract\Build;

use Sandadmin\Infra\Db\ProcessDatabase;

/** 从权威安装账本读取受管插件集合；读不到时不猜、不扫目录。 */
final class AssemblyPluginSetProvider
{
    /**
     * @param bool $ledgerOptional 仅首装前使用：库可连但账本表尚未建立时视为零插件
     * @return list<string>
     */
    public static function installedPlugins(?ProcessDatabase $database = null, bool $ledgerOptional = false): array
    {
        $database ??= ProcessDatabase::fromWebman();
        if (!$database instanceof ProcessDatabase) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 无法读取权威插件安装状态');
        }

        try {
            if ($ledgerOptional && !$database->dbal()->createSchemaManager()->tablesExist(['sand_system_plugin'])) {
                return [];
            }
            $rows = $database->dbal()->fetchFirstColumn(
                "SELECT code FROM sand_system_plugin WHERE state = 'installed' ORDER BY code",
            );
        } catch (\Throwable $error) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 权威插件安装状态不可读', 0, $error);
        }

        $plugins = [];
        foreach ($rows as $code) {
            if (is_string($code) && preg_match('/^[a-z0-9][a-z0-9-]*$/', $code) === 1 && $code !== 'sandadmin') {
                $plugins[] = $code;
            }
        }

        return array_values(array_unique($plugins));
    }
}
