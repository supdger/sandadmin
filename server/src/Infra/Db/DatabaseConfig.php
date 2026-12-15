<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db;

/**
 * @phpstan-type NormalizedDatabaseConfig array{
 *     driver: 'pdo_mysql'|'pdo_pgsql',
 *     host: string,
 *     port: int,
 *     dbname: string,
 *     user: string,
 *     password: string,
 *     charset: string,
 *     options: array<string, mixed>
 * }
 */
final class DatabaseConfig
{
    private const PGSQL_QUERY_OPTIONS = [
        'connect_timeout' => true,
        'gssencmode' => true,
        'sslmode' => true,
        'sslrootcert' => true,
        'sslcert' => true,
        'sslkey' => true,
    ];

    private const MYSQL_QUERY_OPTIONS = [
        'connect_timeout' => true,
        'ssl_ca' => true,
        'ssl_cert' => true,
        'ssl_key' => true,
        'ssl_verify_server_cert' => true,
    ];

    /**
     * @param array<array-key, mixed> $databaseConfig
     * @phpstan-return NormalizedDatabaseConfig
     */
    public static function normalize(array $databaseConfig): array
    {
        $urlParams = self::readUrlParams($databaseConfig);
        $driver = self::resolveDriver($databaseConfig, $urlParams);
        $host = self::resolveString($databaseConfig, ['host', 'hostname'], $urlParams, ['host'], '数据库主机', false);
        $port = self::resolvePort($databaseConfig, $urlParams);
        $dbname = self::resolveString($databaseConfig, ['database', 'dbname'], $urlParams, ['dbname'], '数据库名称', true);
        $user = self::resolveString($databaseConfig, ['username', 'user'], $urlParams, ['user'], '数据库用户名', true);
        $password = self::resolvePassword($databaseConfig, $urlParams);
        $charset = self::resolveString($databaseConfig, ['charset'], $urlParams, ['charset'], '数据库字符集', true);

        $charset = $charset !== '' ? $charset : ($driver === 'pdo_mysql' ? 'utf8mb4' : 'utf8');
        $port = $port > 0 ? $port : ($driver === 'pdo_mysql' ? 3306 : 5432);

        if ($host === '') {
            throw new \InvalidArgumentException('数据库主机为空');
        }
        if ($dbname === '') {
            throw new \InvalidArgumentException('数据库名称为空');
        }
        if ($user === '') {
            throw new \InvalidArgumentException('数据库用户名为空');
        }

        return [
            'driver' => $driver,
            'host' => $host,
            'port' => $port,
            'dbname' => $dbname,
            'user' => $user,
            'password' => $password,
            'charset' => $charset,
            'options' => self::extractOptions($urlParams, $driver),
        ];
    }

    /**
     * @param array<array-key, mixed> $databaseConfig
     */
    public static function isComplete(array $databaseConfig): bool
    {
        try {
            self::normalize($databaseConfig);
        } catch (\InvalidArgumentException) {
            return false;
        }

        return true;
    }

    /**
     * @phpstan-param NormalizedDatabaseConfig $config
     */
    public static function buildPdoDsn(array $config): string
    {
        if ($config['driver'] === 'pdo_mysql') {
            return sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $config['host'],
                $config['port'],
                $config['dbname'],
                $config['charset'],
            );
        }

        return sprintf(
            'pgsql:host=%s;port=%d;dbname=%s',
            $config['host'],
            $config['port'],
            $config['dbname'],
        );
    }

    /**
     * @param array<array-key, mixed> $databaseConfig
     * @return array<string, mixed>
     */
    private static function readUrlParams(array $databaseConfig): array
    {
        $urls = [];
        foreach (['url', 'database_url'] as $key) {
            if (!array_key_exists($key, $databaseConfig)) {
                continue;
            }
            $value = $databaseConfig[$key];
            if (is_string($value) && trim($value) !== '') {
                $urls[$key] = trim($value);
            }
        }
        if ($urls === []) {
            return [];
        }
        $primaryUrl = $urls['url'] ?? null;
        $aliasUrl = $urls['database_url'] ?? null;
        if ($primaryUrl !== null && $aliasUrl !== null && $primaryUrl !== $aliasUrl) {
            throw new \InvalidArgumentException('数据库连接 URL 配置冲突');
        }
        $url = $primaryUrl ?? $aliasUrl;
        if ($url === null) {
            return [];
        }

        return DatabaseUrlParser::parse($url);
    }

    /**
     * @param array<array-key, mixed> $databaseConfig
     * @param array<string, mixed> $urlParams
     * @return 'pdo_mysql'|'pdo_pgsql'
     */
    private static function resolveDriver(array $databaseConfig, array $urlParams): string
    {
        $discrete = trim(self::scalarString($databaseConfig['driver'] ?? $databaseConfig['type'] ?? ''));
        $urlDriver = isset($urlParams['driver']) ? trim(self::scalarString($urlParams['driver'])) : '';
        if ($discrete !== '' && $urlDriver !== '') {
            $normalizedDiscrete = DatabaseUrlParser::normalizeDriver($discrete);
            if ($normalizedDiscrete !== $urlDriver) {
                throw new \InvalidArgumentException('数据库类型在 URL 与离散配置中冲突');
            }

            return $normalizedDiscrete;
        }
        if ($urlDriver !== '') {
            return DatabaseUrlParser::normalizeDriver($urlDriver);
        }
        if ($discrete !== '') {
            return DatabaseUrlParser::normalizeDriver($discrete);
        }

        return 'pdo_pgsql';
    }

    /**
     * @param array<array-key, mixed> $databaseConfig
     * @param list<string> $configKeys
     * @param array<string, mixed> $urlParams
     * @param list<string> $urlKeys
     */
    private static function resolveString(array $databaseConfig, array $configKeys, array $urlParams, array $urlKeys, string $label, bool $caseSensitive): string
    {
        $discrete = '';
        foreach ($configKeys as $key) {
            if (array_key_exists($key, $databaseConfig)) {
                $value = $databaseConfig[$key];
                if (is_scalar($value)) {
                    $discrete = trim((string)$value);
                }
                break;
            }
        }
        $urlValue = '';
        foreach ($urlKeys as $key) {
            if (array_key_exists($key, $urlParams)) {
                $value = $urlParams[$key];
                if (is_scalar($value)) {
                    $urlValue = trim((string)$value);
                }
                break;
            }
        }
        if ($discrete !== '' && $urlValue !== '') {
            $left = $caseSensitive ? $discrete : strtolower($discrete);
            $right = $caseSensitive ? $urlValue : strtolower($urlValue);
            if ($left !== $right) {
                throw new \InvalidArgumentException($label . '在 URL 与离散配置中冲突');
            }
        }

        return $discrete !== '' ? $discrete : $urlValue;
    }

    /**
     * 密码不做 trim：首尾空白可以是口令本体；离散空串按模板缺省处理。
     *
     * @param array<array-key, mixed> $databaseConfig
     * @param array<string, mixed> $urlParams
     */
    private static function resolvePassword(array $databaseConfig, array $urlParams): string
    {
        $discrete = '';
        if (array_key_exists('password', $databaseConfig) && is_scalar($databaseConfig['password'])) {
            $discrete = (string)$databaseConfig['password'];
        }
        $urlValue = '';
        if (array_key_exists('password', $urlParams) && is_scalar($urlParams['password'])) {
            $urlValue = (string)$urlParams['password'];
        }
        if ($discrete !== '' && $urlValue !== '' && $discrete !== $urlValue) {
            throw new \InvalidArgumentException('数据库密码在 URL 与离散配置中冲突');
        }

        return $discrete !== '' ? $discrete : $urlValue;
    }

    /**
     * @param array<array-key, mixed> $databaseConfig
     * @param array<string, mixed> $urlParams
     */
    private static function resolvePort(array $databaseConfig, array $urlParams): int
    {
        $discreteRaw = null;
        foreach (['port', 'hostport'] as $key) {
            if (array_key_exists($key, $databaseConfig)) {
                $discreteRaw = $databaseConfig[$key];
                break;
            }
        }
        $discrete = 0;
        $hasDiscrete = false;
        if (is_int($discreteRaw)) {
            $discrete = $discreteRaw;
            $hasDiscrete = true;
        } elseif (is_string($discreteRaw) && preg_match('/^-?\d+$/', trim($discreteRaw)) === 1) {
            $discrete = (int)trim($discreteRaw);
            $hasDiscrete = true;
        } elseif ($discreteRaw !== null && $discreteRaw !== '') {
            throw new \InvalidArgumentException('数据库端口必须是整数');
        }
        if ($hasDiscrete && ($discrete < 1 || $discrete > 65535)) {
            throw new \InvalidArgumentException('数据库端口超出合法范围');
        }
        $urlPort = isset($urlParams['port']) && is_int($urlParams['port']) ? $urlParams['port'] : 0;
        if ($hasDiscrete && $urlPort > 0 && $discrete !== $urlPort) {
            throw new \InvalidArgumentException('数据库端口在 URL 与离散配置中冲突');
        }

        return $hasDiscrete ? $discrete : $urlPort;
    }

    private static function scalarString(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_scalar($value)) {
            return (string)$value;
        }

        return '';
    }

    /**
     * @param array<string, mixed> $params
     * @param 'pdo_mysql'|'pdo_pgsql' $driver
     * @return array<string, mixed>
     */
    private static function extractOptions(array $params, string $driver): array
    {
        $options = $params;
        foreach (['driver', 'host', 'port', 'dbname', 'user', 'password', 'charset'] as $key) {
            unset($options[$key]);
        }
        $allowed = $driver === 'pdo_pgsql' ? self::PGSQL_QUERY_OPTIONS : self::MYSQL_QUERY_OPTIONS;
        foreach (array_keys($options) as $key) {
            if (!isset($allowed[(string)$key])) {
                throw new \InvalidArgumentException('数据库连接 URL 含未知查询选项');
            }
        }
        if (isset($options['sslmode']) && !in_array(strtolower(self::scalarString($options['sslmode'])), ['verify-full', 'disable'], true)) {
            throw new \InvalidArgumentException('PostgreSQL TLS 模式只允许 verify-full 或受限 disable');
        }
        if (isset($options['gssencmode']) && strtolower(self::scalarString($options['gssencmode'])) !== 'disable') {
            throw new \InvalidArgumentException('PostgreSQL GSSAPI 加密协商必须显式关闭');
        }

        return $options;
    }
}
