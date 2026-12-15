<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

use Sandadmin\Infra\Db\DatabaseConfig;

/** 装配期物理目标核对：目标摘要不带凭据，配置解析后与登记项逐项一致才允许建连。 */
final class ConnectionTargetGuard
{
    /** @param array<array-key, mixed> $config */
    public static function assertMatches(ConnectionDefinition $definition, array $config, string $key): void
    {
        $parts = parse_url($definition->migrationTargetKey);
        if (!is_array($parts)) {
            throw new ConnectionAccessException("命名连接 {$key} 的迁移目标摘要不可解析");
        }
        $normalized = DatabaseConfig::normalize($config);
        $scheme = $normalized['driver'] === 'pdo_mysql' ? 'mysql' : 'pgsql';
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = (int) ($parts['port'] ?? ($scheme === 'mysql' ? 3306 : 5432));
        $pathParts = explode('/', trim((string) ($parts['path'] ?? ''), '/'));
        $database = $pathParts[0];
        if (($parts['scheme'] ?? null) !== $scheme
            || $host !== strtolower($normalized['host'])
            || $port !== $normalized['port']
            || $database !== $normalized['dbname']
        ) {
            throw new ConnectionAccessException("命名连接 {$key} 的物理目标与登记摘要不一致");
        }
    }
}
