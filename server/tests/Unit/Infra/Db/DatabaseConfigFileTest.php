<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Db;

use PHPUnit\Framework\TestCase;

final class DatabaseConfigFileTest extends TestCase
{
    private const CONFIG_FILE = __DIR__ . '/../../../../config/database.php';

    private const KEYS = [
        'DB_TYPE',
        'DB_HOST',
        'DB_PORT',
        'DB_NAME',
        'DB_USER',
        'DB_PASSWORD',
        'DB_CHARSET',
        'DB_COLLATION',
    ];

    /** @var array<string, array{server: string|null, env: string|null}> */
    private array $backup = [];

    protected function setUp(): void
    {
        foreach (self::KEYS as $key) {
            $serverValue = $_SERVER[$key] ?? null;
            $envValue = getenv($key);
            $this->backup[$key] = [
                'server' => is_string($serverValue) ? $serverValue : null,
                'env' => is_string($envValue) ? $envValue : null,
            ];
            self::writeEnv($key, null);
        }
    }

    protected function tearDown(): void
    {
        foreach (self::KEYS as $key) {
            $saved = $this->backup[$key];
            if ($saved['server'] === null) {
                unset($_SERVER[$key], $_ENV[$key]);
            } else {
                $_SERVER[$key] = $saved['server'];
                $_ENV[$key] = $saved['server'];
            }
            if ($saved['env'] === null) {
                putenv($key);
            } else {
                putenv($key . '=' . $saved['env']);
            }
        }
    }

    public function testMysqlConnectionSemantics(): void
    {
        self::writeDatabaseEnv();
        self::writeEnv('DB_TYPE', 'mysql');
        $config = self::loadDatabaseFile();

        $pgsql = self::readConnection($config, 'pgsql');
        $mysql = self::readConnection($config, 'mysql');

        self::assertSame('mysql', $config['default']);
        self::assertSame($pgsql, $mysql);
        self::assertSame('mysql', $mysql['driver']);
        self::assertSame('utf8mb4', $mysql['charset']);
        self::assertSame('utf8mb4_unicode_ci', $mysql['collation']);
    }

    public function testMysqlCharsetOverrideIsKept(): void
    {
        self::writeDatabaseEnv();
        self::writeEnv('DB_TYPE', 'mysql');
        self::writeEnv('DB_CHARSET', 'utf8');
        self::writeEnv('DB_COLLATION', 'utf8_general_ci');
        $config = self::loadDatabaseFile();

        $mysql = self::readConnection($config, 'mysql');

        self::assertSame('utf8', $mysql['charset']);
        self::assertSame('utf8_general_ci', $mysql['collation']);
    }

    public function testPgsqlCompatibilityKeyIsKept(): void
    {
        self::writeDatabaseEnv();
        $config = self::loadDatabaseFile();

        $pgsql = self::readConnection($config, 'pgsql');

        self::assertSame('pgsql', $config['default']);
        self::assertSame('pgsql', $pgsql['driver']);
        self::assertSame('utf8', $pgsql['charset']);
        self::assertSame('utf8', $pgsql['collation']);
    }

    /**
     * @param array<array-key, mixed> $config
     * @return array<array-key, mixed>
     */
    private static function readConnection(array $config, string $name): array
    {
        $connections = $config['connections'] ?? null;
        if (!is_array($connections)) {
            self::fail('database.php 缺少 connections');
        }
        $connection = $connections[$name] ?? null;
        if (!is_array($connection)) {
            self::fail('database.php 缺少连接 ' . $name);
        }

        return $connection;
    }

    /** @return array<array-key, mixed> */
    private static function loadDatabaseFile(): array
    {
        $file = realpath(self::CONFIG_FILE);
        if (!is_string($file)) {
            self::fail('找不到 config/database.php');
        }
        $config = include $file;
        if (!is_array($config)) {
            self::fail('database.php 未返回数组');
        }

        return $config;
    }

    private static function writeDatabaseEnv(): void
    {
        self::writeEnv('DB_HOST', 'db.example');
        self::writeEnv('DB_PORT', '5432');
        self::writeEnv('DB_NAME', 'app');
        self::writeEnv('DB_USER', 'appuser');
        self::writeEnv('DB_PASSWORD', 'pass');
    }

    private static function writeEnv(string $key, ?string $value): void
    {
        if ($value === null) {
            unset($_SERVER[$key], $_ENV[$key]);
            putenv($key);

            return;
        }
        $_SERVER[$key] = $value;
        $_ENV[$key] = $value;
        putenv($key . '=' . $value);
    }
}
