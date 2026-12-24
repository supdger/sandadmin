<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Support;

use Sandadmin\Infra\Db\Connection\ConnectionRegistry;

/** 按 SAND_TEST_DB_URL 拼宿主单写连接注册表，供走真实默认装配的集成测试使用。 */
final class DefaultAssembly
{
    private function __construct()
    {
    }

    public static function registry(string $url): ConnectionRegistry
    {
        $isMysql = str_starts_with(strtolower($url), 'mysql://');
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new \InvalidArgumentException('SAND_TEST_DB_URL is invalid');
        }

        return ConnectionRegistry::fromDatabaseConfig([
            'connections' => ['default' => ['write' => ['url' => $url]]],
            'connection_definitions' => [[
                'name' => 'default',
                'owner' => 'host',
                'owner_plugin' => null,
                'driver' => $isMysql ? 'pdo_mysql' : 'pdo_pgsql',
                'usage' => 'runtime_write',
                'runtime_config_key' => 'database.connections.default.write',
                'migration_config_key' => null,
                'migration_target_key' => sprintf(
                    '%s://%s:%d/%s',
                    $isMysql ? 'mysql' : 'pgsql',
                    strtolower((string) ($parts['host'] ?? '')),
                    (int) ($parts['port'] ?? ($isMysql ? 3306 : 5432)),
                    trim((string) ($parts['path'] ?? ''), '/'),
                ),
                'connections_per_process' => 1,
            ]],
        ]);
    }
}
