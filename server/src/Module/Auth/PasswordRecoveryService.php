<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Id\SnowflakeRuntime;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgAudit;
use Sandadmin\Module\Org\OrgSql;
use Sandadmin\Module\Org\PasswordPolicyService;

/**
 * 平台后台账号找回密码。申请结果固定同形同文，不按账号是否存在分支；
 * 高熵票据只存 SHA-256 摘要，15 分钟有效，原子单次核销，成功后吊销全部旧会话。
 * 短信先验 6 位码，验过才签发高熵票据；验证码只存 Argon2id 摘要并限制错试次数。
 */
final class PasswordRecoveryService
{
    private const TOKEN_MINUTES = 15;
    private const MAX_CODE_FAILURES = 5;
    private const EMAIL_MESSAGE = '如果该账号可以使用邮箱找回密码，重置邮件已经发出。请按邮件提示继续。';
    private const SMS_MESSAGE = '如果该账号可以使用短信找回密码，验证码已经发出。请按短信提示继续。';

    /** @var array<string, PasswordResetDelivery> */
    private readonly array $deliveries;

    private readonly RecoveryWorkScheduler $scheduler;

    /** @param list<PasswordResetDelivery> $deliveries */
    public function __construct(
        private readonly Connection $connection,
        array $deliveries,
        private readonly RecoverySecondFactor $secondFactor,
        ?RecoveryWorkScheduler $scheduler = null,
    ) {
        $this->scheduler = $scheduler ?? new RecoveryWorkScheduler();
        $byChannel = [];
        foreach ($deliveries as $delivery) {
            $byChannel[$delivery->channel()] = $delivery;
        }
        $this->deliveries = $byChannel;
    }

    /** @return array{available: bool, channels: list<string>} */
    public function capability(): array
    {
        $channels = [];
        foreach (['sms', 'email'] as $channel) {
            $delivery = $this->deliveries[$channel] ?? null;
            if ($delivery !== null && $delivery->available()) {
                $channels[] = $channel;
            }
        }

        return ['available' => $channels !== [], 'channels' => $channels];
    }

    /** @return array{sent: true, channel: string, message: string} */
    public function requestEmailLink(string $account): array
    {
        return $this->requestProof($account, 'email');
    }

    /** @return array{sent: true, channel: string, message: string} */
    public function requestSmsCode(string $account): array
    {
        return $this->requestProof($account, 'sms');
    }

    /** 只校验不核销；过期、已用、已吊销和伪造票据走同一种拒绝。 */
    /** @return array{valid: true, channel: string} */
    public function verifyToken(string $plainText): array
    {
        $row = $this->ticketRow($plainText);
        if ($row === null || !$this->userUsable(OrgSql::int($row['user_id'] ?? null))) {
            throw AuthException::invalidToken();
        }

        return ['valid' => true, 'channel' => OrgSql::str($row['channel'] ?? null)];
    }

    /**
     * 校验短信验证码但不核销由此签发的找回票据。首次验过把验证码原子换成高熵票据；
     * 票据只存摘要，验证码不能重复换票，响应丢失时只能重新申请短信。
     *
     * @return array{valid: true, channel: string, ticket: string}
     */
    public function verifySmsCode(string $account, string $code): array
    {
        $account = trim($account);
        if ($account === '' || strlen($account) > 128) {
            throw AuthException::invalid(['account' => ['请输入正确的账号、手机号或邮箱']]);
        }
        if (preg_match('/^[0-9]{6}$/', $code) !== 1) {
            throw AuthException::invalid(['code' => ['请输入短信里的 6 位验证码']]);
        }
        $user = $this->findUser($account);
        if ($user === null) {
            $this->rejectCodeGuess($code);
        }
        $userId = OrgSql::int($user['id'] ?? null);
        if (!$this->userUsable($userId)) {
            $this->rejectCodeGuess($code);
        }
        $row = $this->connection->fetchAssociative(
            'SELECT id, code_hash, token_hash, failed_count FROM sand_system_recovery_ticket'
            . ' WHERE user_id = :user AND channel = \'sms\' AND used_time IS NULL AND revoked_time IS NULL'
            . ' AND expire_time > CURRENT_TIMESTAMP ORDER BY create_time DESC, id DESC LIMIT 1',
            ['user' => $userId],
        );
        if ($row === false) {
            $this->rejectCodeGuess($code);
        }
        $hash = is_string($row['code_hash'] ?? null) ? $row['code_hash'] : '';
        $ticketId = OrgSql::int($row['id'] ?? null);
        $matches = $hash !== '' && password_verify($code, $hash);
        if (($row['token_hash'] ?? null) !== null) {
            throw AuthException::invalidToken();
        }
        if (OrgSql::int($row['failed_count'] ?? 0) >= self::MAX_CODE_FAILURES) {
            throw AuthException::invalidToken();
        }
        if (!$matches) {
            $this->registerCodeFailure($ticketId);
            throw AuthException::invalidToken();
        }

        $ticket = ResetToken::generate();
        $updated = $this->connection->executeStatement(
            'UPDATE sand_system_recovery_ticket SET token_hash = :hash'
            . ' WHERE id = :id AND token_hash IS NULL AND used_time IS NULL AND revoked_time IS NULL AND expire_time > CURRENT_TIMESTAMP',
            ['hash' => $ticket->hash(), 'id' => $ticketId],
        );
        if ($updated !== 1) {
            throw AuthException::invalidToken();
        }

        return ['valid' => true, 'channel' => 'sms', 'ticket' => $ticket->plainText];
    }

    /**
     * @param array<string, mixed> $secondFactorProof
     *
     * @return array{reset: true}
     */
    public function resetPassword(
        string $plainText,
        string $newPassword,
        array $secondFactorProof = [],
        string $requestId = '',
        ?string $ip = null,
        ?string $device = null,
    ): array {
        $row = $this->ticketRow($plainText);
        if ($row === null) {
            throw AuthException::invalidToken();
        }
        $resetId = OrgSql::int($row['id'] ?? null);
        $userId = OrgSql::int($row['user_id'] ?? null);
        if (!$this->userUsable($userId)) {
            throw AuthException::invalidToken();
        }
        $this->secondFactor->assertEligible($userId, $secondFactorProof);
        $policy = new PasswordPolicyService($this->connection);
        $policy->assertNewPassword($userId, $newPassword);
        $hash = password_hash($newPassword, PASSWORD_ARGON2ID);
        $this->connection->transactional(function () use ($resetId, $userId, $hash, $policy, $requestId, $ip, $device): void {
            $this->connection->fetchOne('SELECT id FROM sand_system_user WHERE id = :id FOR UPDATE', ['id' => $userId]);
            $storedHash = $this->connection->fetchOne('SELECT password_hash FROM sand_system_user WHERE id = ?', [$userId]);
            $previousHash = is_string($storedHash) ? $storedHash : null;
            $used = $this->connection->executeStatement(
                'UPDATE sand_system_recovery_ticket SET used_time = CURRENT_TIMESTAMP'
                . ' WHERE id = :id AND used_time IS NULL AND revoked_time IS NULL AND expire_time > CURRENT_TIMESTAMP',
                ['id' => $resetId],
            );
            if ($used !== 1) {
                throw AuthException::invalidToken();
            }
            $tier = $this->holdsAdminTier($userId) ? 'admin' : 'normal';
            $changed = $this->connection->executeStatement(
                'UPDATE sand_system_user SET password_hash = :hash, password_policy_tier = :tier,'
                . ' must_change_password = false, must_change_reason = NULL, password_changed_time = CURRENT_TIMESTAMP,'
                . ' authz_version = authz_version + 1, update_time = CURRENT_TIMESTAMP'
                . ' WHERE id = :id AND delete_time IS NULL AND status = 1',
                ['hash' => $hash, 'tier' => $tier, 'id' => $userId],
            );
            if ($changed !== 1) {
                throw AuthException::invalidToken();
            }
            $policy->recordPassword($userId, $hash);
            $this->connection->executeStatement(
                'UPDATE sand_system_session SET revoked_time = CURRENT_TIMESTAMP, revoked_reason = \'password_reset\''
                . ' WHERE user_id = :id AND revoked_time IS NULL',
                ['id' => $userId],
            );
            $this->connection->executeStatement(
                'UPDATE sand_system_recovery_ticket SET revoked_time = CURRENT_TIMESTAMP, revoked_reason = \'password_reset\''
                . ' WHERE user_id = :user AND id <> :id AND used_time IS NULL AND revoked_time IS NULL',
                ['user' => $userId, 'id' => $resetId],
            );
            $name = OrgSql::str($this->connection->fetchOne('SELECT nickname FROM sand_system_user WHERE id = ?', [$userId]));
            $actor = new OrgActor($userId, $name, null, false, []);
            (new OrgAudit($this->connection))->record(
                $actor,
                'auth',
                'password-reset',
                '通过找回密码重置了自己的密码',
                'user',
                (string) $userId,
                $name,
                $requestId,
                $ip,
                $device,
            );
        });

        return ['reset' => true];
    }

    /** @return array{sent: true, channel: string, message: string} */
    private function requestProof(string $account, string $channel): array
    {
        $account = trim($account);
        if ($account === '' || strlen($account) > 128) {
            throw AuthException::invalid(['account' => ['请输入正确的账号、手机号或邮箱']]);
        }
        $delivery = $this->deliveries[$channel] ?? null;
        if ($delivery === null || !$delivery->available()) {
            throw AuthException::recoveryUnavailable();
        }
        $this->scheduler->defer(new RecoveryProofWork($this, $account, $channel, $delivery));

        return [
            'sent' => true,
            'channel' => $channel,
            'message' => $channel === 'email' ? self::EMAIL_MESSAGE : self::SMS_MESSAGE,
        ];
    }

    /**
     * 账号分支只发生在响应之后：存在、不存在、未绑定联系方式和投递失败都走同一固定响应。
     * @internal 只供 RecoveryProofWork 调度调用，不是页面/插件接口。
     */
    public function processProof(string $account, string $channel, PasswordResetDelivery $delivery): void
    {
        $user = $this->findUser($account);
        if ($user === null) {
            return;
        }
        $target = $channel === 'email'
            ? OrgSql::str($user['email'] ?? null)
            : OrgSql::str($user['phone'] ?? null);
        $usable = $channel === 'email'
            ? filter_var($target, FILTER_VALIDATE_EMAIL) !== false
            : preg_match('/^1[0-9]{10}$/', $target) === 1;
        if (!$usable) {
            return;
        }
        if ($channel === 'email') {
            $ticket = ResetToken::generate();
            $proof = $ticket->plainText;
            $code = null;
        } else {
            $ticket = null;
            $proof = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $code = $proof;
        }
        $this->storeTicket(OrgSql::int($user['id'] ?? null), $channel, $ticket, $code);
        try {
            $delivery->sendResetProof($target, $proof);
        } catch (PasswordResetDeliveryException) {
            // 对外仍然同文同形：投递成败不能反向暴露账号是否存在。
        }
    }

    private function storeTicket(int $userId, string $channel, ?ResetToken $ticket, ?string $code): void
    {
        if ($userId <= 0) {
            return;
        }
        $dialect = SqlDialect::fromConnection($this->connection);
        $codeHash = $code === null ? null : password_hash($code, PASSWORD_ARGON2ID);
        $this->connection->transactional(function () use ($userId, $channel, $ticket, $codeHash, $dialect): void {
            $this->connection->fetchOne('SELECT id FROM sand_system_user WHERE id = :id FOR UPDATE', ['id' => $userId]);
            $this->connection->executeStatement(
                'UPDATE sand_system_recovery_ticket SET revoked_time = CURRENT_TIMESTAMP, revoked_reason = \'replaced\''
                . ' WHERE user_id = :id AND used_time IS NULL AND revoked_time IS NULL',
                ['id' => $userId],
            );
            $this->connection->executeStatement(
                'INSERT INTO sand_system_recovery_ticket (id, user_id, channel, token_hash, code_hash, expire_time)'
                . ' VALUES (:id, :user, :channel, :token, :code, CURRENT_TIMESTAMP + ' . $dialect->intervalExpression(self::TOKEN_MINUTES, 'minute') . ')',
                [
                    'id' => SnowflakeRuntime::next(),
                    'user' => $userId,
                    'channel' => $channel,
                    'token' => $ticket?->hash(),
                    'code' => $codeHash,
                ],
            );
        });
    }

    /** @return array<string, mixed>|null */
    private function ticketRow(string $plainText): ?array
    {
        try {
            $token = ResetToken::fromPlainText($plainText);
        } catch (\InvalidArgumentException) {
            return null;
        }
        $row = $this->connection->fetchAssociative(
            'SELECT id, user_id, channel FROM sand_system_recovery_ticket'
            . ' WHERE token_hash = :hash AND used_time IS NULL AND revoked_time IS NULL AND expire_time > CURRENT_TIMESTAMP',
            ['hash' => $token->hash()],
        );

        return $row === false ? null : $row;
    }

    /** 无有效票据时也付出相近的哈希与写入成本，避免用响应用时反推账号状态。 */
    private function rejectCodeGuess(string $code): never
    {
        password_hash($code, PASSWORD_ARGON2ID);
        $this->connection->executeStatement(
            'UPDATE sand_system_recovery_ticket SET failed_count = failed_count WHERE id = 0',
        );

        throw AuthException::invalidToken();
    }

    private function registerCodeFailure(int $ticketId): void
    {
        if ($ticketId <= 0) {
            return;
        }
        $this->connection->executeStatement(
            'UPDATE sand_system_recovery_ticket SET'
            . ' revoked_time = CASE WHEN failed_count + 1 >= ' . self::MAX_CODE_FAILURES . ' THEN CURRENT_TIMESTAMP ELSE revoked_time END,'
            . ' revoked_reason = CASE WHEN failed_count + 1 >= ' . self::MAX_CODE_FAILURES . ' THEN \'failed\' ELSE revoked_reason END,'
            . ' failed_count = CASE WHEN failed_count + 1 >= ' . self::MAX_CODE_FAILURES . ' THEN ' . self::MAX_CODE_FAILURES . ' ELSE failed_count + 1 END'
            . ' WHERE id = :id AND used_time IS NULL AND revoked_time IS NULL',
            ['id' => $ticketId],
        );
    }

    /** @return array<string, mixed>|null */
    private function findUser(string $account): ?array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, email, phone FROM sand_system_user'
            . ' WHERE delete_time IS NULL AND status = 1'
            . ' AND (lower(username) = lower(:account) OR phone = :account OR lower(email) = lower(:account))'
            . ' ORDER BY id LIMIT 2',
            ['account' => $account],
        );
        if (count($rows) !== 1) {
            return null;
        }

        return $rows[0];
    }

    private function userUsable(int $userId): bool
    {
        $found = $this->connection->fetchOne(
            'SELECT 1 FROM sand_system_user WHERE id = ? AND delete_time IS NULL AND status = 1',
            [$userId],
        );

        return $found !== false && $found !== null;
    }

    private function holdsAdminTier(int $userId): bool
    {
        $found = $this->connection->fetchOne(
            'SELECT 1 FROM sand_system_user_role ur'
            . ' JOIN sand_system_role r ON r.id = ur.role_id'
            . ' WHERE ur.user_id = :id AND r.is_super = true',
            ['id' => $userId],
        );

        return $found !== false && $found !== null;
    }
}
