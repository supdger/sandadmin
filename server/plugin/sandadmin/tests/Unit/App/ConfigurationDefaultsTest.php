<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\App;

use PHPUnit\Framework\TestCase;

final class ConfigurationDefaultsTest extends TestCase
{
    private const ENV_KEYS = [
        'CACHE_MODE',
        'SAND_RATE_LIMIT_DRIVER',
        'SAND_CSRF_HEADER_VALUE',
        'SAND_WEAK_PASSWORD_PATH',
        'SANDADMIN_INSTANCES',
        'DB_REQUIRE_DEPT_VERSION',
    ];

    /** @var array<string, array{server: string|null, env: string|null}> */
    private array $backup = [];

    protected function setUp(): void
    {
        foreach (self::ENV_KEYS as $key) {
            $serverValue = $_SERVER[$key] ?? null;
            $envValue = getenv($key);
            $this->backup[$key] = [
                'server' => is_string($serverValue) ? $serverValue : null,
                'env' => is_string($envValue) ? $envValue : null,
            ];
            unset($_SERVER[$key], $_ENV[$key]);
            putenv($key);
        }
    }

    protected function tearDown(): void
    {
        foreach (self::ENV_KEYS as $key) {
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

    public function testShippedConfigCarriesSafeDefaults(): void
    {
        $configRoot = dirname(__DIR__, 3) . '/config';
        $compatibility = require $configRoot . '/compatibility.php';
        $security = require $configRoot . '/security.php';
        $file = require $configRoot . '/file.php';
        $cache = require $configRoot . '/cache.php';
        $rateLimit = require $configRoot . '/rate_limit.php';

        self::assertIsArray($compatibility);
        self::assertIsArray($security);
        self::assertIsArray($file);
        self::assertIsArray($cache);
        self::assertIsArray($rateLimit);
        $csrf = $security['csrf'] ?? null;
        self::assertIsArray($csrf);
        $weakPasswordPath = $security['weak_password_path'] ?? null;
        self::assertIsString($weakPasswordPath);

        self::assertFalse($compatibility['require_dept_version'] ?? true);
        self::assertSame('XMLHttpRequest', $csrf['required_header_value'] ?? null);
        self::assertStringEndsWith('weak-passwords.txt', $weakPasswordPath);
        self::assertSame('1', $file['instances'] ?? null);
        self::assertSame('file', $cache['default'] ?? null);
        self::assertSame('db', $rateLimit['driver'] ?? null);
    }

    public function testExplicitEmptyCsrfValueOverrideWins(): void
    {
        $_SERVER['SAND_CSRF_HEADER_VALUE'] = '';
        $_ENV['SAND_CSRF_HEADER_VALUE'] = '';
        putenv('SAND_CSRF_HEADER_VALUE=');

        $security = require dirname(__DIR__, 3) . '/config/security.php';

        self::assertIsArray($security);
        $csrf = $security['csrf'] ?? null;
        self::assertIsArray($csrf);
        self::assertSame('', $csrf['required_header_value'] ?? null);
    }
}
