<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Org;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Sandadmin\Domain\Auth\AuthzVersionValidator;
use Sandadmin\Domain\Auth\SessionCookie;
use Sandadmin\Domain\Auth\VersionedAuthenticator;
use Sandadmin\Domain\Exception\SessionExpiredException;
use Sandadmin\Infra\Auth\DbalAuthzReader;
use Sandadmin\Infra\Auth\DbalSessionAuthenticator;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Auth\DirectAuthzTrigger;
use Sandadmin\Http\McpController;
use Sandadmin\Http\SessionPrincipal;
use Sandadmin\Infra\Mcp\Biz\OrgActorSource;
use Sandadmin\Infra\Mcp\DbalTokenVerifier;
use Sandadmin\Module\Org\ApiTokenService;
use Sandadmin\Module\Org\AuthzVersionService;
use Sandadmin\Module\Org\OrgAudit;
use Sandadmin\Module\Org\OrgIdempotency;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Module\Org\UserService;
use support\Request;

/** 双库凭证版本验收：会话与机器令牌两类真实入口都必须拒绝旧凭证、故障存储和版本回退。 */
final class CredentialVersionFlowTest extends OrgCase
{
    public function testSessionCredentialVersionIsIndependentAndStaleOrRollbackIsRejected(): void
    {
        $deptId = $this->addDept('凭证部门');
        $userId = $this->addUser($deptId, '13711000001', '凭证用户');
        $this->conn->executeStatement(
            'UPDATE sand_system_user SET password_hash = ? WHERE id = ?',
            [password_hash('Alpha12345', PASSWORD_ARGON2ID), $userId],
        );
        $users = new UserService($this->conn, new OrgAudit($this->conn), new OrgIdempotency(null));
        $issued = $users->changePassword($userId, 'Alpha12345', 'Beta123456', '127.0.0.1', '集成测试');
        $token = $issued['token'];
        $credentialVersion = OrgSql::int($this->conn->fetchOne(
            'SELECT credential_version FROM sand_system_session WHERE token_hash = ?',
            [hash('sha256', $token)],
        ));
        self::assertSame(2, $credentialVersion, '签发必须持久化改密后最新权威版本的独立快照');

        $authenticator = $this->sessionAuthenticator();
        self::assertSame(2, $authenticator->authenticate($token)->authzVersion);
        $principal = SessionPrincipal::fromConnection($this->conn)->resolve($this->sessionRequest($token));
        self::assertNotNull($principal);
        self::assertSame($userId, $principal->userId);

        $versions = new AuthzVersionService($this->conn);
        $versions->bumpUsers([$userId], AuthzVersionService::CAUSE_USER_ROLES_CHANGED);
        try {
            $authenticator->authenticate($token);
            self::fail('权限递增后的旧会话凭证不能被放行');
        } catch (SessionExpiredException) {
        }
        self::assertNull(SessionPrincipal::fromConnection($this->conn)->resolve($this->sessionRequest($token)));

        $rollbackToken = bin2hex(random_bytes(32));
        $this->conn->insert('sand_system_session', [
            'user_id' => $userId,
            'token_hash' => hash('sha256', $rollbackToken),
            'auth_method' => 'password',
            'ip' => '127.0.0.1',
            'credential_version' => 3,
            'expire_time' => (new \DateTimeImmutable('+1 day'))->format('Y-m-d H:i:s'),
        ]);
        $this->conn->executeStatement('UPDATE sand_system_user SET authz_version = 2 WHERE id = ?', [$userId]);
        try {
            $authenticator->authenticate($rollbackToken);
            self::fail('权威版本回退后，携带较高版本的凭证也不能被放行');
        } catch (SessionExpiredException) {
        }
    }

    public function testMachineTokenCredentialVersionIsIndependentAndStaleOrRollbackIsRejected(): void
    {
        $deptId = $this->addDept('机器部门');
        $userId = $this->addUser($deptId, '13711000002', '机器用户');
        $roleId = $this->addRole('机器角色', 'self');
        $this->conn->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $roleId]);
        $this->conn->insert('sand_system_role_permission', ['role_id' => $roleId, 'permission_code' => 'system:user:index']);

        $issuer = new ApiTokenService($this->conn);
        $first = $issuer->issue($userId, '集成机器', ['mcp:read'], ['system:user:index'], 30);
        self::assertSame(1, OrgSql::int($this->conn->fetchOne(
            'SELECT credential_version FROM sand_system_api_token WHERE id = ?',
            [$first->id],
        )));
        $verifier = DbalTokenVerifier::fromConnection($this->conn);
        $identity = $verifier->verify($first->token);
        self::assertNotNull($identity);
        self::assertSame(['system:user:index'], $identity->permissions);
        self::assertSame('user:' . $userId, $identity->subject);
        $actor = (new OrgActorSource())->resolve($identity, $this->conn);
        self::assertNotNull($actor);
        self::assertTrue($actor->can('system:user:index'));

        $versions = new AuthzVersionService($this->conn);
        $versions->bumpUsers([$userId], AuthzVersionService::CAUSE_USER_ROLES_CHANGED);
        self::assertNull($verifier->verify($first->token), '权限递增后的旧机器令牌不能被放行');
        self::assertSame(401, $this->machineEntry($verifier, $first->token)->getStatusCode(), '真实 MCP 入口必须拒绝旧机器令牌');

        $second = $issuer->issue($userId, '回退校验', ['mcp:read'], ['system:user:index'], 30);
        self::assertNotNull($verifier->verify($second->token));
        $this->conn->executeStatement('UPDATE sand_system_user SET authz_version = 1 WHERE id = ?', [$userId]);
        self::assertNull($verifier->verify($second->token), '权威版本回退后，携带较高版本的机器令牌不能被放行');
        self::assertSame(401, $this->machineEntry($verifier, $second->token)->getStatusCode(), '真实 MCP 入口必须拒绝版本回退凭证');
    }

    public function testStorageFailureFailsClosedOnBothEntries(): void
    {
        [$empty, $cleanup] = self::emptyDatabaseConnection();
        try {
            try {
                (new DbalSessionAuthenticator($empty))->authenticate(bin2hex(random_bytes(32)));
                self::fail('会话存储故障不能把凭证当有效');
            } catch (TableNotFoundException) {
            }

            $machineVerifier = DbalTokenVerifier::fromConnection($empty);
            $machineToken = bin2hex(random_bytes(32));
            self::assertNull($machineVerifier->verify($machineToken));
            self::assertSame(401, $this->machineEntry($machineVerifier, $machineToken)->getStatusCode());
            self::assertNull(SessionPrincipal::fromConnection($empty)->resolve($this->sessionRequest(bin2hex(random_bytes(32)))));
        } finally {
            $cleanup();
        }
    }


    /**
     * 空库故障注入使用同一数据库服务上的真实临时库，不用 SQLite 内存替身。
     *
     * @return array{0: \Doctrine\DBAL\Connection, 1: \Closure(): void}
     */
    private static function emptyDatabaseConnection(): array
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $params = DatabaseUrlParser::parse($url);
        $driver = $params['driver'] ?? '';
        $adminParams = $params;
        if ($driver === 'pdo_pgsql') {
            $adminParams['dbname'] = 'postgres';
        }
        $name = 'sand_authz_failure_' . bin2hex(random_bytes(5));
        $admin = DriverManager::getConnection($adminParams);
        $admin->executeStatement('CREATE DATABASE ' . $name);
        $emptyParams = $params;
        $emptyParams['dbname'] = $name;
        $empty = DriverManager::getConnection($emptyParams);

        $cleanup = static function () use ($empty, $admin, $name, $driver): void {
            $empty->close();
            $drop = 'DROP DATABASE IF EXISTS ' . $name;
            if ($driver === 'pdo_pgsql') {
                $drop .= ' WITH (FORCE)';
            }
            $admin->executeStatement($drop);
            $admin->close();
        };

        return [$empty, $cleanup];
    }

    private function machineEntry(DbalTokenVerifier $verifier, string $token): \support\Response
    {
        return (new McpController(verifier: $verifier))->handle(new Request(
            "POST /api/admin/mcp HTTP/1.1\r\nHost: example.test\r\nAuthorization: Bearer "
            . $token . "\r\nContent-Type: application/json\r\nContent-Length: 2\r\n\r\n{}",
        ));
    }

    private function sessionRequest(string $token): Request
    {
        return new Request(
            "GET /api/admin/v1/users HTTP/1.1\r\nHost: example.test\r\nCookie: "
            . SessionCookie::NAME . '=' . $token . "\r\n\r\n",
        );
    }

    private function sessionAuthenticator(): VersionedAuthenticator
    {
        $validator = new AuthzVersionValidator(new DbalAuthzReader($this->conn), new DirectAuthzTrigger());

        return new VersionedAuthenticator(new DbalSessionAuthenticator($this->conn), $validator);
    }
}
