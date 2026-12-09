<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Sandadmin\Http\HealthController;
use Sandadmin\Infra\Runtime\ReleaseDrain;
use support\Request;

final class HealthControllerTest extends TestCase
{
    public function testLiveReturns200JsonWithoutTouchingDependencies(): void
    {
        $controller = new HealthController(static fn (): string => 'probe-message');
        $response = $controller->live(self::request());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json; charset=utf-8', $response->getHeader('Content-Type'));
        self::assertSame(
            ['status' => 'ok', 'message' => 'probe-message'],
            json_decode($response->rawBody(), true),
        );
    }

    public function testLiveFallsBackToCodeWhenMessageIsEmpty(): void
    {
        $controller = new HealthController(static fn (): string => '');
        $response = $controller->live(self::request());

        self::assertSame(200, $response->getStatusCode());
        $body = json_decode($response->rawBody(), true);
        self::assertIsArray($body);
        self::assertSame('live', $body['message'] ?? null);
    }

    public function testReleaseReturns200WhenFlagIsMissing(): void
    {
        $drain = new ReleaseDrain(sys_get_temp_dir() . '/missing-release-drain-' . bin2hex(random_bytes(4)) . '.json');
        $controller = new HealthController(static fn (): string => 'serving-message', $drain);
        $response = $controller->release(self::request());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeader('Cache-Control'));
        self::assertNull($response->getHeader('Retry-After'));
        self::assertSame(['status' => 'serving', 'message' => 'serving-message'], json_decode($response->rawBody(), true));
    }

    public function testReleaseReturns503WhenFlagIsInvalid(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'release-drain-health-');
        self::assertIsString($path);
        file_put_contents($path, '{bad json');
        $controller = new HealthController(static fn (): string => 'draining-message', new ReleaseDrain($path));
        $response = $controller->release(self::request());
        unlink($path);

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('1', $response->getHeader('Retry-After'));
        self::assertSame(['status' => 'draining', 'message' => 'draining-message'], json_decode($response->rawBody(), true));
    }

    public function testReleaseFallsBackToKeyWhenMessageIsEmpty(): void
    {
        $drain = new ReleaseDrain(sys_get_temp_dir() . '/missing-release-drain-' . bin2hex(random_bytes(4)) . '.json');
        $controller = new HealthController(static fn (): string => '', $drain);
        $response = $controller->release(self::request());
        $body = json_decode($response->rawBody(), true);

        self::assertIsArray($body);
        self::assertSame('release_serving', $body['message'] ?? null);
    }

    public function testReadyReturns200WithDependencyShapeWhenChecksPass(): void
    {
        $checker = new \Sandadmin\Infra\Health\ReadinessChecker(
            static fn (): bool => true,
            static fn (): array => ['ok' => true, 'applied' => 7, 'pending' => 0, 'current' => '0007', 'expected' => '0007'],
            null,
        );
        $controller = new HealthController(static fn (): string => 'ready-message', null, $checker);
        $response = $controller->ready(self::request());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeader('Cache-Control'));
        self::assertSame(
            [
                'status' => 'ready',
                'message' => 'ready-message',
                'checks' => [
                    'database' => ['status' => 'ok'],
                    'database_replica' => ['status' => 'not_configured'],
                    'redis' => ['status' => 'disabled'],
                    'migration' => ['status' => 'ok', 'applied' => 7, 'pending' => 0, 'current' => '0007', 'expected' => '0007'],
                ],
            ],
            json_decode($response->rawBody(), true),
        );
    }

    public function testReadyReturns503WhenADependencyFails(): void
    {
        $checker = new \Sandadmin\Infra\Health\ReadinessChecker(
            static fn (): bool => true,
            static fn (): array => ['ok' => true, 'applied' => 7, 'pending' => 0, 'current' => '0007', 'expected' => '0007'],
            static fn (): bool => false,
        );
        $controller = new HealthController(static fn (): string => 'not-ready-message', null, $checker);
        $response = $controller->ready(self::request());
        $body = json_decode($response->rawBody(), true);

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('1', $response->getHeader('Retry-After'));
        self::assertIsArray($body);
        self::assertSame('not_ready', $body['status'] ?? null);
        self::assertSame('not-ready-message', $body['message'] ?? null);
        $checks = $body['checks'] ?? null;
        self::assertIsArray($checks);
        $redis = $checks['redis'] ?? null;
        self::assertIsArray($redis);
        self::assertSame('fail', $redis['status'] ?? null);
    }


    public function testReplicaDegradationKeepsReady(): void
    {
        $checker = new \Sandadmin\Infra\Health\ReadinessChecker(
            static fn (): bool => true,
            static fn (): array => ['ok' => true, 'applied' => 7, 'pending' => 0, 'current' => '0007', 'expected' => '0007'],
            null,
            static fn (): string => 'degraded',
        );
        $controller = new HealthController(static fn (): string => 'ready-message', null, $checker);
        $response = $controller->ready(self::request());
        $body = json_decode($response->rawBody(), true);

        self::assertSame(200, $response->getStatusCode());
        self::assertIsArray($body);
        self::assertSame('ready', $body['status'] ?? null);
        $checks = $body['checks'] ?? null;
        self::assertIsArray($checks);
        $replica = $checks['database_replica'] ?? null;
        self::assertIsArray($replica);
        self::assertSame('degraded', $replica['status'] ?? null);
    }

    private static function request(): Request
    {
        return new Request("GET /health/live HTTP/1.1\r\nHost: example.test\r\n\r\n");
    }
}
