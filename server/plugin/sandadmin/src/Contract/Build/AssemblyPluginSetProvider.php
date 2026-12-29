<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Contract\Build;

use Doctrine\DBAL\Connection;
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

        return self::installedPluginsInConnection($database->dbal(), $ledgerOptional);
    }

    /**
     * 生产升级重编装配专用：按 Webman 同一路径加载宿主配置后复用活动连接，
     * 包括 URL、离散键、TLS 与连接冲突校验；不回显连接串，失败一律 fail-closed。
     *
     * @return list<string>
     */
    public static function installedPluginsForServer(string $serverRoot): array
    {
        $configDir = rtrim($serverRoot, '/') . '/config';
        if (!is_dir($configDir) || is_link($configDir)) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 数据库运行配置不可读');
        }
        try {
            // 账本重编本身就是装配维护：新插件可能已落位但还没登记进下一代，
            // 这里只读数据库配置，必须在进程内豁免后直接装载，不能启动服务。
            if (!defined('SAND_ASSEMBLY_MAINTENANCE_CONFIG')) {
                define('SAND_ASSEMBLY_MAINTENANCE_CONFIG', true);
            }
            \Webman\Config::clear();
            \Webman\Config::load($configDir, ['route', 'container']);
        } catch (\Throwable $error) {
            throw new \RuntimeException('ASSEMBLY_INTEGRITY_FAILED: 数据库运行配置不可读', 0, $error);
        }

        return self::installedPlugins();
    }

    /**
     * @return list<string>
     */
    public static function installedPluginsInConnection(Connection $connection, bool $ledgerOptional = false): array
    {
        try {
            if ($ledgerOptional && !$connection->createSchemaManager()->tablesExist(['sand_system_plugin'])) {
                return [];
            }
            $rows = $connection->fetchFirstColumn(
                "SELECT code FROM sand_system_plugin WHERE state IN ('enabled', 'installed') ORDER BY code",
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
