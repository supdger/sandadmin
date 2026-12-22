<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Security;

use PHPUnit\Framework\Attributes\Group;
use Sandadmin\Domain\Exception\SessionExpiredException;
use Sandadmin\Domain\Exception\UnauthenticatedException;
use Sandadmin\Http\Middleware\RateLimitMiddleware;
use Sandadmin\Infra\Auth\SessionAuthenticator;
use Sandadmin\Infra\Security\DatabaseLimitStore;
use Sandadmin\Module\Auth\AuthLoginException;
use Sandadmin\Module\Org\OrgSql;
use Webman\Context;
use Webman\Http\Request;
use Webman\Http\Response;

#[Group('security')]
final class AuthenticationSecurityTest extends SecurityCase
{
    protected function tearDown(): void
    {
        Context::destroy();
        parent::tearDown();
    }

    public function testInvalidTokensRejected(): void
    {
        $deptId = $this->addDept('安测认证部');
        $userId = $this->addUser($deptId, '13800121001', '安测认证员');
        $authenticator = new SessionAuthenticator($this->conn);
        $caught = 0;

        try {
            $authenticator->authenticate('not-a-session-token');
            self::fail('畸形令牌必须拒绝');
        } catch (UnauthenticatedException) {
            $caught++;
        }
        try {
            $authenticator->authenticate(str_repeat('a', 64));
            self::fail('伪造令牌必须拒绝');
        } catch (UnauthenticatedException) {
            $caught++;
        }

        $expiredToken = bin2hex(random_bytes(32));
        $this->kernel->users->issueSession($userId, $expiredToken, '127.0.0.1', 'phpunit');
        $this->conn->executeStatement(
            'UPDATE sand_system_session SET create_time = :created, expire_time = :expired WHERE token_hash = :hash',
            ['created' => '1999-01-01 00:00:00', 'expired' => '2000-01-01 00:00:00', 'hash' => hash('sha256', $expiredToken)],
        );
        try {
            $authenticator->authenticate($expiredToken);
            self::fail('过期令牌必须拒绝');
        } catch (SessionExpiredException) {
            $caught++;
        }
        self::assertSame(3, $caught);
    }

    public function testRepeatedLogoutRevokesSession(): void
    {
        $deptId = $this->addDept('安测登出部');
        $this->addUser($deptId, '13800121002', '安测登出员');
        $service = $this->logins();
        $result = $service->login('13800121002', self::PASSWORD, $this->verifiedTicket($service), '127.0.0.1', 'phpunit', 'phpunit');
        $token = $result['session_token'];
        $authenticator = new SessionAuthenticator($this->conn);
        self::assertNotSame('', $authenticator->authenticate($token)->id);

        $service->logout($token);
        $service->logout($token);

        try {
            $authenticator->authenticate($token);
            self::fail('已登出令牌必须拒绝');
        } catch (SessionExpiredException) {
        }
    }


    public function testCredentialChangeRevokesSession(): void
    {
        $deptId = $this->addDept('安测吊销部');
        $userId = $this->addUser($deptId, '13800121004', '安测吊销员');
        $service = $this->logins();
        $result = $service->login('13800121004', self::PASSWORD, $this->verifiedTicket($service), '127.0.0.1', 'phpunit', 'phpunit');
        $token = $result['session_token'];
        $authenticator = new SessionAuthenticator($this->conn);
        self::assertSame($userId, OrgSql::int($authenticator->authenticate($token)->id));

        $superId = $this->addUser($deptId, '13800121005', '安测超管', true);
        $superSessionId = $this->addSession($superId, true);
        $super = $this->actorForWithSession($superId, $superSessionId);
        $this->kernel->users->resetPassword($userId, 'Newpass123', $super, 'req-sec-revoke', '127.0.0.1', 'phpunit');

        try {
            $authenticator->authenticate($token);
            self::fail('重置密码后旧会话必须失效');
        } catch (SessionExpiredException) {
        }
    }

    public function testCaptchaTicketCannotRepeat(): void
    {
        $deptId = $this->addDept('安测票据部');
        $this->addUser($deptId, '13800121003', '安测票据员');
        $service = $this->logins();
        $ticket = $this->verifiedTicket($service);
        $service->login('13800121003', self::PASSWORD, $ticket, '127.0.0.1', 'phpunit', 'phpunit');

        try {
            $service->login('13800121003', self::PASSWORD, $ticket, '127.0.0.1', 'phpunit', 'phpunit');
            self::fail('一次性登录票据不能重用');
        } catch (AuthLoginException $error) {
            self::assertSame(422, $error->httpStatus);
            self::assertSame('CAPTCHA_INVALID', $error->errorCode);
        }
    }

    public function testLoginRateLimited(): void
    {
        $middleware = new RateLimitMiddleware(
            new DatabaseLimitStore($this->conn),
            [
                'public' => ['ip_limit' => 100, 'ip_window_seconds' => 60],
                'captcha' => ['ip_limit' => 100, 'verify_ip_limit' => 100, 'ip_window_seconds' => 60],
                'login' => [
                    'ip_limit' => 100,
                    'ip_window_seconds' => 60,
                    'account_limit' => 2,
                    'account_window_seconds' => 300,
                ],
            ],
            static fn (Request $request): string => '203.0.113.10',
        );
        $statuses = [401, 401];
        $downstream = static function (Request $request) use (&$statuses): Response {
            $status = array_shift($statuses) ?? 500;

            return new Response($status, [], 'bad password');
        };

        self::assertSame(401, $middleware->process($this->loginRequest(), $downstream)->getStatusCode());
        self::assertNotSame(429, $middleware->process($this->loginRequest(), $downstream)->getStatusCode());
        $limited = $middleware->process($this->loginRequest(), $downstream);

        self::assertSame(429, $limited->getStatusCode());
        $body = json_decode($limited->rawBody(), true);
        self::assertIsArray($body);
        self::assertSame('RATE_LIMITED', $body['code'] ?? null);
        self::assertNotNull($limited->getHeader('Retry-After'));
    }

    private function loginRequest(): Request
    {
        $encoded = (string) json_encode(['username' => 'rate-user', 'password' => 'wrong'], JSON_THROW_ON_ERROR);
        $buffer = 'POST /api/admin/v1/auth/login HTTP/1.1' . "\r\n"
            . 'Host: localhost' . "\r\n"
            . 'Content-Type: application/json' . "\r\n"
            . 'Content-Length: ' . strlen($encoded) . "\r\n\r\n" . $encoded;

        return new class($buffer) extends Request {
            public function getRemoteIp(): string
            {
                return '203.0.113.10';
            }
        };
    }
}
