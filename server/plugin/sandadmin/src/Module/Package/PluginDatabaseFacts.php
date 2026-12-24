<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Doctrine\DBAL\Connection;

/**
 * 目标数据库的实测兼容事实：驱动、服务端版本与已启用扩展/插件。
 * 只从真实数据库连接探测；任一关键事实读不到都抛错，由安装闸 fail-closed。
 */
final class PluginDatabaseFacts
{
    /** @param list<string> $extensions */
    public function __construct(
        public readonly string $driver,
        public readonly string $serverVersion,
        public readonly array $extensions,
    ) {
    }

    /** 从真实目标连接读取事实；读取失败抛 RuntimeException，不做任何猜测或回落。 */
    public static function probe(Connection $connection): self
    {
        try {
            $native = $connection->getNativeConnection();
        } catch (\Throwable $error) {
            throw new \RuntimeException(PackageText::message('db_facts_unavailable'), 0, $error);
        }
        if (!$native instanceof \PDO) {
            throw new \RuntimeException(PackageText::message('db_facts_unavailable'));
        }

        try {
            $rawDriver = $native->getAttribute(\PDO::ATTR_DRIVER_NAME);
        } catch (\Throwable $error) {
            throw new \RuntimeException(PackageText::message('db_facts_unavailable'), 0, $error);
        }
        $driver = is_string($rawDriver) ? strtolower(trim($rawDriver)) : '';
        if ($driver === 'pgsql' || $driver === 'postgresql') {
            $driver = 'pgsql';
        } elseif ($driver === 'mysql') {
            $driver = 'mysql';
        } else {
            throw new \RuntimeException(PackageText::message('db_facts_driver_unsupported', ['driver' => $driver]));
        }

        try {
            $rawVersion = $native->getAttribute(\PDO::ATTR_SERVER_VERSION);
        } catch (\Throwable $error) {
            throw new \RuntimeException(PackageText::message('db_facts_version_unavailable'), 0, $error);
        }
        $serverVersion = is_string($rawVersion) ? trim($rawVersion) : '';
        if ($driver === 'mysql' && stripos($serverVersion, 'mariadb') !== false) {
            throw new \RuntimeException(PackageText::message('db_facts_driver_unsupported', ['driver' => 'mariadb']));
        }
        if ($serverVersion === '' || preg_match('/^\d+(?:\.\d+){0,2}/', $serverVersion) !== 1) {
            throw new \RuntimeException(PackageText::message('db_facts_version_unavailable'));
        }

        try {
            if ($driver === 'pgsql') {
                $rows = $connection->fetchFirstColumn('SELECT extname FROM pg_extension ORDER BY extname');
            } else {
                $rows = $connection->fetchFirstColumn(
                    "SELECT PLUGIN_NAME FROM information_schema.PLUGINS WHERE PLUGIN_STATUS = 'ACTIVE' ORDER BY PLUGIN_NAME",
                );
            }
        } catch (\Throwable $error) {
            throw new \RuntimeException(PackageText::message('db_facts_extensions_unavailable'), 0, $error);
        }
        $extensions = [];
        foreach ($rows as $row) {
            if (is_string($row) && trim($row) !== '') {
                $extensions[] = strtolower(trim($row));
            }
        }

        return new self($driver, $serverVersion, array_values(array_unique($extensions)));
    }

    /**
     * 测试与已有探测结果注入口；生产入口必须用 probe 从目标连接实测。
     *
     * @param list<string> $extensions
     */
    public static function of(string $driver, string $serverVersion, array $extensions = []): self
    {
        $normalized = [];
        foreach ($extensions as $extension) {
            if (trim($extension) !== '') {
                $normalized[] = strtolower(trim($extension));
            }
        }

        return new self(strtolower(trim($driver)), trim($serverVersion), array_values(array_unique($normalized)));
    }
}
