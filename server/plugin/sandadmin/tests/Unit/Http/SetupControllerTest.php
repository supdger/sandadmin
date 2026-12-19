<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Sandadmin\Application\Security\CsrfConfig;
use Sandadmin\Http\RequestContextStore;
use Sandadmin\Http\SetupController;
use Sandadmin\Infra\Log\RequestScope;
use Sandadmin\Module\Setup\SetupRateLimiter;
use Sandadmin\Module\Setup\SetupService;
use Sandadmin\Module\Setup\SetupToken;
use support\Request;
use Webman\Context;

final class SetupControllerTest extends TestCase
{
    private string $root = '';

    private RequestScope $scope;

    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        Context::reset();
        $this->scope = new RequestScope();
        $this->scope->clear();
        $this->root = sys_get_temp_dir() . '/sand-setup-http-test-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/runtime', 0775, true);
        $this->envBackup = [];
        foreach (['DB_HOST', 'DB_URL', 'SAND_CRYPTO_KEY'] as $key) {
            $this->envBackup[$key] = getenv($key);
            putenv($key);
            unset($_ENV[$key]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            if ($value === false) {
                putenv($key);
                unset($_ENV[$key]);
            } else {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
            }
        }
        foreach (glob($this->root . '/runtime/*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->root . '/runtime')) {
            rmdir($this->root . '/runtime');
        }
        if (is_dir($this->root)) {
            rmdir($this->root);
        }
        $this->scope->clear();
        Context::destroy();
    }

    public function testStatusReturnsInstallFlags(): void
    {
        $response = $this->controller()->status($this->request('GET', '/api/setup/status'));
        $body = $this->body($response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('OK', $body['code'] ?? null);
        $data = $body['data'] ?? null;
        self::assertIsArray($data);
        self::assertSame(false, $data['installed'] ?? null);
        self::assertSame(false, $data['lock_exists'] ?? null);
    }

    public function testWriteWithoutMarkerIsRejected(): void
    {
        $response = $this->controller()->install($this->request('POST', '/api/setup/install', false));
        $body = $this->body($response);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('CSRF_REJECTED', $body['code'] ?? null);
    }

    public function testWriteWithoutValidSetupTokenIsRejectedWith403(): void
    {
        SetupToken::ensure($this->root);
        $response = $this->controller()->testDb($this->request('POST', '/api/setup/test-db', true, 'wrong-token'));
        $body = $this->body($response);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('SETUP_TOKEN_INVALID', $body['code'] ?? null);
    }

    public function testWriteExceedingIpRateLimitReturns429(): void
    {
        $token = SetupToken::ensure($this->root);
        $controller = new SetupController(
            new RequestContextStore(scope: $this->scope),
            new SetupService($this->root),
            null,
            SetupRateLimiter::forServerRoot($this->root, 2, 60),
            static fn (): string => '203.0.113.55',
        );

        $controller->testDb($this->request('POST', '/api/setup/test-db', true, $token));
        $controller->testDb($this->request('POST', '/api/setup/test-db', true, $token));
        $blocked = $controller->testDb($this->request('POST', '/api/setup/test-db', true, $token));
        $body = $this->body($blocked);

        self::assertSame(429, $blocked->getStatusCode());
        self::assertSame('RATE_LIMITED', $body['code'] ?? null);
        self::assertNotNull($blocked->getHeader('Retry-After'));
    }

    public function testConfiguredMarkerIsAccepted(): void
    {
        $controller = new SetupController(
            new RequestContextStore(scope: $this->scope),
            new SetupService($this->root),
            new CsrfConfig(null, 'X-Install-Mark', 'yes'),
        );
        $request = new Request("GET /api/setup/status HTTP/1.1\r\nHost: example.test\r\nX-Install-Mark: yes\r\n\r\n");
        $response = $controller->status($request);

        self::assertSame(200, $response->getStatusCode());
    }

    public function testInstalledInstallReplayIsRejectedWithConflict(): void
    {
        $token = SetupToken::ensure($this->root);
        file_put_contents($this->root . '/runtime/install.lock', "{}\n");
        $response = $this->controller()->install($this->request('POST', '/api/setup/install', true, $token));
        $body = $this->body($response);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('SETUP_ALREADY_INSTALLED', $body['code'] ?? null);
    }

    public function testInstalledTestDbReplayIsRejectedWithConflict(): void
    {
        $token = SetupToken::ensure($this->root);
        file_put_contents($this->root . '/runtime/install.lock', "{}\n");
        $response = $this->controller()->testDb($this->request('POST', '/api/setup/test-db', true, $token));
        $body = $this->body($response);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('SETUP_ALREADY_INSTALLED', $body['code'] ?? null);
    }

    public function testInstalledEnvCheckReplayIsRejectedWithConflict(): void
    {
        file_put_contents($this->root . '/runtime/install.lock', "{}\n");
        $response = $this->controller()->envCheck($this->request('GET', '/api/setup/env-check', true));
        $body = $this->body($response);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('SETUP_ALREADY_INSTALLED', $body['code'] ?? null);
    }

    private function controller(): SetupController
    {
        return new SetupController(
            new RequestContextStore(scope: $this->scope),
            new SetupService($this->root),
        );
    }

    private function request(string $method, string $path, bool $marker = true, ?string $token = null): Request
    {
        $headers = "Host: example.test\r\nContent-Type: application/json\r\n";
        if ($marker) {
            $headers .= "X-Requested-With: XMLHttpRequest\r\n";
        }
        if ($token !== null) {
            $headers .= 'X-Setup-Token: ' . $token . "\r\n";
        }

        return new Request($method . ' ' . $path . " HTTP/1.1\r\n" . $headers . "\r\n{}");
    }

    /** @return array<string, mixed> */
    private function body(\Webman\Http\Response $response): array
    {
        $decoded = json_decode((string) $response->rawBody(), true);
        self::assertIsArray($decoded);
        $body = [];
        foreach ($decoded as $key => $value) {
            self::assertIsString($key);
            $body[$key] = $value;
        }

        return $body;
    }
}
