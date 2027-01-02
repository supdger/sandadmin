<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Setup;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Db\SqlDialect;

/**
 * 安装/升级 CLI 的连接收口：数据库只走 DBAL，Redis 只做显式短连接预检。
 */
final class SetupConnector
{
    /** @param array<string, string|bool> $options */
    public static function resolveDatabaseUrl(array $options): string
    {
        $direct = CliOptions::readText($options, 'dsn');
        if (is_string($direct) && $direct !== '') {
            return $direct;
        }
        foreach (['SAND_TEST_DB_URL', 'DB_URL'] as $name) {
            $value = getenv($name);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }
        $host = self::envText('DB_HOST');
        $port = self::envText('DB_PORT');
        $database = self::envText('DB_NAME');
        $user = self::envText('DB_USER');
        if ($host === null || $port === null || $database === null || $user === null) {
            throw new SetupException('缺少数据库连接：传 --dsn 或设置 DB_HOST/DB_PORT/DB_NAME/DB_USER');
        }
        $password = self::envText('DB_PASSWORD') ?? '';
        $type = self::envText('DB_TYPE') ?? 'pgsql';
        $driver = DatabaseUrlParser::normalizeDriver($type);
        $scheme = $driver === 'pdo_mysql' ? 'mysql' : 'pgsql';

        return sprintf(
            '%s://%s:%s@%s:%d/%s',
            $scheme,
            rawurlencode($user),
            rawurlencode($password),
            $host,
            (int) $port,
            rawurlencode($database),
        );
    }

    /** @param array<string, string|bool> $options */
    public static function resolveRedisUrl(array $options): string
    {
        $direct = CliOptions::readText($options, 'redis');
        if (is_string($direct) && $direct !== '') {
            return $direct;
        }
        $envUrl = self::envText('REDIS_URL');
        if ($envUrl !== null) {
            return $envUrl;
        }
        $host = self::envText('REDIS_HOST') ?? '127.0.0.1';
        $port = (int) (self::envText('REDIS_PORT') ?? '6379');
        $database = (int) (self::envText('REDIS_DB') ?? '0');
        $password = self::envText('REDIS_PASSWORD') ?? '';
        $auth = $password !== '' ? ':' . rawurlencode($password) . '@' : '';

        return sprintf('redis://%s%s:%d/%d', $auth, $host, $port, $database);
    }

    public static function connectDatabase(string $databaseUrl): Connection
    {
        $connection = DriverManager::getConnection(DatabaseUrlParser::parse($databaseUrl));
        $connection->executeQuery('SELECT 1');
        SqlDialect::fromConnection($connection);

        return $connection;
    }

    /**
     * @return array{host: string, port: int, database: int, password: string}
     */
    public static function readRedisSettings(string $redisUrl): array
    {
        $parts = parse_url($redisUrl);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'redis') {
            throw new SetupException('Redis 连接串必须使用 redis://host:port/db 形式');
        }
        $host = $parts['host'] ?? '';
        if ($host === '') {
            throw new SetupException('Redis 连接串缺少主机');
        }
        $password = $parts['pass'] ?? '';
        $path = $parts['path'] ?? '';

        return [
            'host' => $host,
            'port' => (int) ($parts['port'] ?? 6379),
            'database' => ctype_digit(ltrim((string) $path, '/')) ? (int) ltrim((string) $path, '/') : 0,
            'password' => rawurldecode($password),
        ];
    }

    /** @param array{host: string, port: int, database: int, password: string} $settings */
    public static function assertRedis(array $settings): void
    {
        if (!extension_loaded('redis')) {
            throw new SetupException('缺少 PHP redis 扩展');
        }
        $redis = new \Redis();
        try {
            if (!$redis->connect($settings['host'], $settings['port'], 2.0)) {
                throw new SetupException('Redis 连接失败');
            }
            if ($settings['password'] !== '' && !$redis->auth($settings['password'])) {
                throw new SetupException('Redis 认证失败');
            }
            if ($settings['database'] > 0 && !$redis->select($settings['database'])) {
                throw new SetupException('Redis 逻辑库选择失败');
            }
            $reply = $redis->ping();
            if ($reply !== true && $reply !== '+PONG' && $reply !== 'PONG') {
                throw new SetupException('Redis PING 未通过');
            }
        } catch (\RedisException $error) {
            throw new SetupException('Redis 预检失败：' . $error->getMessage(), 0, $error);
        } finally {
            try {
                $redis->close();
            } catch (\RedisException) {
                // 连接本就没建立时 close 会报错；预检结论不由 close 改变
            }
        }
    }

    /**
     * 从数据库连接 URL 提取写 .env 所需字段；口令只由调用方写入受权限保护的文件。
     *
     * @return array{type: string, host: string, port: int, name: string, user: string, password: string}
     */
    public static function readDatabaseEnv(string $databaseUrl): array
    {
        $params = DatabaseUrlParser::parse($databaseUrl);
        $driver = $params['driver'] ?? '';
        $host = $params['host'] ?? '';
        $database = $params['dbname'] ?? '';
        $user = $params['user'] ?? '';
        if ($host === '' || $database === '' || $user === '') {
            throw new SetupException('数据库连接串缺少 host/dbname/user');
        }
        $password = $params['password'] ?? '';

        return [
            'type' => $driver === 'pdo_mysql' ? 'mysql' : 'pgsql',
            'host' => $host,
            'port' => (int) ($params['port'] ?? ($driver === 'pdo_mysql' ? 3306 : 5432)),
            'name' => $database,
            'user' => $user,
            'password' => $password,
        ];
    }

    private static function envText(string $name): ?string
    {
        $value = getenv($name);
        if (!is_string($value) || $value === '') {
            return null;
        }

        return $value;
    }
}
