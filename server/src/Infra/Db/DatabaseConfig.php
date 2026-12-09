<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

/**
 * options 保留 URL 查询串里的驱动专有参数；这些键值由各 PDO/DBAL 驱动定义，
 * 无法用封闭数组形状表达。
 *
 * @phpstan-type Normalized array{driver: 'pdo_mysql'|'pdo_pgsql', host: string, port: int, dbname: string, user: string, password: string, charset: string, options: array<string, mixed>}
 */
final class DatabaseConfig
{
    /**
     * @param array<array-key, mixed> $databaseConfig
     * @phpstan-return Normalized
     */
    public static function normalize(array $databaseConfig): array
    {
        $urlParams = self::readUrlParams($databaseConfig);
        $driver = self::resolveDriver($databaseConfig, $urlParams);
        $host = self::readString($databaseConfig, ['host', 'hostname'])
            ?? self::readString($urlParams, ['host'])
            ?? '';
        $port = self::readPort($databaseConfig, ['port', 'hostport'])
            ?? self::readPort($urlParams, ['port'])
            ?? ($driver === 'pdo_mysql' ? 3306 : 5432);
        $dbname = self::readString($databaseConfig, ['database', 'dbname'])
            ?? self::readString($urlParams, ['dbname'])
            ?? '';
        $user = self::readString($databaseConfig, ['username', 'user'])
            ?? self::readString($urlParams, ['user'])
            ?? '';
        $password = self::readString($databaseConfig, ['password'], true)
            ?? self::readString($urlParams, ['password'], true)
            ?? '';
        $charset = self::readString($databaseConfig, ['charset'])
            ?? self::readString($urlParams, ['charset'])
            ?? ($driver === 'pdo_mysql' ? 'utf8mb4' : 'utf8');

        if ($host === '' || $port < 1 || $port > 65535 || $dbname === '' || $user === '') {
            throw new \InvalidArgumentException('数据库配置不完整');
        }

        return [
            'driver' => $driver,
            'host' => $host,
            'port' => $port,
            'dbname' => $dbname,
            'user' => $user,
            'password' => $password,
            'charset' => $charset,
            'options' => self::extractOptions($urlParams),
        ];
    }

    /**
     * @phpstan-param Normalized $config
     */
    public static function buildPdoDsn(array $config): string
    {
        return match ($config['driver']) {
            'pdo_mysql' => sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $config['host'],
                $config['port'],
                $config['dbname'],
                $config['charset'],
            ),
            'pdo_pgsql' => sprintf(
                'pgsql:host=%s;port=%d;dbname=%s',
                $config['host'],
                $config['port'],
                $config['dbname'],
            ),
        };
    }

    /**
     * @param array<array-key, mixed> $databaseConfig
     * @return array<string, mixed>
     */
    private static function readUrlParams(array $databaseConfig): array
    {
        foreach (['url', 'database_url'] as $key) {
            $url = $databaseConfig[$key] ?? null;
            if (is_string($url) && trim($url) !== '') {
                return DatabaseUrlParser::parse($url);
            }
        }

        return [];
    }

    /**
     * @param array<array-key, mixed> $databaseConfig
     * @param array<string, mixed> $urlParams
     * @return 'pdo_mysql'|'pdo_pgsql'
     */
    private static function resolveDriver(array $databaseConfig, array $urlParams): string
    {
        foreach (['driver', 'type'] as $key) {
            $driver = $databaseConfig[$key] ?? null;
            if (is_string($driver) && trim($driver) !== '') {
                return DatabaseUrlParser::normalizeDriver($driver);
            }
        }
        $urlDriver = $urlParams['driver'] ?? null;
        if (is_string($urlDriver)) {
            return DatabaseUrlParser::normalizeDriver($urlDriver);
        }

        return 'pdo_pgsql';
    }

    /**
     * @param array<array-key, mixed> $source
     * @param list<string> $keys
     */
    private static function readString(array $source, array $keys, bool $allowEmpty = false): ?string
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $source)) {
                continue;
            }
            $value = $source[$key];
            if (is_string($value) && ($allowEmpty || $value !== '')) {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param array<array-key, mixed> $source
     * @param list<string> $keys
     */
    private static function readPort(array $source, array $keys): ?int
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $source)) {
                continue;
            }
            $value = $source[$key];
            if ($value === null) {
                continue;
            }
            if (is_int($value)) {
                return $value;
            }
            if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
                return (int) $value;
            }

            return 0;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $urlParams
     * @return array<string, mixed>
     */
    private static function extractOptions(array $urlParams): array
    {
        foreach (['driver', 'host', 'port', 'user', 'password', 'dbname', 'charset'] as $key) {
            unset($urlParams[$key]);
        }

        return $urlParams;
    }
}
