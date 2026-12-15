<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Org;

use Sandadmin\Application\Error\ErrorText;
use Doctrine\DBAL\Connection;
use Sandadmin\Infra\Auth\WeakPasswordRuntime;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Infra\Id\SnowflakeRuntime;

/**
 * 平台后台账号口令策略。系统设置每次现读，不在常驻进程里缓存；
 * 历史密码只保存 Argon2id 摘要，明文只在本请求内存中参与校验。
 */
final class PasswordPolicyService
{
    private const ROTATION_ENABLED_KEY = 'security.password_rotation_enabled';
    private const EXPIRE_DAYS_KEY = 'security.password_expire_days';
    private const HISTORY_COUNT_KEY = 'security.password_history_count';
    private const DEFAULT_EXPIRE_DAYS = 90;
    private const DEFAULT_HISTORY_COUNT = 5;

    public function __construct(private readonly Connection $connection)
    {
    }

    /** @return array<string, mixed> */
    public function policy(int $userId): array
    {
        $row = $this->userRow($userId);
        $admin = $this->holdsAdminTier($userId);
        $rotation = $this->rotationSettings();
        $storedTier = OrgSql::str($row['password_policy_tier'] ?? null);
        $tier = in_array($storedTier, ['temp', 'normal', 'admin'], true) ? $storedTier : ($admin ? 'admin' : 'normal');

        return [
            'tier' => $tier,
            'min_length' => $admin ? 10 : 8,
            'require_letter' => true,
            'require_digit' => true,
            'forbid_weak' => self::forbidWeak(),
            'forbid_same_as_username' => true,
            'forbid_same_as_previous' => $rotation['history_count'],
            'rotation_enabled' => $rotation['enabled'],
            'expire_days' => $rotation['expire_days'],
            'password_expired' => $rotation['enabled'] && $this->expired($userId, $rotation['expire_days']),
        ];
    }

    /** 新口令校验不消费任何票据；找回票据在校验通过后才核销。 */
    public function assertNewPassword(int $userId, string $newPassword, string $field = 'new_password'): void
    {
        $row = $this->userRow($userId);
        $admin = $this->holdsAdminTier($userId);
        $minLength = $admin ? 10 : 8;
        if (strlen($newPassword) > 128) {
            throw OrgException::invalid([$field => [ErrorText::detail('password_too_long')]], ErrorText::detail('password_too_long'));
        }
        if (strlen($newPassword) < $minLength) {
            throw OrgException::invalid(
                [$field => [ErrorText::detail('password_min_length', ['min' => (string) $minLength])]],
                ErrorText::detail('password_too_short'),
            );
        }
        if (preg_match('/[A-Za-z]/', $newPassword) !== 1 || preg_match('/\d/', $newPassword) !== 1) {
            throw OrgException::invalid([$field => [ErrorText::detail('password_needs_letter_digit')]], ErrorText::detail('password_needs_letter_digit'));
        }
        $username = is_string($row['username'] ?? null) ? $row['username'] : '';
        if ($username !== '' && strcasecmp($newPassword, $username) === 0) {
            throw OrgException::invalid([$field => [ErrorText::detail('password_same_as_username')]], ErrorText::detail('password_same_as_username'));
        }
        self::assertNotWeak($newPassword, $field);
        $this->assertNotReusedRow($userId, $row, $newPassword, $field);
    }

    /** 只复用当前口令与历史摘要校验，不叠加长度等正式新口令规则。 */
    public function assertNotReused(int $userId, string $newPassword, string $field = 'new_password'): void
    {
        $this->assertNotReusedRow($userId, $this->userRow($userId), $newPassword, $field);
    }

    /** 记录新摘要；升级前已有口令在首次更换时一并补记，再按当前保留数量裁剪。 */
    public function recordPassword(int $userId, string $passwordHash, ?string $previousHash = null): void
    {
        $keep = $this->rotationSettings()['history_count'];
        if ($keep <= 0) {
            $this->connection->executeStatement('DELETE FROM sand_system_password_history WHERE user_id = ?', [$userId]);
            return;
        }
        if ($previousHash !== null && str_starts_with($previousHash, '$argon2id$')) {
            $recorded = OrgSql::int($this->connection->fetchOne(
                'SELECT COUNT(*) FROM sand_system_password_history WHERE user_id = :user AND password_hash = :hash',
                ['user' => $userId, 'hash' => $previousHash],
            ));
            if ($recorded === 0) {
                $this->insertHash($userId, $previousHash);
            }
        }
        $this->insertHash($userId, $passwordHash);
        $ids = $this->connection->fetchFirstColumn(
            'SELECT id FROM sand_system_password_history WHERE user_id = :id'
            . ' ORDER BY create_time DESC, id DESC LIMIT ' . $keep,
            ['id' => $userId],
        );
        $kept = [];
        foreach ($ids as $id) {
            $value = OrgSql::int($id);
            if ($value > 0) {
                $kept[] = $value;
            }
        }
        if ($kept === []) {
            $this->connection->executeStatement('DELETE FROM sand_system_password_history WHERE user_id = ?', [$userId]);
            return;
        }
        $this->connection->executeStatement(
            'DELETE FROM sand_system_password_history WHERE user_id = :user AND id NOT IN (' . implode(',', $kept) . ')',
            ['user' => $userId],
        );
    }

    /** @param array<string, mixed> $row */
    private function assertNotReusedRow(int $userId, array $row, string $newPassword, string $field): void
    {
        $currentHash = is_string($row['password_hash'] ?? null) ? $row['password_hash'] : '';
        if ($currentHash !== '' && password_verify($newPassword, $currentHash)) {
            throw OrgException::invalid([$field => [ErrorText::detail('password_same_as_current')]], ErrorText::detail('password_same_as_current'));
        }
        $count = $this->rotationSettings()['history_count'];
        if ($count <= 0) {
            return;
        }
        $hashes = $this->connection->fetchFirstColumn(
            'SELECT password_hash FROM sand_system_password_history WHERE user_id = :id'
            . ' ORDER BY create_time DESC, id DESC LIMIT ' . $count,
            ['id' => $userId],
        );
        foreach ($hashes as $hash) {
            if (is_string($hash) && password_verify($newPassword, $hash)) {
                throw OrgException::invalid(
                    [$field => [ErrorText::detail('password_recently_used_count', ['count' => (string) $count])]],
                    ErrorText::detail('password_reused'),
                );
            }
        }
    }

    private function insertHash(int $userId, string $passwordHash): void
    {
        $this->connection->executeStatement(
            'INSERT INTO sand_system_password_history (id, user_id, password_hash)'
            . ' VALUES (:id, :user, :hash)',
            [
                'id' => SnowflakeRuntime::next(),
                'user' => $userId,
                'hash' => $passwordHash,
            ],
        );
    }

    /** 过期只升级为强制改密，不踢掉当前会话；用户走既有强制改密通道换新。 */
    public function refreshExpiration(int $userId): bool
    {
        $rotation = $this->rotationSettings();
        $row = $this->connection->fetchAssociative(
            'SELECT must_change_password, must_change_reason FROM sand_system_user WHERE id = ? AND delete_time IS NULL',
            [$userId],
        );
        if ($row === false) {
            throw OrgException::userNotFound();
        }
        $expired = $rotation['enabled'] && $this->expired($userId, $rotation['expire_days']);
        if ($this->truthy($row['must_change_password'] ?? false)) {
            if (($row['must_change_reason'] ?? null) === 'expired' && !$expired) {
                $this->connection->executeStatement(
                    'UPDATE sand_system_user SET must_change_password = false, must_change_reason = NULL,'
                    . ' update_time = CURRENT_TIMESTAMP WHERE id = :id AND delete_time IS NULL AND must_change_reason = \'expired\'',
                    ['id' => $userId],
                );

                return false;
            }

            return true;
        }
        if (!$expired) {
            return false;
        }
        $this->connection->executeStatement(
            'UPDATE sand_system_user SET must_change_password = true, must_change_reason = \'expired\','
            . ' update_time = CURRENT_TIMESTAMP WHERE id = :id AND delete_time IS NULL AND must_change_password = false',
            ['id' => $userId],
        );

        return true;
    }

    /** @return array{enabled: bool, expire_days: int, history_count: int} */
    public function rotationSettings(): array
    {
        return [
            'enabled' => $this->truthy($this->setting(self::ROTATION_ENABLED_KEY, false)),
            'expire_days' => $this->boundedInt($this->setting(self::EXPIRE_DAYS_KEY, self::DEFAULT_EXPIRE_DAYS), 1, 3650, self::DEFAULT_EXPIRE_DAYS),
            'history_count' => $this->boundedInt($this->setting(self::HISTORY_COUNT_KEY, self::DEFAULT_HISTORY_COUNT), 0, 50, self::DEFAULT_HISTORY_COUNT),
        ];
    }

    private function expired(int $userId, int $expireDays): bool
    {
        $dialect = SqlDialect::fromConnection($this->connection);
        $found = $this->connection->fetchOne(
            'SELECT 1 FROM sand_system_user WHERE id = :id AND delete_time IS NULL'
            . ' AND password_changed_time + ' . $dialect->intervalExpression($expireDays, 'day') . ' <= CURRENT_TIMESTAMP',
            ['id' => $userId],
        );

        return $found !== false && $found !== null;
    }

    /** @return array<string, mixed> */
    private function userRow(int $userId): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id, username, password_hash, password_policy_tier FROM sand_system_user WHERE id = ? AND delete_time IS NULL',
            [$userId],
        );
        if ($row === false) {
            throw OrgException::userNotFound();
        }

        return $row;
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

    private function setting(string $key, bool|int $default): mixed
    {
        $dialect = SqlDialect::fromConnection($this->connection);
        $raw = $this->connection->fetchOne(
            'SELECT value FROM sand_system_setting WHERE ' . $dialect->identifier('key') . ' = :key',
            ['key' => $key],
        );
        if (!is_string($raw) && !is_int($raw) && !is_bool($raw)) {
            return $default;
        }
        if (!is_string($raw)) {
            return $raw;
        }
        $decoded = json_decode($raw, true);

        return $decoded === null && trim($raw) !== 'null' ? $default : $decoded;
    }

    private function boundedInt(mixed $value, int $minimum, int $maximum, int $default): int
    {
        if (!is_int($value)) {
            if (is_string($value) && preg_match('/^-?[0-9]+$/', $value) === 1) {
                $value = (int) $value;
            } else {
                return $default;
            }
        }

        return max($minimum, min($maximum, $value));
    }

    private function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }

    private static function forbidWeak(): bool
    {
        $config = function_exists('config') ? config('security') : null;
        if (!is_array($config) || !array_key_exists('forbid_weak', $config)) {
            return true;
        }

        return $config['forbid_weak'] !== false;
    }

    private static function assertNotWeak(string $password, string $field): void
    {
        if (!self::forbidWeak()) {
            return;
        }
        if (WeakPasswordRuntime::isWeak($password)) {
            throw OrgException::invalid([$field => [ErrorText::detail('password_weak')]]);
        }
    }
}
