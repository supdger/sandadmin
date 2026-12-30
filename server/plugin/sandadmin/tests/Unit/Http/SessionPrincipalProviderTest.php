<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Http;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Domain\Auth\Authenticator;
use Sandadmin\Http\SessionPrincipalProvider;
use Sandadmin\Module\Org\OrgException;
use support\Request;

final class SessionPrincipalProviderTest extends TestCase
{
    public function testMustChangeUserCannotOpenProtectedRoute(): void
    {
        $provider = $this->provider(true);

        try {
            $provider->resolve($this->request('GET', '/api/admin/v1/users'));
            self::fail('待改密会话不能打开受保护接口');
        } catch (OrgException $error) {
            self::assertSame(403, $error->status);
        }
    }

    public function testMustChangeUserCanOpenAllowedRoute(): void
    {
        $actor = $this->provider(true)->resolve($this->request('GET', '/api/admin/v1/me/profile'));

        self::assertNotNull($actor);
        self::assertSame(7, $actor->userId);
    }

    public function testMustChangeUserCanFinishLogin(): void
    {
        $actor = $this->provider(true)->resolve($this->request('POST', '/api/admin/v1/auth/login'));

        self::assertNotNull($actor);
        self::assertSame(7, $actor->userId);
    }

    public function testNormalUserCanOpenProtectedRoute(): void
    {
        $actor = $this->provider(false)->resolve($this->request('GET', '/api/admin/v1/users'));

        self::assertNotNull($actor);
    }

    private function provider(bool $mustChange): SessionPrincipalProvider
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAssociative')->willReturn([
            'id' => 7,
            'nickname' => '管理员',
            'dept_id' => 1,
            'is_super' => true,
            'must_change_password' => $mustChange,
        ]);
        $connection->method('fetchFirstColumn')->willReturn([]);
        $authenticator = new class () implements Authenticator {
            public function authenticate(string $token): AuthenticatedUser
            {
                return new AuthenticatedUser('7', 1);
            }
        };

        return new SessionPrincipalProvider($connection, $authenticator);
    }

    private function request(string $method, string $path): Request
    {
        return new Request($method . ' ' . $path . " HTTP/1.1\r\nHost: example.test\r\nCookie: sandadmin_session=test-token\r\n\r\n");
    }
}
