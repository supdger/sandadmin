<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Auth;

use Sandadmin\Domain\Exception\SessionExpiredException;
use Sandadmin\Infra\Auth\DatabaseSessionAuthenticator;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Module\Auth\AuthException;
use Sandadmin\Module\Auth\NoopSecondFactor;
use Sandadmin\Module\Auth\PasswordRecoveryService;
use Sandadmin\Module\Auth\PasswordResetDelivery;
use Sandadmin\Module\Auth\RecoverySecondFactor;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgAudit;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgIdempotency;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Module\Org\PasswordPolicyService;
use Sandadmin\Module\Org\UserService;
use Sandadmin\Tests\Integration\Module\Org\OrgCase;

final class FakeResetDelivery implements PasswordResetDelivery
{
    /** @var list<array{target: string, proof: string}> */
    public array $sent = [];

    public function __construct(private readonly bool $enabled = true, private readonly string $channelName = 'email')
    {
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
        $this->sent[] = ['target' => $target, 'proof' => $proof];
    }
}

final class FakeSecondFactor implements RecoverySecondFactor
{
    /** @var list<int> */
    public array $checkedUsers = [];

    public function assertEligible(int $userId, array $proof): void
    {
        $this->checkedUsers[] = $userId;
        if (($proof['code'] ?? null) !== 'approved') {
            throw AuthException::invalid(['second_factor' => ['请先完成双因素校验']]);
        }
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

        self::assertSame($existing, $missing);
        self::assertSame('如果该账号可以使用邮箱找回密码，重置邮件已经发出。请按邮件提示继续。', $existing['message']);
        self::assertCount(1, $delivery->sent);
        self::assertSame('recover-a@example.com', $delivery->sent[0]['target']);
        self::assertSame(1, OrgSql::int($this->conn->fetchOne('SELECT COUNT(*) FROM sand_system_recovery_ticket')));
    }

    public function testCapabilityHidesUnconfiguredChannel(): void
    {
        $delivery = new FakeResetDelivery(false);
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
        $plain = $delivery->sent[0]['proof'];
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
        self::assertSame(1, OrgSql::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_password_history WHERE user_id = ?',
            [$userId],
        )));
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
        $plain = $delivery->sent[0]['proof'];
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
        $first = $delivery->sent[0]['proof'];
        $service->requestEmailLink('recoverd');
        $second = $delivery->sent[1]['proof'];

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
        $plain = $delivery->sent[0]['proof'];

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
        $delivery = new FakeResetDelivery();
        $secondFactor = new FakeSecondFactor();
        $service = new PasswordRecoveryService($this->conn, [$delivery], $secondFactor);
        $deptId = $this->addDept('找回部门');
        $userId = $this->addUser($deptId, '13800018107', '找回用户');
        $this->conn->update('sand_system_user', [
            'username' => 'recoverf',
            'email' => 'recover-f@example.com',
        ], ['id' => $userId]);
        $service->requestEmailLink('recoverf');
        $plain = $delivery->sent[0]['proof'];

        try {
            $service->resetPassword($plain, $this->password('mfa'));
            self::fail('扩展点拒绝时不能改密');
        } catch (AuthException $error) {
            self::assertArrayHasKey('second_factor', $error->fields);
        }
        self::assertSame(['valid' => true, 'channel' => 'email'], $service->verifyToken($plain));
        self::assertSame([$userId], $secondFactor->checkedUsers);

        self::assertSame(['reset' => true], $service->resetPassword($plain, $this->password('mfa-pass'), ['code' => 'approved']));
    }

    public function testSmsRequestResponseNeverRevealsAccount(): void
    {
        $delivery = new FakeResetDelivery(true, 'sms');
        $service = new PasswordRecoveryService($this->conn, [$delivery], new NoopSecondFactor());
        $deptId = $this->addDept('找回部门');
        $userId = $this->addUser($deptId, '13800018108', '找回用户');
        $this->conn->update('sand_system_user', ['username' => 'recovers'], ['id' => $userId]);

        $existing = $service->requestSmsCode('recovers');
        $missing = $service->requestSmsCode('no-such-account');

        self::assertSame($existing, $missing);
        self::assertSame('如果该账号可以使用短信找回密码，验证码已经发出。请按短信提示继续。', $existing['message']);
        self::assertCount(1, $delivery->sent);
        self::assertSame('13800018108', $delivery->sent[0]['target']);
        self::assertMatchesRegularExpression('/^[0-9]{6}$/', $delivery->sent[0]['proof']);
        $row = $this->conn->fetchAssociative('SELECT token_hash, code_hash FROM sand_system_recovery_ticket WHERE user_id = ?', [$userId]);
        self::assertIsArray($row);
        self::assertNull($row['token_hash']);
        self::assertIsString($row['code_hash']);
        self::assertTrue(password_verify($delivery->sent[0]['proof'], $row['code_hash']));
    }

    public function testSmsCodeMintsTicketAndWrongCodesAreCounted(): void
    {
        $delivery = new FakeResetDelivery(true, 'sms');
        $service = new PasswordRecoveryService($this->conn, [$delivery], new NoopSecondFactor());
        $deptId = $this->addDept('找回部门');
        $userId = $this->addUser($deptId, '13800018109', '找回用户');
        $this->conn->update('sand_system_user', ['username' => 'recoversm'], ['id' => $userId]);
        $service->requestSmsCode('recoversm');
        $code = $delivery->sent[0]['proof'];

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
        $delivery = new FakeResetDelivery(true, 'sms');
        $service = new PasswordRecoveryService($this->conn, [$delivery], new NoopSecondFactor());
        $deptId = $this->addDept('找回部门');
        $userId = $this->addUser($deptId, '13800018110', '找回用户');
        $this->conn->update('sand_system_user', ['username' => 'recoverlock'], ['id' => $userId]);
        $service->requestSmsCode('recoverlock');
        $code = $delivery->sent[0]['proof'];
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
        [$service] = $this->recoveryService();
        $deptId = $this->addDept('找回部门');
        $userId = $this->addUser($deptId, '13800018111', '找回用户');
        $this->conn->update('sand_system_user', [
            'username' => 'recovercontact',
            'email' => 'recover-contact@example.com',
        ], ['id' => $userId]);
        $service->requestEmailLink('recovercontact');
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

    /** @return array{PasswordRecoveryService, FakeResetDelivery} */
    private function recoveryService(): array
    {
        $delivery = new FakeResetDelivery();

        return [new PasswordRecoveryService($this->conn, [$delivery], new NoopSecondFactor()), $delivery];
    }

    private function password(string $which): string
    {
        return 'Aa1' . $which . bin2hex(random_bytes(5));
    }
}
