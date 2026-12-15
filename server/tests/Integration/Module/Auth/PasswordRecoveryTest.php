<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Auth;

use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Exception\SessionExpiredException;
use Sandadmin\Domain\Security\Totp;
use Sandadmin\Infra\Auth\DatabaseSessionAuthenticator;
use Sandadmin\Infra\Crypto\Crypto;
use Sandadmin\Infra\Crypto\EnvKeyProvider;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Module\Auth\AuthException;
use Sandadmin\Module\Auth\DatabaseRecoveryFactor;
use Sandadmin\Module\Auth\NoopSecondFactor;
use Sandadmin\Module\Auth\PasswordRecoveryService;
use Sandadmin\Module\Auth\PasswordResetDelivery;
use Sandadmin\Module\Auth\RecoveryDeliveryWorker;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgAudit;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgIdempotency;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Module\Org\PasswordPolicyService;
use Sandadmin\Module\Org\UserService;
use Sandadmin\Tests\Integration\Module\Org\OrgCase;

/** 数据库落证的投递探针：投递内容真实写入测试库，验证队列出箱边界，不用内存替身。 */
final class DeliveryProbe implements PasswordResetDelivery
{
    private readonly string $probeId;

    private int $sequence = 0;

    public function __construct(
        private readonly Connection $connection,
        private readonly bool $enabled = true,
        private readonly string $channelName = 'email',
    ) {
        $this->probeId = bin2hex(random_bytes(16));
        $this->connection->executeStatement(
            'CREATE TABLE IF NOT EXISTS sand_test_recovery_delivery_probe ('
            . 'probe_id varchar(32) NOT NULL, sequence integer NOT NULL, channel varchar(16) NOT NULL,'
            . 'target varchar(255) NOT NULL, proof varchar(512) NOT NULL,'
            . 'create_time timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP)',
        );
    }

    public function channel(): string
    {
        return $this->channelName;
    }

    public function available(): bool
    {
        return $this->enabled;
    }

    public function sendResetProof(string $target, string $proof): void
    {
        $this->connection->insert('sand_test_recovery_delivery_probe', [
            'probe_id' => $this->probeId,
            'sequence' => ++$this->sequence,
            'channel' => $this->channelName,
            'target' => $target,
            'proof' => $proof,
        ]);
    }

    /** @return list<array{target: string, proof: string}> */
    public function sent(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT target, proof FROM sand_test_recovery_delivery_probe WHERE probe_id = ? ORDER BY sequence',
            [$this->probeId],
        );
        $sent = [];
        foreach ($rows as $row) {
            if (is_string($row['target'] ?? null) && is_string($row['proof'] ?? null)) {
                $sent[] = ['target' => $row['target'], 'proof' => $row['proof']];
            }
        }

        return $sent;
    }
}

/** 找回密码安全闭环：防枚举、摘要落库、短有效期、单次核销、旧会话失效。 */
final class PasswordRecoveryTest extends OrgCase
{
    public function testRequestResponseNeverRevealsAccount(): void
    {
        [$service, $delivery] = $this->recoveryService();
        $deptId = $this->addDept('找回部门');
        $userId = $this->addUser($deptId, '13800018101', '找回用户');
        $this->conn->update('sand_system_user', [
            'username' => 'recovera',
            'email' => 'recover-a@example.com',
        ], ['id' => $userId]);

        $existing = $service->requestEmailLink('recovera');
        $missing = $service->requestEmailLink('no-such-account');
        $this->deliverPending($delivery);

        self::assertSame($existing, $missing);
        self::assertSame('如果该账号可以使用邮箱找回密码，重置邮件已经发出。请按邮件提示继续。', $existing['message']);
        self::assertCount(1, $delivery->sent());
        self::assertSame('recover-a@example.com', $delivery->sent()[0]['target']);
        self::assertSame(1, OrgSql::int($this->conn->fetchOne('SELECT COUNT(*) FROM sand_system_recovery_ticket')));
    }

    public function testCapabilityHidesUnconfiguredChannel(): void
    {
        $delivery = new DeliveryProbe($this->conn, false);
        $service = new PasswordRecoveryService($this->conn, [$delivery], new NoopSecondFactor());

        self::assertSame(['available' => false, 'channels' => []], $service->capability());
        try {
            $service->requestEmailLink('recovera');
            self::fail('通道未配置时必须拒绝');
        } catch (AuthException $error) {
            self::assertSame('RECOVERY_UNAVAILABLE', $error->errorCode);
        }
    }

    public function testResetConsumesTokenAndRevokesSessions(): void
    {
        [$service, $delivery] = $this->recoveryService();
        $deptId = $this->addDept('找回部门');
        $userId = $this->addUser($deptId, '13800018102', '找回用户');
        $otherId = $this->addUser($deptId, '13800018103', '其他用户');
        $oldPassword = $this->password('old');
        $newPassword = $this->password('new');
        $this->conn->update('sand_system_user', [
            'username' => 'recoverb',
            'email' => 'recover-b@example.com',
            'password_hash' => password_hash($oldPassword, PASSWORD_ARGON2ID),
        ], ['id' => $userId]);
        $oldToken = bin2hex(random_bytes(32));
        $otherToken = bin2hex(random_bytes(32));
        $this->addSession($userId, $oldToken);
        $this->addSession($otherId, $otherToken);
        $authenticator = new DatabaseSessionAuthenticator($this->conn);
        self::assertSame((string) $userId, $authenticator->authenticate($oldToken)->id);

        $service->requestEmailLink('recoverb');
        $this->deliverPending($delivery);
        $plain = $delivery->sent()[0]['proof'];
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $plain);
        $row = $this->conn->fetchAssociative('SELECT * FROM sand_system_recovery_ticket WHERE user_id = ?', [$userId]);
        self::assertIsArray($row);
        self::assertSame(hash('sha256', $plain), $row['token_hash']);
        self::assertNotSame($plain, $row['token_hash']);
        self::assertSame(['valid' => true, 'channel' => 'email'], $service->verifyToken($plain));

        self::assertSame(['reset' => true], $service->resetPassword($plain, $newPassword));

        $stored = $this->conn->fetchOne('SELECT password_hash FROM sand_system_user WHERE id = ?', [$userId]);
        self::assertIsString($stored);
        self::assertTrue(password_verify($newPassword, $stored));
        self::assertFalse(password_verify($oldPassword, $stored));
        self::assertSame(1, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_recovery_ticket WHERE user_id = ? AND used_time IS NOT NULL',
            [$userId],
        )));
        self::assertSame(1, OrgSql::int($this->conn->fetchOne(
            "SELECT COUNT(*) FROM sand_system_session WHERE user_id = ? AND revoked_reason = 'password_reset'",
            [$userId],
        )));
        self::assertSame(0, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_session WHERE user_id = ? AND revoked_time IS NULL',
            [$userId],
        )));
        self::assertSame(1, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_session WHERE user_id = ? AND revoked_time IS NULL',
            [$otherId],
        )));
        self::assertSame(2, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_password_history WHERE user_id = ?',
            [$userId],
        )));
        $historyHashes = $this->conn->fetchFirstColumn(
            'SELECT password_hash FROM sand_system_password_history WHERE user_id = ?',
            [$userId],
        );
        $hasLegacyHash = false;
        foreach ($historyHashes as $historyHash) {
            if (is_string($historyHash) && password_verify($oldPassword, $historyHash)) {
                $hasLegacyHash = true;
            }
        }
        self::assertTrue($hasLegacyHash, '升级前未入历史的旧密码摘要必须补入历史');
        $audit = $this->conn->fetchAssociative(
            "SELECT action, action_text, target_id, changes FROM sand_system_audit_log WHERE module = 'auth' AND target_type = 'user' AND target_id = ?",
            [(string) $userId],
        );
        self::assertIsArray($audit);
        self::assertSame('password-reset', $audit['action']);
        self::assertNull($audit['changes']);
        self::assertIsString($audit['action_text']);
        self::assertStringNotContainsString($newPassword, $audit['action_text']);
        try {
            $authenticator->authenticate($oldToken);
            self::fail('重置后旧会话必须失效');
        } catch (SessionExpiredException) {
            $this->addToAssertionCount(1);
        }
        self::assertSame((string) $otherId, $authenticator->authenticate($otherToken)->id);

        try {
            $service->resetPassword($plain, $this->password('replay'));
            self::fail('重放令牌必须拒绝');
        } catch (AuthException $error) {
            self::assertSame('RECOVERY_TOKEN_INVALID', $error->errorCode);
        }
    }

    public function testExpiredTokenIsRejected(): void
    {
        [$service, $delivery] = $this->recoveryService();
        $deptId = $this->addDept('找回部门');
        $userId = $this->addUser($deptId, '13800018104', '找回用户');
        $this->conn->update('sand_system_user', [
            'username' => 'recoverc',
            'email' => 'recover-c@example.com',
        ], ['id' => $userId]);
        $service->requestEmailLink('recoverc');
        $this->deliverPending($delivery);
        $plain = $delivery->sent()[0]['proof'];
        $dialect = SqlDialect::fromConnection($this->conn);
        $this->conn->executeStatement(
            'UPDATE sand_system_recovery_ticket SET expire_time = CURRENT_TIMESTAMP - ' . $dialect->intervalExpression(1, 'second'),
        );

        try {
            $service->verifyToken($plain);
            self::fail('过期令牌必须拒绝');
        } catch (AuthException $error) {
            self::assertSame('RECOVERY_TOKEN_INVALID', $error->errorCode);
        }
    }

    public function testNewRequestReplacesOldToken(): void
    {
        [$service, $delivery] = $this->recoveryService();
        $deptId = $this->addDept('找回部门');
        $userId = $this->addUser($deptId, '13800018105', '找回用户');
        $this->conn->update('sand_system_user', [
            'username' => 'recoverd',
            'email' => 'recover-d@example.com',
        ], ['id' => $userId]);

        $service->requestEmailLink('recoverd');
        $this->deliverPending($delivery);
        $first = $delivery->sent()[0]['proof'];
        $service->requestEmailLink('recoverd');
        $this->deliverPending($delivery);
        $second = $delivery->sent()[1]['proof'];

        try {
            $service->verifyToken($first);
            self::fail('被替换的旧令牌必须拒绝');
        } catch (AuthException) {
            $this->addToAssertionCount(1);
        }
        self::assertSame(['valid' => true, 'channel' => 'email'], $service->verifyToken($second));
    }

    public function testHistoryPasswordIsRejectedBeforeConsuming(): void
    {
        [$service, $delivery] = $this->recoveryService();
        $deptId = $this->addDept('找回部门');
        $userId = $this->addUser($deptId, '13800018106', '找回用户');
        $oldPassword = $this->password('history');
        $currentPassword = $this->password('current');
        $this->conn->update('sand_system_user', [
            'username' => 'recovere',
            'email' => 'recover-e@example.com',
            'password_hash' => password_hash($currentPassword, PASSWORD_ARGON2ID),
        ], ['id' => $userId]);
        $this->conn->insert('sand_system_password_history', [
            'id' => SnowflakeRuntime::next(),
            'user_id' => $userId,
            'password_hash' => password_hash($oldPassword, PASSWORD_ARGON2ID),
        ]);
        $service->requestEmailLink('recovere');
        $this->deliverPending($delivery);
        $plain = $delivery->sent()[0]['proof'];

        try {
            $service->resetPassword($plain, $oldPassword);
            self::fail('历史密码必须拒绝');
        } catch (OrgException $error) {
            self::assertSame(422, $error->status);
            self::assertArrayHasKey('new_password', $error->fields);
        }
        self::assertSame(['valid' => true, 'channel' => 'email'], $service->verifyToken($plain));
    }

    public function testSecondFactorExtensionRunsBeforeConsume(): void
    {
        $delivery = new DeliveryProbe($this->conn);
        $deptId = $this->addDept('找回部门');
        $userId = $this->addUser($deptId, '13800018107', '找回用户');
        $this->conn->update('sand_system_user', [
            'username' => 'recoverf',
            'email' => 'recover-f@example.com',
        ], ['id' => $userId]);
        $crypto = new Crypto(EnvKeyProvider::fromSpec('v1=' . base64_encode(str_repeat('m', 32)), ''));
        $secret = Totp::generateSecret();
        $this->conn->insert('sand_system_mfa_credential', [
            'user_id' => $userId,
            'secret_ciphertext' => $crypto->encrypt($secret),
            'confirmed_time' => SqlDialect::fromConnection($this->conn)->formatTime(new \DateTimeImmutable('now', new \DateTimeZone('UTC'))),
        ]);
        $service = new PasswordRecoveryService($this->conn, [$delivery], new DatabaseRecoveryFactor($this->conn, $crypto));
        $service->requestEmailLink('recoverf');
        $this->deliverPending($delivery);
        $plain = $delivery->sent()[0]['proof'];

        try {
            $service->resetPassword($plain, $this->password('mfa'));
            self::fail('真实双因素拒绝时不能改密');
        } catch (AuthException $error) {
            self::assertArrayHasKey('second_factor', $error->fields);
        }
        self::assertSame(['valid' => true, 'channel' => 'email'], $service->verifyToken($plain));

        self::assertSame(
            ['reset' => true],
            $service->resetPassword($plain, $this->password('mfa-pass'), ['code' => Totp::codeAt($secret, time())]),
        );
    }

    public function testSmsRequestResponseNeverRevealsAccount(): void
    {
        $delivery = new DeliveryProbe($this->conn, true, 'sms');
        $service = new PasswordRecoveryService($this->conn, [$delivery], new NoopSecondFactor());
        $deptId = $this->addDept('找回部门');
        $userId = $this->addUser($deptId, '13800018108', '找回用户');
        $this->conn->update('sand_system_user', ['username' => 'recovers'], ['id' => $userId]);

        $existing = $service->requestSmsCode('recovers');
        $missing = $service->requestSmsCode('no-such-account');
        $this->deliverPending($delivery);

        self::assertSame($existing, $missing);
        self::assertSame('如果该账号可以使用短信找回密码，验证码已经发出。请按短信提示继续。', $existing['message']);
        self::assertCount(1, $delivery->sent());
        self::assertSame('13800018108', $delivery->sent()[0]['target']);
        self::assertMatchesRegularExpression('/^[0-9]{6}$/', $delivery->sent()[0]['proof']);
        $row = $this->conn->fetchAssociative('SELECT token_hash, code_hash FROM sand_system_recovery_ticket WHERE user_id = ?', [$userId]);
        self::assertIsArray($row);
        self::assertNull($row['token_hash']);
        self::assertIsString($row['code_hash']);
        self::assertTrue(password_verify($delivery->sent()[0]['proof'], $row['code_hash']));
    }

    public function testSmsCodeMintsTicketAndWrongCodesAreCounted(): void
    {
        $delivery = new DeliveryProbe($this->conn, true, 'sms');
        $service = new PasswordRecoveryService($this->conn, [$delivery], new NoopSecondFactor());
        $deptId = $this->addDept('找回部门');
        $userId = $this->addUser($deptId, '13800018109', '找回用户');
        $this->conn->update('sand_system_user', ['username' => 'recoversm'], ['id' => $userId]);
        $service->requestSmsCode('recoversm');
        $this->deliverPending($delivery);
        $code = $delivery->sent()[0]['proof'];

        try {
            $service->verifySmsCode('recoversm', $code === '000000' ? '000001' : '000000');
            self::fail('错误验证码必须拒绝');
        } catch (AuthException $error) {
            self::assertSame('RECOVERY_TOKEN_INVALID', $error->errorCode);
        }
        self::assertSame(1, OrgSql::int($this->conn->fetchOne(
            'SELECT failed_count FROM sand_system_recovery_ticket WHERE user_id = ?',
            [$userId],
        )));

        $result = $service->verifySmsCode('recoversm', $code);
        self::assertSame('sms', $result['channel']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $result['ticket']);
        $hash = $this->conn->fetchOne('SELECT token_hash FROM sand_system_recovery_ticket WHERE user_id = ?', [$userId]);
        self::assertSame(hash('sha256', $result['ticket']), $hash);
        self::assertNotSame($result['ticket'], $hash);
        self::assertSame(['valid' => true, 'channel' => 'sms'], $service->verifyToken($result['ticket']));
        try {
            $service->verifySmsCode('recoversm', $code);
            self::fail('验证码不能重复换票');
        } catch (AuthException $error) {
            self::assertSame('RECOVERY_TOKEN_INVALID', $error->errorCode);
        }
    }

    public function testSmsCodeLocksAfterFiveFailures(): void
    {
        $delivery = new DeliveryProbe($this->conn, true, 'sms');
        $service = new PasswordRecoveryService($this->conn, [$delivery], new NoopSecondFactor());
        $deptId = $this->addDept('找回部门');
        $userId = $this->addUser($deptId, '13800018110', '找回用户');
        $this->conn->update('sand_system_user', ['username' => 'recoverlock'], ['id' => $userId]);
        $service->requestSmsCode('recoverlock');
        $this->deliverPending($delivery);
        $code = $delivery->sent()[0]['proof'];
        $wrong = $code === '000000' ? '000001' : '000000';

        for ($i = 0; $i < 5; $i++) {
            try {
                $service->verifySmsCode('recoverlock', $wrong);
                self::fail('错误验证码必须拒绝');
            } catch (AuthException) {
            }
            if ($i === 3) {
                self::assertSame(0, OrgSql::int($this->conn->fetchOne(
                    'SELECT COUNT(*) FROM sand_system_recovery_ticket WHERE user_id = ? AND revoked_time IS NOT NULL',
                    [$userId],
                )), '第 4 次错试还不能提前锁死');
            }
        }

        self::assertSame(1, OrgSql::int($this->conn->fetchOne(
            "SELECT COUNT(*) FROM sand_system_recovery_ticket WHERE user_id = ? AND revoked_reason = 'failed'",
            [$userId],
        )));
        try {
            $service->verifySmsCode('recoverlock', $code);
            self::fail('错试锁定后正确验证码也必须拒绝');
        } catch (AuthException $error) {
            self::assertSame('RECOVERY_TOKEN_INVALID', $error->errorCode);
        }
    }

    public function testContactChangeRevokesUnusedTicket(): void
    {
        [$service, $delivery] = $this->recoveryService();
        $deptId = $this->addDept('找回部门');
        $userId = $this->addUser($deptId, '13800018111', '找回用户');
        $this->conn->update('sand_system_user', [
            'username' => 'recovercontact',
            'email' => 'recover-contact@example.com',
        ], ['id' => $userId]);
        $service->requestEmailLink('recovercontact');
        $this->processRequestsOnly();
        self::assertSame(1, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_recovery_ticket WHERE user_id = ? AND revoked_time IS NULL',
            [$userId],
        )));
        $users = new UserService($this->conn, new OrgAudit($this->conn), new OrgIdempotency(null));
        $actor = new OrgActor($userId, '找回用户', null, false, []);

        $users->updateProfile($userId, [
            'nickname' => '找回用户',
            'phone' => '13800018111',
            'email' => 'changed-contact@example.com',
        ], $actor, 'test-request', null, null);

        self::assertSame(1, OrgSql::int($this->conn->fetchOne(
            "SELECT COUNT(*) FROM sand_system_recovery_ticket WHERE user_id = ? AND revoked_reason = 'replaced'",
            [$userId],
        )));
        self::assertSame(2, OrgSql::int($this->conn->fetchOne(
            'SELECT contact_version FROM sand_system_user WHERE id = ?',
            [$userId],
        )));
        self::assertSame(1, OrgSql::int($this->conn->fetchOne(
            "SELECT COUNT(*) FROM sand_system_recovery_outbox o JOIN sand_system_recovery_ticket t ON t.id = o.ticket_id"
            . ' WHERE t.user_id = ? AND o.state = \'cancelled\'',
            [$userId],
        )));

        $service->requestEmailLink('recovercontact');
        $this->deliverPending($delivery);
        self::assertSame(1, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_recovery_ticket WHERE user_id = ? AND contact_version = 2 AND revoked_time IS NULL',
            [$userId],
        )));
    }

    public function testRestartedWorkerRetriesStaleSendingOutboxRow(): void
    {
        [$service] = $this->recoveryService();
        $deptId = $this->addDept('找回部门');
        $userId = $this->addUser($deptId, '13800018112', '找回用户');
        $this->conn->update('sand_system_user', [
            'username' => 'recoverretry',
            'email' => 'recover-retry@example.com',
        ], ['id' => $userId]);
        $service->requestEmailLink('recoverretry');
        $this->processRequestsOnly();
        $outboxId = OrgSql::int($this->conn->fetchOne(
            'SELECT o.id FROM sand_system_recovery_outbox o JOIN sand_system_recovery_ticket t ON t.id = o.ticket_id WHERE t.user_id = ?',
            [$userId],
        ));
        self::assertGreaterThan(0, $outboxId);
        $envelope = $this->conn->fetchOne('SELECT payload_envelope FROM sand_system_recovery_outbox WHERE id = ?', [$outboxId]);
        self::assertIsString($envelope);
        self::assertStringNotContainsString('recover-retry@example.com', $envelope);

        // 下游故障也用真实基础设施失败验证：探针投递依赖测试表，删掉表后插入必然失败。
        $brokenProbe = new DeliveryProbe($this->conn);
        $this->conn->executeStatement('DROP TABLE IF EXISTS sand_test_recovery_delivery_probe');
        (new RecoveryDeliveryWorker([$brokenProbe], null, $this->conn))->processBatch();
        $row = $this->conn->fetchAssociative('SELECT state, attempt_count FROM sand_system_recovery_outbox WHERE id = ?', [$outboxId]);
        self::assertIsArray($row);
        self::assertSame('pending', $row['state']);
        self::assertSame(1, OrgSql::int($row['attempt_count']));

        $dialect = SqlDialect::fromConnection($this->conn);
        $now = $dialect->formatTime(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $stale = $dialect->formatTime((new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->sub(new \DateInterval('PT180S')));
        $this->conn->update('sand_system_recovery_outbox', [
            'state' => 'sending',
            'next_retry_time' => $now,
            'update_time' => $stale,
        ], ['id' => $outboxId]);
        $delivery = new DeliveryProbe($this->conn);
        (new RecoveryDeliveryWorker([$delivery], null, $this->conn))->processBatch();

        self::assertCount(1, $delivery->sent());
        self::assertSame('recover-retry@example.com', $delivery->sent()[0]['target']);
        self::assertSame('sent', $this->conn->fetchOne('SELECT state FROM sand_system_recovery_outbox WHERE id = ?', [$outboxId]));
    }

    public function testAcceptedRequestConvertsAtQueueBoundary(): void
    {
        [$service] = $this->recoveryService();
        $deptId = $this->addDept('找回部门');
        $userId = $this->addUser($deptId, '13800018117', '找回用户');
        $this->conn->update('sand_system_user', [
            'username' => 'recoverboundary',
            'email' => 'recover-boundary@example.com',
        ], ['id' => $userId]);
        for ($index = 0; $index < 999; $index++) {
            $this->conn->insert('sand_system_recovery_outbox', [
                'id' => SnowflakeRuntime::next(),
                'ticket_id' => null,
                'channel' => 'email',
                'payload_envelope' => 'queued-intake',
                'state' => 'pending',
            ]);
        }
        $intakeId = SnowflakeRuntime::next();
        $this->conn->insert('sand_system_recovery_outbox', [
            'id' => $intakeId,
            'ticket_id' => null,
            'channel' => 'email',
            'payload_envelope' => 'current-intake',
            'state' => 'sending',
        ]);

        // 当前申请行进队时已经占过容量；worker 解析时原位换成票据投递行，
        // 不能在容量边界又把它当成一条新增出箱行计数。
        $service->processProof('recoverboundary', 'email', null, $intakeId);

        self::assertSame(1, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_recovery_ticket WHERE user_id = ?',
            [$userId],
        )));
        self::assertSame(1, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_recovery_outbox WHERE ticket_id IS NOT NULL',
        )));
    }

    public function testOutboxCapacityReservationAdmitsOnlyOneOfTwoConcurrentConnections(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::fail('需要 SAND_TEST_DB_URL 验证出箱并发容量');
        }
        $deptId = $this->addDept('找回部门');
        $firstUser = $this->addUser($deptId, '13800018118', '并发一');
        $secondUser = $this->addUser($deptId, '13800018119', '并发二');
        $this->conn->update('sand_system_user', [
            'username' => 'capacitya',
            'email' => 'capacity-a@example.com',
        ], ['id' => $firstUser]);
        $this->conn->update('sand_system_user', [
            'username' => 'capacityb',
            'email' => 'capacity-b@example.com',
        ], ['id' => $secondUser]);
        for ($index = 0; $index < 999; $index++) {
            $this->conn->insert('sand_system_recovery_outbox', [
                'id' => SnowflakeRuntime::next(),
                'ticket_id' => null,
                'channel' => 'email',
                'payload_envelope' => 'queued-intake',
                'state' => 'pending',
            ]);
        }

        $processes = [];
        foreach (['capacitya', 'capacityb'] as $index => $account) {
            $command = implode(' ', array_map('escapeshellarg', [
                PHP_BINARY,
                __DIR__ . '/recovery-capacity-runner.php',
                $url,
                $account,
                'email',
                (string) ($index + 1),
            ]));
            $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            if (!is_resource($process)) {
                self::fail('容量并发子进程启动失败');
            }
            $processes[] = $process;
        }
        $codes = [];
        foreach ($processes as $process) {
            $codes[] = proc_close($process);
        }

        sort($codes);
        self::assertSame([0, 3], $codes, '容量只剩一格时两条独立连接只能有一条完成原子预留');
        self::assertSame(1, OrgSql::int($this->conn->fetchOne('SELECT COUNT(*) FROM sand_system_recovery_ticket')));
        self::assertSame(1, OrgSql::int($this->conn->fetchOne('SELECT COUNT(*) FROM sand_system_recovery_outbox WHERE ticket_id IS NOT NULL')));
        self::assertSame(1000, OrgSql::int($this->conn->fetchOne(
            "SELECT COUNT(*) FROM sand_system_recovery_outbox WHERE state IN ('pending', 'sending')",
        )));
    }

    public function testWorkerCancelsExpiredOutboxRow(): void
    {
        [$service] = $this->recoveryService();
        $deptId = $this->addDept('找回部门');
        $userId = $this->addUser($deptId, '13800018116', '找回用户');
        $this->conn->update('sand_system_user', [
            'username' => 'recoverexpiredoutbox',
            'email' => 'recover-expired-outbox@example.com',
        ], ['id' => $userId]);
        $service->requestEmailLink('recoverexpiredoutbox');
        $this->processRequestsOnly();
        $dialect = SqlDialect::fromConnection($this->conn);
        $expired = $dialect->formatTime((new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->sub(new \DateInterval('PT1S')));
        $this->conn->update('sand_system_recovery_ticket', ['expire_time' => $expired], ['user_id' => $userId]);

        (new RecoveryDeliveryWorker([new DeliveryProbe($this->conn)], null, $this->conn))->processBatch();

        self::assertSame('cancelled', $this->conn->fetchOne(
            'SELECT o.state FROM sand_system_recovery_outbox o JOIN sand_system_recovery_ticket t ON t.id = o.ticket_id WHERE t.user_id = ?',
            [$userId],
        ));
        self::assertSame(0, OrgSql::int($this->conn->fetchOne(
            "SELECT COUNT(*) FROM sand_system_recovery_outbox WHERE state IN ('pending', 'sending')",
        )));
    }

    public function testPurgeTicketsIsBoundedAndLeavesActiveRows(): void
    {
        $deptId = $this->addDept('找回部门');
        $userId = $this->addUser($deptId, '13800018113', '找回用户');
        $dialect = SqlDialect::fromConnection($this->conn);
        $expired = $dialect->formatTime((new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->sub(new \DateInterval('P2D')));
        for ($index = 0; $index < 105; $index++) {
            $this->conn->insert('sand_system_recovery_ticket', [
                'id' => SnowflakeRuntime::next(),
                'user_id' => $userId,
                'contact_version' => 1,
                'channel' => 'email',
                'token_hash' => hash('sha256', 'expired-' . $index . '-' . bin2hex(random_bytes(4))),
                'expire_time' => $expired,
            ]);
        }
        $activeId = SnowflakeRuntime::next();
        $this->conn->insert('sand_system_recovery_ticket', [
            'id' => $activeId,
            'user_id' => $userId,
            'contact_version' => 1,
            'channel' => 'email',
            'token_hash' => hash('sha256', 'active-' . bin2hex(random_bytes(4))),
            'expire_time' => $dialect->formatTime((new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->add(new \DateInterval('PT15M'))),
        ]);

        $service = new PasswordRecoveryService($this->conn, [new DeliveryProbe($this->conn)], new NoopSecondFactor());
        self::assertSame(40, $service->purgeTickets(40));
        self::assertSame(66, OrgSql::int($this->conn->fetchOne('SELECT COUNT(*) FROM sand_system_recovery_ticket')));
        self::assertSame(1, OrgSql::int($this->conn->fetchOne('SELECT COUNT(*) FROM sand_system_recovery_ticket WHERE id = ?', [$activeId])));
    }

    public function testExistingAndMissingAccountTimingStayClose(): void
    {
        [$service] = $this->recoveryService();
        $deptId = $this->addDept('找回部门');
        $userId = $this->addUser($deptId, '13800018114', '找回用户');
        $this->conn->update('sand_system_user', [
            'username' => 'recovertiming',
            'email' => 'recover-timing@example.com',
        ], ['id' => $userId]);
        $measure = static function (callable $operation): float {
            $started = hrtime(true);
            $operation();

            return (hrtime(true) - $started) / 1_000_000;
        };
        $service->requestEmailLink('recovertiming');
        $service->requestEmailLink('no-such-timing-account');
        $existing = [];
        $missing = [];
        for ($index = 0; $index < 4; $index++) {
            $existing[] = $measure(static function () use ($service): void {
                $service->requestEmailLink('recovertiming');
            });
            $missing[] = $measure(static function () use ($service): void {
                $service->requestEmailLink('no-such-timing-account');
            });
        }
        $existingMin = min($existing);
        $missingMin = min($missing);
        self::assertLessThan(2.0, max($existingMin, $missingMin) / max(0.001, min($existingMin, $missingMin)), sprintf('existing=%sms missing=%sms', $existingMin, $missingMin));
    }


    public function testTwoConnectionsCannotConsumeSameTicket(): void
    {
        [$service, $delivery] = $this->recoveryService();
        $deptId = $this->addDept('找回部门');
        $userId = $this->addUser($deptId, '13800018115', '找回用户');
        $this->conn->update('sand_system_user', [
            'username' => 'recoverrace',
            'email' => 'recover-race@example.com',
        ], ['id' => $userId]);
        $service->requestEmailLink('recoverrace');
        $this->deliverPending($delivery);
        $token = $delivery->sent()[0]['proof'];
        $runner = __DIR__ . '/recovery-reset-runner.php';
        $processes = [];
        $pipesByProcess = [];
        foreach (['Aa1RaceOne' . bin2hex(random_bytes(4)), 'Aa1RaceTwo' . bin2hex(random_bytes(4))] as $index => $password) {
            $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner)
                . ' ' . escapeshellarg($token) . ' ' . escapeshellarg($password);
            $pipes = [];
            $process = proc_open($command, [
                0 => ['pipe', 'r'],
                1 => ['file', '/tmp/recovery-race-' . $index . '.out', 'w'],
                2 => ['file', '/tmp/recovery-race-' . $index . '.err', 'w'],
            ], $pipes);
            self::assertIsResource($process);
            $processes[] = $process;
            $pipesByProcess[] = $pipes;
        }
        $codes = [];
        foreach ($processes as $index => $process) {
            fclose($pipesByProcess[$index][0]);
            $codes[] = proc_close($process);
        }
        sort($codes);
        self::assertSame(1, count(array_filter($codes, static fn (int $code): bool => $code === 0)), implode(',', $codes));
        self::assertSame(1, count(array_filter($codes, static fn (int $code): bool => $code !== 0)), implode(',', $codes));
        self::assertSame(1, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_recovery_ticket WHERE user_id = ? AND used_time IS NOT NULL',
            [$userId],
        )));
    }

    private function addSession(int $userId, string $token): void
    {
        $dialect = SqlDialect::fromConnection($this->conn);
        $this->conn->executeStatement(
            'INSERT INTO sand_system_session (user_id, token_hash, auth_method, ip, expire_time)'
            . ' VALUES (?, ?, \'password\', \'127.0.0.1\', CURRENT_TIMESTAMP + ' . $dialect->intervalExpression(1, 'hour') . ')',
            [$userId, hash('sha256', $token)],
        );
    }


    private function processRequestsOnly(): void
    {
        (new RecoveryDeliveryWorker([], null, $this->conn))->processRequests($this->conn);
    }

    private function deliverPending(PasswordResetDelivery $delivery): void
    {
        (new RecoveryDeliveryWorker([$delivery], null, $this->conn))->processBatch();
    }

    /** @return array{PasswordRecoveryService, DeliveryProbe} */
    private function recoveryService(): array
    {
        $delivery = new DeliveryProbe($this->conn);

        return [new PasswordRecoveryService($this->conn, [$delivery], new NoopSecondFactor()), $delivery];
    }

    private function password(string $which): string
    {
        return 'Aa1' . $which . bin2hex(random_bytes(5));
    }
}
