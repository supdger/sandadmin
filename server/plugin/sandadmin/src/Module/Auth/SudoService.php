<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

use Doctrine\DBAL\Connection;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Infra\Auth\SessionAuthenticator;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Security\DatabaseLimitStore;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgAudit;
use Sandadmin\Module\Org\OrgException;
use Sandadmin\Module\Org\OrgSql;

/** 会话级 sudo 二次验证：窗口只写当前会话行，吊销或轮换后自然失效。 */
final class SudoService
{
    public const WINDOW_SECONDS = 600;

    public function __construct(
        private readonly Connection $connection,
        private readonly OrgAudit $audit,
    ) {
    }

    /**
     * 重输当前密码确认 sudo。密码校验在行锁外完成，事务内重核会话、用户状态和哈希未变。
     *
     * @return array{sudo_until_time: string, expires_in: int}
     */
    public function confirm(string $token, string $password, string $requestId, ?string $ip, ?string $device): array
    {
        if ($password === '') {
            throw self::invalidCredential();
        }
        $authenticated = (new SessionAuthenticator($this->connection))->authenticate($token);
        $userId = (int) $authenticated->id;
        $sessionId = $authenticated->sessionId;
        if ($userId < 1 || $sessionId === null) {
            throw OrgException::unauthenticated();
        }
        $user = $this->connection->fetchAssociative(
            'SELECT id, nickname, dept_id, is_super, password_hash, status, authz_version'
            . ' FROM sand_system_user WHERE id = :id AND delete_time IS NULL',
            ['id' => $userId],
        );
        if (!is_array($user)) {
            throw OrgException::unauthenticated();
        }
        $this->assertConfirmAllowed($userId);
        $hash = is_string($user['password_hash'] ?? null) ? $user['password_hash'] : '';
        $actor = new OrgActor(
            $userId,
            OrgSql::str($user['nickname'] ?? ''),
            ($user['dept_id'] ?? null) === null ? null : OrgSql::int($user['dept_id']),
            $this->truthy($user['is_super'] ?? null),
            [],
            $sessionId,
        );
        if ($hash === '' || !password_verify($password, $hash)) {
            $this->audit->record(
                $actor,
                'auth',
                'sudo',
                '拒绝了 sudo 二次验证',
                'session',
                (string) $sessionId,
                '当前会话',
                $requestId,
                $ip,
                $device,
                null,
                false,
            );
            throw self::invalidCredential();
        }

        $dialect = SqlDialect::fromConnection($this->connection);
        $this->connection->transactional(function () use ($userId, $sessionId, $hash, $authenticated, $dialect, $actor, $requestId, $ip, $device): void {
            $lockedUser = $this->connection->fetchAssociative(
                'SELECT password_hash, status, authz_version FROM sand_system_user WHERE id = :id AND delete_time IS NULL FOR UPDATE',
                ['id' => $userId],
            );
            $lockedSession = $this->connection->fetchAssociative(
                'SELECT id FROM sand_system_session'
                . ' WHERE id = :id AND user_id = :user_id AND revoked_time IS NULL AND expire_time > CURRENT_TIMESTAMP FOR UPDATE',
                ['id' => $sessionId, 'user_id' => $userId],
            );
            if (!is_array($lockedUser) || !is_array($lockedSession)
                || !is_string($lockedUser['password_hash'] ?? null)
                || !hash_equals($hash, $lockedUser['password_hash'])
                || OrgSql::int($lockedUser['status'] ?? null) !== 1
                || OrgSql::int($lockedUser['authz_version'] ?? null) !== $authenticated->authzVersion) {
                throw OrgException::unauthenticated();
            }
            $this->connection->executeStatement(
                'UPDATE sand_system_session SET sudo_until_time = CURRENT_TIMESTAMP + '
                . $dialect->intervalExpression(self::WINDOW_SECONDS, 'second')
                . ' WHERE id = :id AND revoked_time IS NULL',
                ['id' => $sessionId],
            );
            $this->audit->record(
                $actor,
                'auth',
                'sudo',
                '完成了 sudo 二次验证',
                'session',
                (string) $sessionId,
                '当前会话',
                $requestId,
                $ip,
                $device,
            );
        });
        $until = $this->connection->fetchOne(
            'SELECT sudo_until_time FROM sand_system_session WHERE id = :id',
            ['id' => $sessionId],
        );

        return [
            'sudo_until_time' => is_string($until) ? $until : '',
            'expires_in' => self::WINDOW_SECONDS,
        ];
    }

    /** 高危写调用点统一 fail-closed：没有绑定会话、未提权或窗口过期都拒绝。 */
    public function assertActive(OrgActor $actor): void
    {
        if ($actor->sessionId === null || $actor->sessionId < 1) {
            throw OrgException::sudoRequired();
        }
        $valid = $this->connection->fetchOne(
            'SELECT 1 FROM sand_system_session'
            . ' WHERE id = :id AND user_id = :user_id AND revoked_time IS NULL'
            . ' AND sudo_until_time IS NOT NULL AND sudo_until_time > CURRENT_TIMESTAMP',
            ['id' => $actor->sessionId, 'user_id' => $actor->userId],
        );
        if ($valid === false || $valid === null) {
            throw OrgException::sudoRequired();
        }
    }

    /**
     * sudo 输入的是真实账号密码，不能只靠登录页限流。确认次数按账号跨会话共享；
     * 先计数再验密码，并发猜测也不能绕过窗口上限。
     */
    private function assertConfirmAllowed(int $userId): void
    {
        $limit = 10;
        $windowSeconds = 600;
        if (function_exists('config')) {
            $config = config('plugin.sandadmin.rate_limit');
            $rule = is_array($config) && is_array($config['sudo'] ?? null) ? $config['sudo'] : [];
            if (is_int($rule['account_limit'] ?? null)) {
                $limit = max(1, $rule['account_limit']);
            }
            if (is_int($rule['account_window_seconds'] ?? null)) {
                $windowSeconds = max(1, $rule['account_window_seconds']);
            }
        }
        $decision = (new DatabaseLimitStore($this->connection))->hit(
            'account',
            'sudo|user:' . $userId,
            $limit,
            $windowSeconds,
        );
        if (!$decision->allowed) {
            $message = ErrorText::forCode(ErrorCodeRegistry::RATE_LIMITED);
            throw new AuthLoginException(
                ErrorCodeRegistry::RATE_LIMITED,
                $message,
                [],
                429,
                max(1, $decision->retryAfterSeconds),
            );
        }
    }

    private function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }

    private static function invalidCredential(): AuthLoginException
    {
        $message = ErrorText::forCode(ErrorCodeRegistry::CREDENTIAL_INVALID);

        return new AuthLoginException(ErrorCodeRegistry::CREDENTIAL_INVALID, $message, ['password' => [$message]], 401);
    }
}
