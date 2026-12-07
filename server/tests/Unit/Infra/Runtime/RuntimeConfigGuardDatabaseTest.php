<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Infra\Runtime;

use app\bootstrap\RuntimeConfigGuard;
use PHPUnit\Framework\TestCase;
use Sandadmin\Tests\Support\ManualTicker;

final class RuntimeConfigGuardDatabaseTest extends TestCase
{
    public function testWorkerStartupAttemptsConfiguredDatabaseHandshake(): void
    {
        $config = [
            'database' => [
                'default' => 'pgsql',
                'connections' => [
                    'pgsql' => [
                        'driver' => 'pgsql',
                        'host' => '127.0.0.1',
                        'port' => 1,
                        'database' => 'app',
                        'username' => 'user',
                        'password' => 'pass',
                        'connect_timeout' => 1,
                        'charset' => 'utf8',
                        'app_env' => 'test',
                        'connection_mode' => 'direct',
                    ],
                ],
            ],
        ];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('数据库连接建立失败');

        RuntimeConfigGuard::start(new \stdClass(), $config, new ManualTicker());
    }

    public function testIncompleteDevelopmentDatabaseConfigDoesNotHandshake(): void
    {
        $config = [
            'database' => [
                'default' => 'pgsql',
                'connections' => [
                    'pgsql' => [
                        'driver' => 'pgsql',
                        'host' => '',
                        'app_env' => 'dev',
                        'connection_mode' => 'direct',
                    ],
                ],
            ],
        ];

        RuntimeConfigGuard::start(new \stdClass(), $config, new ManualTicker());
        $this->addToAssertionCount(1);
    }
}
