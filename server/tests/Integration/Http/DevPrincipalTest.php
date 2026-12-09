<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Http;

use Sandadmin\Domain\Auth\SessionCookie;
use Sandadmin\Http\DevPrincipal;
use Sandadmin\Tests\Integration\Module\Org\OrgCase;
use support\Request;

/** 开发登录身份必须用落库令牌验票；普通浏览器会话永远优先于混带的 Bearer。 */
final class DevPrincipalTest extends OrgCase
{
    protected function tearDown(): void
    {
        putenv('SAND_DEV_LOGIN');
        parent::tearDown();
    }

    public function testValidStoredDevLoginTokenResolvesBoundUser(): void
    {
        putenv('SAND_DEV_LOGIN=1');
        [$userId, , $token] = $this->devTokenFixture('开发合法');

        $actor = (new DevPrincipal($this->conn))->resolve($this->request(['Authorization' => 'Bearer ' . $token]));

        self::assertNotNull($actor);
        self::assertSame($userId, $actor->userId);
        self::assertSame('开发合法', $actor->name);
    }

    public function testDevTokenDiesWhenCredentialVersionMoves(): void
    {
        putenv('SAND_DEV_LOGIN=1');
        [$userId, , $token] = $this->devTokenFixture('开发过期');
        $this->conn->executeStatement('UPDATE sand_system_user SET authz_version = authz_version + 1 WHERE id = ?', [$userId]);

        self::assertNull((new DevPrincipal($this->conn))->resolve($this->request(['Authorization' => 'Bearer ' . $token])));
    }

    public function testInvalidOrForeignMachineTokenDoesNotResolveDevAdmin(): void
    {
        putenv('SAND_DEV_LOGIN=1');
        $deptId = $this->addDept('开发身份部');
        $userId = $this->addUser($deptId, '13877700002', '开发无效');
        $token = str_repeat('b', 64);
        $this->conn->insert('sand_system_api_token', [
            'user_id' => $userId,
            'token_hash' => hash('sha256', $token),
            'name' => '普通机器令牌',
            'scopes' => json_encode(['system:user:index']),
            'permissions' => json_encode(['system:user:index']),
            'credential_version' => 1,
            'expire_time' => gmdate('Y-m-d H:i:s', time() + 3600),
        ]);

        self::assertNull((new DevPrincipal($this->conn))->resolve($this->request(['Authorization' => 'Bearer ' . $token])));
        self::assertNull((new DevPrincipal($this->conn))->resolve($this->request(['Authorization' => 'Bearer ' . str_repeat('c', 64)])));
    }

    public function testAuthenticatedNormalSessionWinsOverMixedBearerToken(): void
    {
        putenv('SAND_DEV_LOGIN=1');
        [, , $devToken] = $this->devTokenFixture('开发账号');
        $deptId = $this->addDept('普通会话部');
        $normalUserId = $this->addUser($deptId, '13877700003', '普通账号');
        $sessionToken = bin2hex(random_bytes(32));
        $this->conn->insert('sand_system_session', [
            'user_id' => $normalUserId,
            'token_hash' => hash('sha256', $sessionToken),
            'auth_method' => 'password',
            'ip' => '127.0.0.1',
            'credential_version' => 1,
            'expire_time' => gmdate('Y-m-d H:i:s', time() + 3600),
        ]);

        $actor = (new DevPrincipal($this->conn))->resolve($this->request([
            'Authorization' => 'Bearer ' . $devToken,
            'Cookie' => SessionCookie::NAME . '=' . $sessionToken,
        ]));

        self::assertNotNull($actor);
        self::assertSame($normalUserId, $actor->userId);
        self::assertSame('普通账号', $actor->name);
        self::assertFalse($actor->isSuper);
    }

    /** @return array{int, string, string} */
    private function devTokenFixture(string $nickname): array
    {
        $deptId = $this->addDept('开发身份部');
        $userId = $this->addUser($deptId, '13877700001', $nickname);
        $token = bin2hex(random_bytes(32));
        $this->conn->insert('sand_system_api_token', [
            'user_id' => $userId,
            'token_hash' => hash('sha256', $token),
            'name' => '本机开发登录',
            'scopes' => json_encode(['DEV-LOGIN']),
            'permissions' => json_encode([]),
            'credential_version' => 1,
            'expire_time' => gmdate('Y-m-d H:i:s', time() + 3600),
        ]);

        return [$userId, $nickname, $token];
    }

    /** @param array<string, string> $headers */
    private function request(array $headers): Request
    {
        $buffer = "GET /api/admin/v1/me HTTP/1.1\r\nHost: localhost\r\n";
        foreach ($headers as $name => $value) {
            $buffer .= $name . ': ' . $value . "\r\n";
        }
        $buffer .= "\r\n";

        return new class($buffer) extends Request {
            public function getRemoteIp(): string
            {
                return '127.0.0.1';
            }
        };
    }
}
