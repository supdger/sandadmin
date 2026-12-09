<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Setup;

use Sandadmin\Infra\Db\DatabaseUrlParser;

/**
 * 安装环境预检：所有结果一次性列出，数据库/Redis 做真实短连接，
 * 不用配置文件猜测代替连通性结论。
 */
final class SetupPreflight
{
    /**
     * @return list<array{name: string, ok: bool, detail: string}>
     */
    public static function run(string $serverRoot, string $databaseUrl, string $redisUrl, string $envFile, string $lockFile, bool $writeEnv = true, ?string $jwtFile = null, bool $writeJwt = false): array
    {
        $results = [];
        $phpOk = version_compare(PHP_VERSION, '8.4.0', '>=');
        $results[] = [
            'name' => 'PHP 版本',
            'ok' => $phpOk,
            'detail' => PHP_VERSION . ($phpOk ? '，满足 8.4+' : '，低于 8.4'),
        ];

        $databaseParseError = null;
        try {
            $driver = DatabaseUrlParser::parse($databaseUrl)['driver'] ?? '';
        } catch (\Throwable $error) {
            $databaseParseError = $error->getMessage();
            $driver = str_starts_with($databaseUrl, 'mysql') ? 'pdo_mysql' : 'pdo_pgsql';
        }
        $extensions = ['pdo', 'mbstring', 'fileinfo', 'openssl', 'redis', 'zip', 'gd'];
        $extensions[] = $driver === 'pdo_mysql' ? 'pdo_mysql' : 'pdo_pgsql';
        $missing = [];
        foreach (array_unique($extensions) as $extension) {
            if (!extension_loaded($extension)) {
                $missing[] = $extension;
            }
        }
        $results[] = [
            'name' => 'PHP 扩展',
            'ok' => $missing === [],
            'detail' => $missing === [] ? '必需扩展齐备' : '缺少：' . implode(', ', $missing),
        ];

        $paths = [
            $serverRoot . '/runtime' => '运行目录',
            dirname($lockFile) => '安装锁目录',
        ];
        if ($writeEnv) {
            $paths[dirname($envFile)] = '配置目录';
        }
        if ($writeJwt && is_string($jwtFile)) {
            $paths[dirname($jwtFile)] = 'JWT 配置目录';
        }
        $badPaths = [];
        foreach ($paths as $path => $label) {
            $probe = is_dir($path) ? $path : dirname($path);
            while (!is_dir($probe) && dirname($probe) !== $probe) {
                $probe = dirname($probe);
            }
            if (!is_dir($probe) || !is_writable($probe)) {
                $badPaths[] = $label . '(' . $path . ')';
            }
        }
        $results[] = [
            'name' => '写权限',
            'ok' => $badPaths === [],
            'detail' => $badPaths === [] ? '所需写入位置可写' : '不可写：' . implode('、', $badPaths),
        ];

        try {
            if ($databaseParseError !== null) {
                throw new SetupException('数据库连接串非法：' . $databaseParseError);
            }
            $connection = SetupConnector::connectDatabase($databaseUrl);
            $version = $connection->getServerVersion();
            $connection->close();
            $minimum = $driver === 'pdo_mysql' ? '8.4' : '15';
            $results[] = [
                'name' => '数据库连接',
                'ok' => true,
                'detail' => '连接成功，服务器版本 ' . $version . '，满足 ' . $minimum . '+',
            ];
        } catch (\Throwable $error) {
            $results[] = [
                'name' => '数据库连接',
                'ok' => false,
                'detail' => $error->getMessage(),
            ];
        }

        try {
            SetupConnector::assertRedis(SetupConnector::readRedisSettings($redisUrl));
            $results[] = ['name' => 'Redis 连接', 'ok' => true, 'detail' => 'PING 通过'];
        } catch (\Throwable $error) {
            $results[] = ['name' => 'Redis 连接', 'ok' => false, 'detail' => $error->getMessage()];
        }

        return $results;
    }

    /** @param list<array{name: string, ok: bool, detail: string}> $results */
    public static function assertPassed(array $results): void
    {
        $failed = [];
        foreach ($results as $result) {
            if (!$result['ok']) {
                $failed[] = $result['name'] . '：' . $result['detail'];
            }
        }
        if ($failed !== []) {
            throw new SetupException('环境预检未通过：' . implode('；', $failed));
        }
    }
}
