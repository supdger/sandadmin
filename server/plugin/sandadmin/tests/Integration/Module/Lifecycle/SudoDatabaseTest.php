<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Lifecycle;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Infra\Crypto\Crypto;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Module\Lifecycle\DatabaseSudoVerifier;
use Sandadmin\Module\Lifecycle\SudoException;
use Sandadmin\Module\Lifecycle\SudoOperation;
use Sandadmin\Module\Lifecycle\SudoScope;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Tests\Support\IntegrationSudo;
use Sandadmin\Tests\Support\UserFixture;

/** 真实数据库 sudo 存储与 MFA 凭据：密文读取、TOTP 时间步防重放、锁内有效期复核。 */
final class SudoDatabaseTest extends TestCase
{
    private const PHONE = '19900009999';

    private const DEPT = 'sudo-db-test-dept';

    private static Connection $conn;

    public static function setUpBeforeClass(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            throw new \RuntimeException('SudoDatabaseTest 需要 SAND_TEST_DB_URL 指向隔离测试库');
        }
        self::$conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        self::wipe();
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$conn)) {
            self::wipe();
            self::$conn->close();
        }
    }

    protected function setUp(): void
    {
        self::wipe();
    }

    private static function wipe(): void
    {
        self::$conn->executeStatement('DELETE FROM sand_system_cache');
        self::$conn->executeStatement(
            'DELETE FROM sand_system_mfa_credential WHERE user_id IN (SELECT id FROM sand_system_user WHERE phone = ?)',
            [self::PHONE],
        );
        self::$conn->executeStatement('DELETE FROM sand_system_user WHERE phone = ?', [self::PHONE]);
        self::$conn->executeStatement('DELETE FROM sand_system_dept WHERE name = ?', [self::DEPT]);
    }

    public function testPasswordVerifierUsesLiveSuperUserAndAuthorizationVersion(): void
    {
        $userId = $this->user('correct-pass');
        $verifier = new DatabaseSudoVerifier(self::$conn);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        self::assertTrue($verifier->verify($userId, 1, 'password', 'correct-pass', $now));
        self::assertFalse($verifier->verify($userId, 1, 'password', 'wrong-pass', $now));
        self::assertFalse($verifier->verify($userId, 2, 'password', 'correct-pass', $now));

        self::$conn->executeStatement('UPDATE sand_system_user SET is_super = false WHERE id = ?', [$userId]);
        self::assertFalse($verifier->verify($userId, 1, 'password', 'correct-pass', $now));
    }

    public function testEncryptedTotpCredentialRejectsReplayedTimeStep(): void
    {
        $userId = $this->user('correct-pass');
        $masterKey = random_bytes(32);
        $crypto = new Crypto(EnvKeyProvider::fromSpec('v1=' . base64_encode($masterKey), ''));
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        $ciphertext = $crypto->encrypt($secret);
        self::assertStringNotContainsString($secret, $ciphertext);
        self::$conn->executeStatement(
            "INSERT INTO sand_system_mfa_credential (user_id, method, secret_ciphertext, status) VALUES (?, 'totp', ?, 1)",
            [$userId, $ciphertext],
        );

        $now = new \DateTimeImmutable('@1780000000');
        $rawKey = '12345678901234567890';
        $counter = intdiv($now->getTimestamp(), 30);
        $code = DatabaseSudoVerifier::totpCode($rawKey, $counter);
        $verifier = new DatabaseSudoVerifier(self::$conn, $crypto);

        self::assertTrue($verifier->verify($userId, 1, 'totp', $code, $now));
        self::assertFalse($verifier->verify($userId, 1, 'totp', $code, $now), '同一时间步重放必须由唯一键原子拒绝');
        self::assertSame(1, OrgSql::int(self::$conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_mfa_totp_step WHERE time_step = ?',
            [$counter],
        )));
    }

    public function testApprovalExpiryRecheckedInsideConsumeLockFailsClosed(): void
    {
        $userId = $this->user('correct-pass');
        $service = IntegrationSudo::service(self::$conn);
        $scope = new SudoScope(
            userId: $userId,
            sessionId: IntegrationSudo::SESSION_ID,
            authzVersion: 1,
            operation: SudoOperation::PluginEnable,
            pluginCode: 'flow',
            targetVersion: null,
            packageHash: null,
            requestHash: hash('sha256', 'sudo-db-expiry'),
        );
        $token = IntegrationSudo::token($service, $scope);
        $cacheKey = hash('sha256', 'sudo:approval:' . hash('sha256', $token), true);
        $oldUpdate = gmdate('Y-m-d H:i:s', time() - 1200);
        $oldExpire = gmdate('Y-m-d H:i:s', time() - 600);
        self::$conn->executeStatement(
            'UPDATE sand_system_cache SET update_time = :update_time, expire_time = :expire_time WHERE cache_key = :cache_key',
            ['update_time' => $oldUpdate, 'expire_time' => $oldExpire, 'cache_key' => $cacheKey],
            ['cache_key' => ParameterType::BINARY],
        );

        try {
            $service->consumeApproval($token, $scope);
            self::fail('锁内已过期的 sudo 凭据不得消费');
        } catch (SudoException $error) {
            self::assertSame(ErrorCodeRegistry::SUDO_CHALLENGE_INVALID, $error->errorCode);
        }
    }

    private function user(string $password): int
    {
        $userId = UserFixture::ensureUser(self::$conn, self::PHONE, 'sudo数据库测试', self::DEPT);
        self::$conn->executeStatement(
            'UPDATE sand_system_user SET password_hash = :hash, is_super = true, authz_version = 1, status = 1 WHERE id = :id',
            ['hash' => password_hash($password, PASSWORD_ARGON2ID), 'id' => $userId],
        );

        return $userId;
    }
}
