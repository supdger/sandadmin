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
use Sandadmin\Module\Setup\SetupService;
use support\Request;
use Webman\Context;

final class SetupControllerTest extends TestCase
{
    private string $root = '';

    private RequestScope $scope;

    protected function setUp(): void
    {
        Context::reset();
        $this->scope = new RequestScope();
        $this->scope->clear();
        $this->root = sys_get_temp_dir() . '/sand-setup-http-test-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/runtime', 0775, true);
    }

    protected function tearDown(): void
    {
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

    public function testWriteWithoutSetupTokenIsRejected(): void
    {
        $response = $this->controller()->install($this->request('POST', '/api/setup/install', true));
        $body = $this->body($response);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('SETUP_TOKEN_INVALID', $body['code'] ?? null);
    }

    public function testConfiguredSetupTokenPassesTokenCheck(): void
    {
        $token = str_repeat('b', 64);
        file_put_contents($this->root . '/runtime/setup-token', $token . "\n");
        $response = $this->controller()->install($this->request('POST', '/api/setup/install', true, $token));
        $body = $this->body($response);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('VALIDATION_FAILED', $body['code'] ?? null);
    }

    public function testInstalledInstallReplayIsRejectedWithConflict(): void
    {
        file_put_contents($this->root . '/runtime/install.lock', "{}\n");
        $response = $this->controller()->install($this->request('POST', '/api/setup/install', true));
        $body = $this->body($response);

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('SETUP_ALREADY_INSTALLED', $body['code'] ?? null);
    }

    public function testInstalledTestDbReplayIsRejectedWithConflict(): void
    {
        file_put_contents($this->root . '/runtime/install.lock', "{}\n");
        $response = $this->controller()->testDb($this->request('POST', '/api/setup/test-db', true));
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

    private function request(string $method, string $path, bool $marker = true, ?string $setupToken = null): Request
    {
        $headers = "Host: example.test\r\nContent-Type: application/json\r\n";
        if ($marker) {
            $headers .= "X-Requested-With: XMLHttpRequest\r\n";
        }
        if ($setupToken !== null) {
            $headers .= 'X-Setup-Token: ' . $setupToken . "\r\n";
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
