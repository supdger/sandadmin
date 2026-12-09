<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Security;

use ArrayObject;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Sandadmin\Domain\Tenancy\SingleOrgContextProvider;
use Sandadmin\Application\Security\MfaService;
use Sandadmin\Domain\Auth\AuthenticatedUser;
use Sandadmin\Domain\Auth\RequestContext;
use Sandadmin\Domain\Auth\SessionCookie;
use Sandadmin\Domain\Exception\SessionExpiredException;
use Sandadmin\Domain\Security\RecoveryCode;
use Sandadmin\Domain\Security\SecurityUser;
use Sandadmin\Domain\Security\Totp;
use Sandadmin\Infra\Auth\DatabaseSessionAuthenticator;
use Sandadmin\Infra\Crypto\Crypto;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Db\ProcessDatabase;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Security\DbalMfaStore;
use Sandadmin\Infra\Security\DbalSudoStore;
use Sandadmin\Infra\Security\SystemSecurityClock;
use Sandadmin\Http\Middleware\AuthMiddleware;
use Sandadmin\Http\Middleware\MfaEnrollmentMiddleware;
use Sandadmin\Http\Middleware\SudoMiddleware;
use Sandadmin\Http\RequestContextStore;
use Webman\Context;
use Webman\Http\Request;
use Webman\Http\Response;

/**
 * MFA/sudo 核心存储的真实双库集成验证：凭据版本条件更新、TOTP/恢复码单次核销、
 * sudo 窗口绑会话、重置同事务吊销会话，以及正常/过期/已吊销会话认证。
 */
final class DbalSecurityStoreTest extends TestCase
{
    private static ?string $url = null;

    private Connection $conn;

    private ProcessDatabase $database;

    private DbalMfaStore $mfaStore;

    private DbalSudoStore $sudoStore;

    private MfaService $mfa;

    /** @var list<int> */
    private array $userIds = [];

    /** @var list<int> */
    private array $deptIds = [];

    /** @var list<int> */
    private array $roleIds = [];

    public static function setUpBeforeClass(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        self::$url = is_string($url) && $url !== '' ? $url : null;
    }

    protected function setUp(): void
    {
        if (self::$url === null) {
            self::fail('需要 SAND_TEST_DB_URL 指向 PostgreSQL 或 MySQL');
        }
        $this->conn = DriverManager::getConnection(DatabaseUrlParser::parse(self::$url));
        if (!$this->tableExists('sand_system_mfa_credential')) {
            self::fail('需要已应用 0021 双库迁移');
        }
        $this->database = new ProcessDatabase(['url' => self::$url]);
        $this->mfaStore = new DbalMfaStore($this->database);
        $this->sudoStore = new DbalSudoStore($this->database);
        $key = base64_encode(str_repeat('k', 32));
        $this->mfa = new MfaService(
            $this->mfaStore,
            new Crypto(EnvKeyProvider::fromSpec('v1=' . $key, '')),
            new SystemSecurityClock(),
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->conn)) {
            foreach ($this->userIds as $id) {
                $this->conn->executeStatement('DELETE FROM sand_system_user WHERE id = ?', [$id]);
            }
            foreach ($this->roleIds as $id) {
                $this->conn->executeStatement('DELETE FROM sand_system_role WHERE id = ?', [$id]);
            }
            foreach (array_reverse($this->deptIds) as $id) {
                $this->conn->executeStatement('DELETE FROM sand_system_dept WHERE id = ?', [$id]);
            }
            $this->conn->close();
        }
    }

    public function testCredentialVersionAndSecondFactorsAreConsumedAtomically(): void
    {
        $userId = $this->createUser();
        $user = new SecurityUser($userId, 'u' . $userId, false, false);
        $secret = $this->mfa->startEnrollment($user)['secret'];
        $restrictedSession = $this->createSession($userId, str_repeat('4', 64));
        $secondSession = $this->createSession($userId, str_repeat('5', 64));
        foreach ([$restrictedSession, $secondSession] as $sessionId) {
            $this->conn->executeStatement(
                "UPDATE sand_system_session SET access_scope = 'mfa_enroll' WHERE id = ?",
                [$sessionId],
            );
        }
        $code = Totp::codeAt($secret, time());
        $enrolled = $this->mfa->confirmEnrollment($userId, $code, null, $restrictedSession);
        self::assertSame(
            'general',
            $this->conn->fetchOne('SELECT access_scope FROM sand_system_session WHERE id = ?', [$restrictedSession]),
        );
        self::assertSame(
            'mfa_enroll',
            $this->conn->fetchOne('SELECT access_scope FROM sand_system_session WHERE id = ?', [$secondSession]),
            '一次绑定只能提升完成验证的当前会话，不能把另一台设备一起放开',
        );

        $credential = $this->mfaStore->findCredential($userId);
        self::assertNotNull($credential);
        self::assertSame(1, $credential->credentialVersion);
        $digest = RecoveryCode::digest($enrolled['recovery_codes'][0]);
        self::assertNotNull($digest);
        self::assertTrue($this->mfaStore->consumeRecoveryCode($userId, $digest));
        self::assertFalse($this->mfaStore->consumeRecoveryCode($userId, $digest));

        $beforeSecret = $this->conn->fetchOne('SELECT secret_ciphertext FROM sand_system_mfa_credential WHERE user_id = ?', [$userId]);
        $replacement = $this->mfa->startRebindEnrollment($user, $restrictedSession)['secret'];
        $rebound = $this->mfaStore->findCredential($userId);
        self::assertNotNull($rebound);
        self::assertSame(2, $rebound->credentialVersion);
        self::assertNotNull($rebound->pendingSecretCiphertext);
        self::assertSame($restrictedSession, $rebound->pendingSessionId);
        self::assertSame($beforeSecret, $this->conn->fetchOne('SELECT secret_ciphertext FROM sand_system_mfa_credential WHERE user_id = ?', [$userId]));

        $nextCounter = intdiv(time(), Totp::PERIOD_SECONDS) + 1;
        $replacementKey = Totp::base32Decode($replacement);
        self::assertNotNull($replacementKey);
        $replacementCode = Totp::codeForCounter($replacementKey, $nextCounter);
        try {
            $this->mfa->confirmEnrollment($userId, $replacementCode, null, $secondSession);
            self::fail('重绑确认不能换到非发起会话');
        } catch (\Throwable) {
            // 会话不匹配必须失败，下面用发起会话完成原子替换。
        }
        $this->mfa->confirmEnrollment($userId, $replacementCode, null, $restrictedSession);
        $after = $this->conn->fetchAssociative('SELECT secret_ciphertext, pending_secret_ciphertext, pending_session_id, pending_expire_time FROM sand_system_mfa_credential WHERE user_id = ?', [$userId]);
        self::assertIsArray($after);
        self::assertNotSame($beforeSecret, $after['secret_ciphertext']);
        self::assertNull($after['pending_secret_ciphertext']);
        self::assertNull($after['pending_session_id']);
        self::assertNull($after['pending_expire_time']);

        $credential = $this->mfaStore->findCredential($userId);
        self::assertNotNull($credential);
        self::assertSame(3, $credential->credentialVersion);
        $consumeCounter = ($credential->lastTotpCounter ?? 0) + 10;
        self::assertTrue($this->mfaStore->consumeTotpCounter($userId, $consumeCounter, 3));
        self::assertFalse($this->mfaStore->consumeTotpCounter($userId, $consumeCounter - 1, 3));
        self::assertNotSame($secret, $replacement);
    }

    public function testConcurrentTotpAndRecoveryConsumptionOnlyWinsOnce(): void
    {
        if (!function_exists('pcntl_fork')) {
            self::fail('需要 pcntl 验证并发核销');
        }
        $userId = $this->createUser();
        $user = new SecurityUser($userId, 'u' . $userId, false, false);
        $secret = $this->mfa->startEnrollment($user)['secret'];
        $enrolled = $this->mfa->confirmEnrollment($userId, Totp::codeAt($secret, time()));
        $credential = $this->mfaStore->findCredential($userId);
        self::assertNotNull($credential);
        $counter = ($credential->lastTotpCounter ?? 0) + 100;
        $digest = RecoveryCode::digest($enrolled['recovery_codes'][0]);
        self::assertNotNull($digest);

        self::assertSame(1, $this->consumeTotpInChildren($userId, $counter, $credential->credentialVersion));
        self::assertSame(1, $this->consumeRecoveryInChildren($userId, $digest));
    }

    public function testResetMfaRevokesSessionsAndSudoWindowsInOneStoreTransaction(): void
    {
        $userId = $this->createUser();
        $user = new SecurityUser($userId, 'u' . $userId, false, false);
        $secret = $this->mfa->startEnrollment($user)['secret'];
        $this->mfa->confirmEnrollment($userId, Totp::codeAt($secret, time()));
        $sessionId = $this->createSession($userId, str_repeat('a', 64));
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        self::assertTrue($this->sudoStore->grantSudo($userId, $sessionId, $now->add(new \DateInterval('PT10M')), $now, 'general'));
        self::assertTrue($this->sudoStore->isSudoActive($userId, $sessionId, $now));

        $this->mfa->resetMfa($userId);

        $row = $this->conn->fetchAssociative('SELECT revoked_reason, sudo_until_time, sudo_scope FROM sand_system_session WHERE id = ?', [$sessionId]);
        self::assertIsArray($row);
        self::assertSame('mfa_reset', $row['revoked_reason']);
        self::assertNull($row['sudo_until_time']);
        self::assertNull($row['sudo_scope']);
        self::assertNull($this->mfaStore->findCredential($userId));
        self::assertFalse($this->sudoStore->isSudoActive($userId, $sessionId, $now));
    }

    public function testSudoScopesAndDatabaseSessionAuthentication(): void
    {
        $userId = $this->createUser();
        $token = str_repeat('b', 64);
        $sessionId = $this->createSession($userId, $token);
        $authenticator = new DatabaseSessionAuthenticator($this->conn);
        $authenticated = $authenticator->authenticate($token);
        self::assertSame((string) $userId, $authenticated->id);
        self::assertSame($sessionId, $authenticated->sessionId);

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        self::assertTrue($this->sudoStore->grantSudo($userId, $sessionId, $now->add(new \DateInterval('PT10M')), $now, 'general'));
        self::assertTrue($this->sudoStore->isSudoActive($userId, $sessionId, $now));

        $rebindToken = str_repeat('c', 64);
        $rebindSession = $this->createSession($userId, $rebindToken);
        self::assertTrue($this->sudoStore->grantSudo($userId, $rebindSession, $now->add(new \DateInterval('PT3M')), $now, 'mfa_rebind'));
        self::assertFalse($this->sudoStore->isSudoActive($userId, $rebindSession, $now));
        self::assertTrue($this->sudoStore->isRebindActive($userId, $rebindSession, $now));

        $expiredToken = str_repeat('d', 64);
        $expiredSession = $this->createSession($userId, $expiredToken);
        $this->backdateSession($expiredSession);
        self::assertFalse($this->sudoStore->grantSudo($userId, $expiredSession, $now->add(new \DateInterval('PT10M')), $now, 'general'));
        try {
            $authenticator->authenticate($expiredToken);
            self::fail('过期会话不应通过认证');
        } catch (SessionExpiredException) {
        }

        $revokedToken = str_repeat('e', 64);
        $revokedSession = $this->createSession($userId, $revokedToken);
        $this->conn->executeStatement(
            "UPDATE sand_system_session SET revoked_time = CURRENT_TIMESTAMP, revoked_reason = 'logout' WHERE id = ?",
            [$revokedSession],
        );
        self::assertFalse($this->sudoStore->grantSudo($userId, $revokedSession, $now->add(new \DateInterval('PT10M')), $now, 'general'));
        try {
            $authenticator->authenticate($revokedToken);
            self::fail('吊销会话不应通过认证');
        } catch (SessionExpiredException) {
        }
    }

    public function testRealSessionAuthenticationFeedsSudoRouteGate(): void
    {
        $userId = $this->createUser();
        $token = str_repeat('f', 64);
        $sessionId = $this->createSession($userId, $token);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        self::assertTrue($this->sudoStore->grantSudo($userId, $sessionId, $now->add(new \DateInterval('PT10M')), $now, 'general'));

        $response = $this->dispatchSessionGate($token);
        self::assertSame(204, $response->getStatusCode());

        $expiredToken = str_repeat('1', 64);
        $this->backdateSession($this->createSession($userId, $expiredToken));
        $expiredResponse = $this->dispatchSessionGate($expiredToken);
        self::assertSame(401, $expiredResponse->getStatusCode(), '过期会话不应进入 sudo 路由');

        $revokedToken = str_repeat('2', 64);
        $revokedSession = $this->createSession($userId, $revokedToken);
        $this->conn->executeStatement(
            "UPDATE sand_system_session SET revoked_time = CURRENT_TIMESTAMP, revoked_reason = 'logout' WHERE id = ?",
            [$revokedSession],
        );
        $revokedResponse = $this->dispatchSessionGate($revokedToken);
        self::assertSame(401, $revokedResponse->getStatusCode(), '吊销会话不应进入 sudo 路由');
    }

    public function testGeneratedSudoRoutesAuthenticateBeforeSudoGate(): void
    {
        $routes = file_get_contents(__DIR__ . '/../../../../config/route.generated.php');
        self::assertIsString($routes);
        self::assertStringContainsString(
            "Route::post('/api/admin/v1/users', [OrgController::class, 'usersStore'])->middleware([AuthMiddleware::class, SudoMiddleware::class]);",
            $routes,
        );
        self::assertStringContainsString(
            "Route::delete('/api/admin/v1/users/{user_id}/mfa', [SecurityController::class, 'resetUserMfa'])->middleware([AuthMiddleware::class, SudoMiddleware::class]);",
            $routes,
        );
        self::assertStringContainsString(
            "Route::post('/api/admin/v1/auth/sudo', [SecurityController::class, 'verifySudo'])->middleware([AuthMiddleware::class]);",
            $routes,
        );
    }

    public function testRestrictedMfaEnrollmentSessionIsConfinedAtServerGate(): void
    {
        $userId = $this->createUser();
        $token = str_repeat('3', 64);
        $sessionId = $this->createSession($userId, $token);
        $this->conn->executeStatement(
            "UPDATE sand_system_session SET access_scope = 'mfa_enroll' WHERE id = ?",
            [$sessionId],
        );
        $middleware = new MfaEnrollmentMiddleware(new RequestContextStore(), $this->database);

        $blocked = $middleware->process(
            $this->cookieRequest('/api/admin/v1/users', $token),
            static fn (Request $current): Response => new Response(204),
        );
        self::assertSame(403, $blocked->getStatusCode());
        $body = json_decode((string) $blocked->rawBody(), true);
        self::assertIsArray($body);
        self::assertSame('MFA_ENROLLMENT_REQUIRED', $body['code']);

        $allowed = $middleware->process(
            $this->cookieRequest('/api/admin/v1/me/mfa/enrollments', $token),
            static fn (Request $current): Response => new Response(204),
        );
        self::assertSame(204, $allowed->getStatusCode());
        $profile = $middleware->process(
            $this->cookieRequest('/api/admin/v1/me/profile', $token),
            static fn (Request $current): Response => new Response(204),
        );
        self::assertSame(204, $profile->getStatusCode());

        $this->conn->executeStatement(
            "UPDATE sand_system_session SET access_scope = 'general' WHERE id = ?",
            [$sessionId],
        );
        $general = $middleware->process(
            $this->cookieRequest('/api/admin/v1/users', $token),
            static fn (Request $current): Response => new Response(204),
        );
        self::assertSame(204, $general->getStatusCode());
    }

    public function testResetMfaTargetTierAndDataScopeChecks(): void
    {
        $rootDept = $this->createDept('root' . bin2hex(random_bytes(3)));
        $childDept = $this->createDept('child' . bin2hex(random_bytes(3)), $rootDept);
        $otherDept = $this->createDept('other' . bin2hex(random_bytes(3)));
        $operator = $this->createUser($rootDept);
        $childTarget = $this->createUser($childDept);
        $otherTarget = $this->createUser($otherDept);
        $adminTarget = $this->createUser($rootDept, false, true);
        $superOperator = $this->createUser($otherDept, true);
        $roleId = $this->createRole('dept_and_child');
        $this->conn->insert('sand_system_user_role', ['user_id' => $operator, 'role_id' => $roleId]);

        self::assertTrue($this->mfaStore->canResetMfa($operator, $childTarget));
        self::assertFalse($this->mfaStore->canResetMfa($operator, $otherTarget));
        self::assertFalse($this->mfaStore->canResetMfa($operator, $adminTarget));
        self::assertFalse($this->mfaStore->canResetMfa($operator, $operator));
        self::assertTrue($this->mfaStore->canResetMfa($superOperator, $adminTarget));
    }

    private function dispatchSessionGate(string $token): Response
    {
        $request = $this->cookieRequest('/api/admin/v1/users', $token);
        $authenticator = new DatabaseSessionAuthenticator($this->conn);
        $auth = new AuthMiddleware($authenticator, new RequestContextStore(), orgProvider: new SingleOrgContextProvider());
        $sudo = new SudoMiddleware($this->sudoStore, new SystemSecurityClock(), new RequestContextStore());

        return $auth->process(
            $request,
            static fn (Request $current): Response => $sudo->process(
                $current,
                static fn (Request $authenticated): Response => new Response(204),
            ),
        );
    }

    private function cookieRequest(string $path, string $token): Request
    {
        Context::destroy();
        $request = new Request(
            'GET ' . $path . " HTTP/1.1\r\nHost: localhost\r\nCookie: " . SessionCookie::NAME . '=' . $token . "\r\n\r\n",
        );
        Context::reset(new ArrayObject([Request::class => $request], ArrayObject::ARRAY_AS_PROPS));

        return $request;
    }

    private function consumeTotpInChildren(int $userId, int $counter, int $version): int
    {
        return $this->runConsumers('totp', $userId, (string) $counter, (string) $version);
    }

    private function consumeRecoveryInChildren(int $userId, string $digest): int
    {
        return $this->runConsumers('recovery', $userId, $digest, '');
    }

    private function runConsumers(string $mode, int $userId, string $firstArgument, string $secondArgument): int
    {
        if (self::$url === null) {
            throw new \RuntimeException('缺少测试数据库地址');
        }
        $processes = [];
        for ($worker = 0; $worker < 4; $worker++) {
            $command = implode(' ', array_map('escapeshellarg', [
                PHP_BINARY,
                __DIR__ . '/security-consume-runner.php',
                self::$url,
                $mode,
                (string) $userId,
                $firstArgument,
                $secondArgument,
            ]));
            $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            if (!is_resource($process)) {
                throw new \RuntimeException('并发核销子进程启动失败');
            }
            $processes[] = $process;
        }
        $succeeded = 0;
        foreach ($processes as $process) {
            $code = proc_close($process);
            self::assertContains($code, [0, 2]);
            if ($code === 0) {
                $succeeded++;
            }
        }

        return $succeeded;
    }

    private function createDept(string $name, ?int $parentId = null): int
    {
        $row = $this->dialect()->insertAndReturn(
            $this->conn,
            'INSERT INTO sand_system_dept (parent_id, name) VALUES (:parent, :name)',
            ['parent' => $parentId, 'name' => mb_substr($name, 0, 30)],
            'sand_system_dept',
            ['id'],
        );
        $id = $this->intValue($row['id'] ?? null);
        $this->deptIds[] = $id;

        return $id;
    }

    private function createUser(?int $deptId = null, bool $super = false, bool $admin = false): int
    {
        $deptId ??= $this->createDept('dept' . bin2hex(random_bytes(3)));
        $suffix = bin2hex(random_bytes(4));
        $phone = '19' . str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
        $row = $this->dialect()->insertAndReturn(
            $this->conn,
            'INSERT INTO sand_system_user (username, phone, nickname, email, dept_id, password_hash, password_policy_tier,'
            . ' is_super, is_admin, status) VALUES (:username, :phone, :nickname, :email, :dept, :hash, \'normal\', :super, :admin, 1)',
            [
                'username' => 'u' . $suffix,
                'phone' => $phone,
                'nickname' => 'u' . $suffix,
                'email' => $suffix . '@example.com',
                'dept' => $deptId,
                'hash' => password_hash('password1a', PASSWORD_ARGON2ID),
                'super' => $super ? 1 : 0,
                'admin' => $admin ? 1 : 0,
            ],
            'sand_system_user',
            ['id'],
        );
        $id = $this->intValue($row['id'] ?? null);
        $this->userIds[] = $id;

        return $id;
    }

    private function createRole(string $scope): int
    {
        $suffix = bin2hex(random_bytes(4));
        $row = $this->dialect()->insertAndReturn(
            $this->conn,
            'INSERT INTO sand_system_role (name, code, data_scope, status) VALUES (:name, :code, :scope, 1)',
            ['name' => 'r' . $suffix, 'code' => 'r' . $suffix, 'scope' => $scope],
            'sand_system_role',
            ['id'],
        );
        $id = $this->intValue($row['id'] ?? null);
        $this->roleIds[] = $id;

        return $id;
    }

    private function createSession(int $userId, string $token): int
    {
        $row = $this->dialect()->insertAndReturn(
            $this->conn,
            'INSERT INTO sand_system_session (user_id, token_hash, auth_method, ip, expire_time)'
            . " VALUES (:user, :hash, 'password', '127.0.0.1', CURRENT_TIMESTAMP + " . $this->dialect()->intervalExpression(2, 'hour') . ')',
            ['user' => $userId, 'hash' => hash('sha256', $token)],
            'sand_system_session',
            ['id'],
        );

        return $this->intValue($row['id'] ?? null);
    }

    private function backdateSession(int $sessionId): void
    {
        $interval = $this->dialect()->intervalExpression(1, 'hour');
        $this->conn->executeStatement(
            'UPDATE sand_system_session SET create_time = CURRENT_TIMESTAMP - ' . $this->dialect()->intervalExpression(2, 'hour') . ','
            . ' expire_time = CURRENT_TIMESTAMP - ' . $interval . ' WHERE id = :id',
            ['id' => $sessionId],
        );
    }

    private function tableExists(string $table): bool
    {
        $driver = $this->conn->getParams()['driver'] ?? '';
        if ($driver === 'pdo_mysql') {
            return $this->intValue($this->conn->fetchOne(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
                [$table],
            )) > 0;
        }

        return $this->conn->fetchOne('SELECT to_regclass(:table)', ['table' => $table]) !== null;
    }

    private function dialect(): SqlDialect
    {
        return SqlDialect::fromConnection($this->conn);
    }

    private function intValue(mixed $value): int
    {
        if (!is_numeric($value)) {
            throw new \RuntimeException('数据库编号不是数字');
        }

        return (int) $value;
    }
}
