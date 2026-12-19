<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Health;

use Sandadmin\Bootstrap\IdGeneratorGuard;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Sandadmin\Http\HealthController;
use Sandadmin\Infra\Health\ReadinessChecker;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use support\Request;

/** 单机开源开发构建：空白发号配置经启动兜底后，真实就绪探针读取本进程许可并回 200。 */
#[Group('integration')]
final class LocalDevReadinessTest extends TestCase
{
    protected function setUp(): void
    {
        SnowflakeRuntime::reset();
    }

    protected function tearDown(): void
    {
        // 还原一个真实单机开发许可，后续集成用例仍可取号；不挂内存替身。
        putenv('SANDADMIN_INSTANCES=1');
        SnowflakeRuntime::reset();
        IdGeneratorGuard::start(
            ['name' => 'webman', 'id' => 0],
            ['allocation_mode' => ''],
            ['webman' => ['count' => 1]],
        );
        putenv('SANDADMIN_INSTANCES');
    }

    public function testReadyEndpointReturns200AfterSingleInstanceLocalDevMount(): void
    {
        putenv('SANDADMIN_INSTANCES=1');
        IdGeneratorGuard::start(
            ['name' => 'webman', 'id' => 0],
            ['allocation_mode' => ''],
            ['webman' => ['count' => 1]],
        );
        $checker = new ReadinessChecker(
            static fn (): bool => true,
            static fn (): array => ['ok' => true, 'applied' => 1, 'pending' => 0, 'current' => '0001', 'expected' => '0001'],
            null,
        );
        $controller = new HealthController(static fn (): string => '服务就绪', null, $checker);

        $response = $controller->ready(new Request("GET /health/ready HTTP/1.1\r\nHost: example.test\r\n\r\n"));
        $body = json_decode($response->rawBody(), true);

        self::assertSame(200, $response->getStatusCode());
        self::assertIsArray($body);
        self::assertSame('ready', $body['status'] ?? null);
        $checks = $body['checks'] ?? null;
        if (!is_array($checks)) {
            self::fail('就绪响应缺少 checks');
        }
        self::assertSame(['status' => 'ok'], $checks['id_generator'] ?? null);
    }
}
