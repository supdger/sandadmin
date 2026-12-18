<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Auth;

use Sandadmin\Domain\Exception\SessionExpiredException;
use Sandadmin\Infra\Auth\SessionAuthenticator;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Module\Auth\AdminInitializer;
use Sandadmin\Module\Auth\AuthLoginException;
use Sandadmin\Module\Auth\LoginService;
use Sandadmin\Module\Org\OrgAudit;
use Sandadmin\Module\Org\OrgIdempotency;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Module\Org\UserService;
use Sandadmin\Tests\Integration\Module\Org\OrgCase;
use Sandadmin\Tests\Integration\Support\IntegrationSnowflakeFactory;

/** 真实账号口令闭环：初始化、登录、签发服务端会话、登出吊销。 */
final class AuthFlowTest extends OrgCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!isset($this->conn)) {
            return;
        }
        IntegrationSnowflakeFactory::ensureRuntime();
        $this->conn->executeStatement('DELETE FROM sand_system_session');
        $this->conn->executeStatement('DELETE FROM sand_system_login_log');
        $this->conn->executeStatement('DELETE FROM sand_system_installation');
    }

    public function testInitializerCreatesAdminAndNeverOverwritesPassword(): void
    {
        $initializer = new AdminInitializer($this->conn);
        $password = 'Aa1' . bin2hex(random_bytes(6));
        $otherPassword = 'Bb2' . bin2hex(random_bytes(6));

        $created = $initializer->initialize('admin', $password, '13900001111');
        self::assertTrue($created['created']);
        self::assertIsInt($created['user_id']);

        $hash = $this->conn->fetchOne('SELECT password_hash FROM sand_system_user WHERE username = ?', ['admin']);
        self::assertIsString($hash);
        self::assertTrue(password_verify($password, $hash));
        self::assertSame('completed', $this->conn->fetchOne('SELECT setup_state FROM sand_system_installation WHERE id = 1'));

        $again = $initializer->initialize('admin', $otherPassword, '13900001111');
        self::assertFalse($again['created']);
        $unchanged = $this->conn->fetchOne('SELECT password_hash FROM sand_system_user WHERE username = ?', ['admin']);
        self::assertSame($hash, $unchanged);
        self::assertFalse(password_verify($otherPassword, $unchanged));
    }

    public function testLoginIssuesServerSessionAndLogoutRevokesIt(): void
    {
        $password = 'Aa1' . bin2hex(random_bytes(6));
        (new AdminInitializer($this->conn))->initialize('admin', $password, '13900001111');
        $service = new LoginService($this->conn, $this->users());

        $result = $service->login('admin', $password, '127.0.0.1', 'phpunit', 'phpunit');
        self::assertSame('Bearer', $result['token_type']);
        self::assertGreaterThan(0, $result['expires_in']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $result['session_token']);
        self::assertSame(1, $this->countRows(
            'SELECT COUNT(*) FROM sand_system_session WHERE token_hash = ? AND revoked_time IS NULL',
            [hash('sha256', $result['session_token'])],
        ));
        self::assertSame(1, $this->countRows(
            'SELECT COUNT(*) FROM sand_system_login_log WHERE username_input = ? AND succeeded',
            ['admin'],
        ));

        $authenticated = (new SessionAuthenticator($this->conn))->authenticate($result['session_token']);
        self::assertSame((string) $result['user_id'], $authenticated->id);

        $service->logout($result['session_token']);
        self::assertSame(1, $this->countRows(
            'SELECT COUNT(*) FROM sand_system_session WHERE token_hash = ? AND revoked_reason = ?',
            [hash('sha256', $result['session_token']), 'logout'],
        ));
        try {
            (new SessionAuthenticator($this->conn))->authenticate($result['session_token']);
            self::fail('登出后的会话必须不能再认证');
        } catch (SessionExpiredException) {
            self::addToAssertionCount(1);
        }
    }

    public function testBadPasswordDoesNotIssueSession(): void
    {
        $password = 'Aa1' . bin2hex(random_bytes(6));
        (new AdminInitializer($this->conn))->initialize('admin', $password, '13900001111');
        $service = new LoginService($this->conn, $this->users());

        try {
            $service->login('admin', 'wrong-password', '127.0.0.1', 'phpunit', 'phpunit');
            self::fail('错误口令必须拒绝');
        } catch (AuthLoginException $error) {
            self::assertSame(401, $error->httpStatus);
        }
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM sand_system_session'));
        self::assertSame(1, $this->countRows(
            'SELECT COUNT(*) FROM sand_system_login_log WHERE reason = ?',
            ['bad_password'],
        ));
    }

    public function testEmptyPasswordHashNeverIssuesSession(): void
    {
        $password = 'Aa1' . bin2hex(random_bytes(6));
        (new AdminInitializer($this->conn))->initialize('admin', $password, '13900001111');
        $this->conn->executeStatement('UPDATE sand_system_user SET password_hash = ? WHERE username = ?', ['', 'admin']);
        $service = new LoginService($this->conn, $this->users());

        try {
            $service->login('admin', $password, '127.0.0.1', 'phpunit', 'phpunit');
            self::fail('空口令哈希必须拒绝');
        } catch (AuthLoginException $error) {
            self::assertSame(401, $error->httpStatus);
        }
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM sand_system_session'));
        self::assertSame(1, $this->countRows(
            'SELECT COUNT(*) FROM sand_system_login_log WHERE reason = ?',
            ['bad_password'],
        ));
    }

    public function testMissingMysqlIdLeaseReturnsDependencyFailure(): void
    {
        if (!SqlDialect::fromConnection($this->conn)->isMysql()) {
            self::markTestSkipped('只有 MySQL 兼容写点需要显式发号');
        }
        $password = 'Aa1' . bin2hex(random_bytes(6));
        (new AdminInitializer($this->conn))->initialize('admin', $password, '13900001111');
        $service = new LoginService($this->conn, $this->users());
        SnowflakeRuntime::reset();

        try {
            try {
                $service->login('admin', $password, '127.0.0.1', 'phpunit', 'phpunit');
                self::fail('缺少发号许可时必须按依赖不可用拒绝');
            } catch (AuthLoginException $error) {
                self::assertSame(503, $error->httpStatus);
                self::assertSame('DEPENDENCY_UNAVAILABLE', $error->errorCode);
            }
        } finally {
            IntegrationSnowflakeFactory::ensureRuntime();
        }
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM sand_system_session'));
    }

    /** @param array<int<0, max>|string, mixed> $params */
    private function countRows(string $sql, array $params = []): int
    {
        return OrgSql::int($this->conn->fetchOne($sql, $params));
    }

    private function users(): UserService
    {
        return new UserService($this->conn, new OrgAudit($this->conn), new OrgIdempotency(null));
    }
}
