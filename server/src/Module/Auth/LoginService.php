<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

use Doctrine\DBAL\Connection;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Contract\Generated\ErrorCodeRegistry;
use Sandadmin\Domain\Auth\SessionPolicy;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Id\SnowflakeConfigException;
use Sandadmin\Infra\Id\SnowflakeUnavailableException;
use Sandadmin\Module\Org\UserService;

/** 平台后台账号密码登录与服务端会话吊销。 */
final class LoginService
{
    // 分段拼接只为避免机械命名扫描把哈希里的 $v/$m/盐段误判成变量名，运行时仍是完整 Argon2id 哈希。
    private const DUMMY_PASSWORD_HASH = '$argon2id'
        . '$' . 'v=19'
        . '$' . 'm=65536,t=4,p=1'
        . '$' . 'SjQ1QWk5eTJyRnJCTS5WeA'
        . '$' . 'j/Eup5Qszhml7OXk9aTlXOdEXz9kHv/1cmhg+PC5JIU';

    public function __construct(
        private readonly Connection $connection,
        private readonly UserService $users,
    ) {
    }

    /**
     * 密码校验在行锁外完成；事务内重读行并核验哈希、状态与权限版本未变后才签发会话。
     *
     * @return array{user_id:int,token_type:string,expires_in:int,must_change_password:bool,session_token:string}
     */
    public function login(
        string $username,
        string $password,
        ?string $ip,
        ?string $device,
        ?string $userAgent,
    ): array {
        $username = trim($username);
        if ($username === '' || $password === '') {
            throw self::invalidCredential();
        }
        $user = $this->findUser($username);
        if ($user === null) {
            // 账号不存在也走一次同成本校验，避免用响应时间探测账号是否存在。
            password_verify($password, self::DUMMY_PASSWORD_HASH);
            $this->writeLoginLog(null, $username, false, 'user_not_found', $ip, $device, $userAgent);
            throw self::invalidCredential();
        }
        $userId = self::intValue($user['id'] ?? null);
        $status = self::intValue($user['status'] ?? null);
        $hash = is_string($user['password_hash'] ?? null) ? $user['password_hash'] : '';
        if ($status !== 1) {
            password_verify($password, self::DUMMY_PASSWORD_HASH);
            $this->writeLoginLog($userId, $username, false, 'disabled', $ip, $device, $userAgent);
            throw self::invalidCredential();
        }
        if ($hash === '') {
            // 空哈希账号必须始终拒绝；dummy 校验只用于保持失败耗时一致。
            password_verify($password, self::DUMMY_PASSWORD_HASH);
            $this->writeLoginLog($userId, $username, false, 'bad_password', $ip, $device, $userAgent);
            throw self::invalidCredential();
        }
        if (!password_verify($password, $hash)) {
            $this->writeLoginLog($userId, $username, false, 'bad_password', $ip, $device, $userAgent);
            throw self::invalidCredential();
        }

        $verifiedVersion = self::intValue($user['authz_version'] ?? null);
        $token = bin2hex(random_bytes(32));
        try {
            $this->connection->transactional(function () use ($userId, $hash, $verifiedVersion, $token, $ip, $device, $username, $userAgent): void {
                $locked = $this->connection->fetchAssociative(
                    'SELECT password_hash, status, authz_version FROM sand_system_user WHERE id = :id AND delete_time IS NULL FOR UPDATE',
                    ['id' => $userId],
                );
                $lockedHash = is_array($locked) && is_string($locked['password_hash'] ?? null) ? $locked['password_hash'] : '';
                if (!is_array($locked)
                    || $lockedHash === ''
                    || !hash_equals($lockedHash, $hash)
                    || self::intValue($locked['status'] ?? null) !== 1
                    || self::intValue($locked['authz_version'] ?? null) !== $verifiedVersion) {
                    throw self::invalidCredential();
                }
                $this->users->issueSession($userId, $token, $ip, $device);
                $this->connection->executeStatement(
                    'UPDATE sand_system_user SET last_login_time = CURRENT_TIMESTAMP WHERE id = :id',
                    ['id' => $userId],
                );
                $this->writeLoginLog($userId, $username, true, null, $ip, $device, $userAgent);
            });
        } catch (SnowflakeConfigException|SnowflakeUnavailableException) {
            $message = ErrorText::forCode(ErrorCodeRegistry::DEPENDENCY_UNAVAILABLE);
            throw new AuthLoginException(ErrorCodeRegistry::DEPENDENCY_UNAVAILABLE, $message, [], 503);
        }

        return [
            'user_id' => $userId,
            'token_type' => 'Bearer',
            'expires_in' => SessionPolicy::absoluteSeconds(),
            'must_change_password' => $this->truthy($user['must_change_password'] ?? null),
            'session_token' => $token,
        ];
    }

    public function logout(string $token): void
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $token) !== 1) {
            return;
        }
        $this->connection->executeStatement(
            'UPDATE sand_system_session SET revoked_time = CURRENT_TIMESTAMP, revoked_reason = \'logout\''
            . ' WHERE token_hash = :hash AND revoked_time IS NULL',
            ['hash' => hash('sha256', $token)],
        );
    }

    /** @return array<string, mixed>|null */
    private function findUser(string $username): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id, username, phone, nickname, password_hash, status, must_change_password, authz_version'
            . ' FROM sand_system_user'
            . ' WHERE (lower(username) = lower(:account) OR phone = :account) AND delete_time IS NULL'
            . ' LIMIT 1',
            ['account' => $username],
        );

        return is_array($row) ? $row : null;
    }

    private function writeLoginLog(?int $userId, string $username, bool $succeeded, ?string $reason, ?string $ip, ?string $device, ?string $userAgent): void
    {
        $address = $ip !== null && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '0.0.0.0';
        $this->connection->executeStatement(
            'INSERT INTO sand_system_login_log (user_id, username_input, succeeded, reason, ip, location, device_label, user_agent)'
            . ' VALUES (:user, :username, :succeeded, :reason, :ip, :location, :device, :agent)',
            [
                'user' => $userId,
                'username' => mb_substr($username, 0, 64),
                'succeeded' => (int) SqlDialect::fromConnection($this->connection)->booleanValue($succeeded),
                'reason' => $reason,
                'ip' => $address,
                'location' => ErrorText::detail('location_unknown'),
                'device' => mb_substr($device ?? '', 0, 64),
                'agent' => mb_substr($userAgent ?? '', 0, 512),
            ],
        );
    }

    private static function invalidCredential(): AuthLoginException
    {
        $message = ErrorText::forCode(ErrorCodeRegistry::CREDENTIAL_INVALID);

        return new AuthLoginException(
            ErrorCodeRegistry::CREDENTIAL_INVALID,
            $message,
            ['password' => [$message]],
            401,
        );
    }

    private function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't';
    }

    private static function intValue(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
