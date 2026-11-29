<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

/**
 * DBAL 连接过渡入口：与 TaskConnection/FileConnection 同理，
 * TODO(统一连接入口): B 系连接工厂落地后改为注入，不再各模块自建。
 *
 * @phpstan-import-type Params from DriverManager
 */
final class DbalConnection
{
    private const URL_PARAM_KEYS = [
        'application_name',
        'connectstring',
        'gssencmode',
        'instancename',
        'serverVersion',
        'ssl_ca',
        'ssl_capath',
        'ssl_cert',
        'ssl_cipher',
        'ssl_key',
        'sslcert',
        'sslcrl',
        'sslkey',
        'sslmode',
        'sslrootcert',
        'unix_socket',
    ];

    /** @param array<array-key, mixed> $databaseConfig config('database.connections.pgsql') */
    public static function connection(array $databaseConfig): Connection
    {
        try {
            $normalized = DatabaseConfig::normalize($databaseConfig);
        } catch (\InvalidArgumentException $exception) {
            throw new \RuntimeException($exception->getMessage(), 0, $exception);
        }

        /** @phpstan-var Params $params */
        $params = [
            'driver' => $normalized['driver'],
            'host' => $normalized['host'],
            'port' => $normalized['port'],
            'dbname' => $normalized['dbname'],
            'user' => $normalized['user'],
            'password' => $normalized['password'],
            'charset' => $normalized['charset'],
        ];
        foreach (self::URL_PARAM_KEYS as $key) {
            $value = $normalized['options'][$key] ?? null;
            if (is_string($value) && $value !== '') {
                $params[$key] = $value;
            }
        }

        return DriverManager::getConnection($params);
    }
}
