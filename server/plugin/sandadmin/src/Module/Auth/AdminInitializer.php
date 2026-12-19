<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Sandadmin\Infra\Auth\WeakPasswordList;
use Sandadmin\Infra\Auth\WeakPasswordRuntime;
use Sandadmin\Infra\Db\SqlDialect;

/** 首次管理员初始化：只负责创建闭环，重复执行绝不覆盖既有口令。 */
final class AdminInitializer
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @return array{created:bool,username:string,user_id:int|null,existing_username:string|null}
     */
    public function initialize(string $username, #[\SensitiveParameter] string $password, string $phone, ?string $nickname = null): array
    {
        $username = trim($username);
        $phone = trim($phone);
        $resolvedNickname = $nickname === null || trim($nickname) === ''
            ? AdminInitText::text('user_nickname')
            : trim($nickname);
        $this->assertValid($username, $password, $phone, $resolvedNickname);

        return $this->connection->transactional(function () use ($username, $password, $phone, $resolvedNickname): array {
            $this->acquireInitLock();

            $existing = $this->connection->fetchAssociative(
                'SELECT id, username, phone FROM sand_system_user WHERE is_super AND status = 1 AND delete_time IS NULL ORDER BY id ASC LIMIT 1',
            );
            if (is_array($existing)) {
                $existingId = is_numeric($existing['id'] ?? null) ? (int) $existing['id'] : null;
                $name = is_string($existing['username'] ?? null) && $existing['username'] !== ''
                    ? $existing['username']
                    : (is_string($existing['phone'] ?? null) ? $existing['phone'] : '');
                $this->markInstallationComplete();

                return ['created' => false, 'username' => $username, 'user_id' => $existingId, 'existing_username' => $name];
            }
            $conflict = $this->connection->fetchOne(
                'SELECT COUNT(*) FROM sand_system_user WHERE delete_time IS NULL AND (lower(username) = lower(:username) OR phone = :phone)',
                ['username' => $username, 'phone' => $phone],
            );
            if (is_numeric($conflict) && (int) $conflict > 0) {
                throw new \RuntimeException(AdminInitText::text('account_or_phone_conflict'));
            }

            $deptId = $this->ensureDept();
            $roleId = $this->ensureSuperRole();
            $userId = $this->insertUser($username, $password, $phone, $resolvedNickname, $deptId);
            $this->connection->insert('sand_system_user_role', ['user_id' => $userId, 'role_id' => $roleId]);
            $this->markInstallationComplete();

            return ['created' => true, 'username' => $username, 'user_id' => $userId, 'existing_username' => null];
        });
    }

    public static function generatePassword(): string
    {
        $letters = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ';
        $digits = '23456789';
        $alphabet = $letters . $digits;
        $password = $letters[random_int(0, strlen($letters) - 1)]
            . $digits[random_int(0, strlen($digits) - 1)];
        while (strlen($password) < 20) {
            $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        $characters = str_split($password);
        for ($index = count($characters) - 1; $index > 0; $index--) {
            $swap = random_int(0, $index);
            [$characters[$index], $characters[$swap]] = [$characters[$swap], $characters[$index]];
        }

        return implode('', $characters);
    }

    /**
     * 双库并发初始化原子互斥：先幂等确保单行安装记录（id=1）存在，再以 FOR UPDATE 串行化，
     * 防止并发执行 sand:install / sand:init-admin 同时读到空超管导致重复建号或冲突。
     */
    private function acquireInitLock(): void
    {
        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof PostgreSQLPlatform) {
            $this->connection->executeStatement(
                'INSERT INTO sand_system_installation (id, host_version, setup_state)'
                . ' VALUES (1, \'1.0.0\', \'pending_password\') ON CONFLICT (id) DO NOTHING',
            );
            $this->connection->fetchOne('SELECT id FROM sand_system_installation WHERE id = 1 FOR UPDATE');

            return;
        }
        if ($platform instanceof AbstractMySQLPlatform) {
            $this->connection->executeStatement(
                'INSERT IGNORE INTO sand_system_installation (id, host_version, setup_state)'
                . ' VALUES (1, \'1.0.0\', \'pending_password\')',
            );
            $this->connection->fetchOne('SELECT id FROM sand_system_installation WHERE id = 1 FOR UPDATE');
        }
    }

    private function assertValid(string $username, #[\SensitiveParameter] string $password, string $phone, string $nickname): void
    {
        if (preg_match('/\A[A-Za-z0-9_]{4,20}\z/', $username) !== 1) {
            throw new \InvalidArgumentException(AdminInitText::text('username_format_invalid'));
        }
        if (preg_match('/\A1[0-9]{10}\z/', $phone) !== 1) {
            throw new \InvalidArgumentException(AdminInitText::text('phone_format_invalid'));
        }
        if (mb_strlen($nickname) < 1 || mb_strlen($nickname) > 20) {
            throw new \InvalidArgumentException(AdminInitText::text('nickname_format_invalid'));
        }
        if (preg_match('/\A[0-9]{11}\z/', $username) === 1 && $username !== $phone) {
            throw new \InvalidArgumentException(AdminInitText::text('numeric_username_must_equal_phone'));
        }
        if (strlen($password) < 12 || preg_match('/[A-Za-z]/', $password) !== 1 || preg_match('/\d/', $password) !== 1) {
            throw new \InvalidArgumentException(AdminInitText::text('password_strength_invalid'));
        }
        if (strcasecmp($password, $username) === 0) {
            throw new \InvalidArgumentException(AdminInitText::text('password_same_as_username'));
        }
        if ($this->isWeakPassword($password)) {
            throw new \InvalidArgumentException(AdminInitText::text('weak_password_rejected'));
        }
    }

    private function isWeakPassword(string $password): bool
    {
        if (WeakPasswordRuntime::isWeak($password)) {
            return true;
        }
        if (WeakPasswordRuntime::ready()) {
            return false;
        }
        $path = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'resource' . DIRECTORY_SEPARATOR . 'security' . DIRECTORY_SEPARATOR . 'weak-passwords.txt';

        return WeakPasswordList::fromFile($path)->isWeak($password);
    }

    private function ensureDept(): int
    {
        $id = $this->connection->fetchOne(
            'SELECT id FROM sand_system_dept WHERE parent_id IS NULL AND name = :name ORDER BY id ASC LIMIT 1',
            ['name' => AdminInitText::text('dept_name')],
        );
        if (is_numeric($id)) {
            return (int) $id;
        }

        return $this->insertAndReturnId(
            'INSERT INTO sand_system_dept (parent_id, name, sort, status) VALUES (NULL, :name, 0, 1)',
            ['name' => AdminInitText::text('dept_name')],
            'sand_system_dept',
        );
    }

    private function ensureSuperRole(): int
    {
        $id = $this->connection->fetchOne('SELECT id FROM sand_system_role WHERE is_super ORDER BY id ASC LIMIT 1');
        if (is_numeric($id)) {
            return (int) $id;
        }

        return $this->insertAndReturnId(
            'INSERT INTO sand_system_role (name, code, remark, data_scope, is_system, is_super, status)'
            . ' VALUES (:name, :code, :remark, \'all\', :is_system, :is_super, 1)',
            [
                'name' => AdminInitText::text('role_name'),
                'code' => 'super',
                'remark' => AdminInitText::text('role_remark'),
                'is_system' => $this->booleanValue(true),
                'is_super' => $this->booleanValue(true),
            ],
            'sand_system_role',
        );
    }

    private function insertUser(string $username, #[\SensitiveParameter] string $password, string $phone, string $nickname, int $deptId): int
    {
        return $this->insertAndReturnId(
            'INSERT INTO sand_system_user (username, phone, nickname, dept_id, password_hash, password_policy_tier,'
            . ' must_change_password, must_change_reason, is_super, is_admin, status)'
            . ' VALUES (:username, :phone, :nickname, :dept_id, :password_hash, \'admin\','
            . ' :must_change, NULL, :is_super, :is_admin, 1)',
            [
                'username' => $username,
                'phone' => $phone,
                'nickname' => $nickname,
                'dept_id' => $deptId,
                'password_hash' => password_hash($password, PASSWORD_ARGON2ID),
                'must_change' => $this->booleanValue(false),
                'is_super' => $this->booleanValue(true),
                'is_admin' => $this->booleanValue(true),
            ],
            'sand_system_user',
        );
    }

    private function markInstallationComplete(): void
    {
        $exists = $this->connection->fetchOne('SELECT COUNT(*) FROM sand_system_installation WHERE id = 1');
        if (is_numeric($exists) && (int) $exists > 0) {
            $this->connection->executeStatement(
                'UPDATE sand_system_installation SET setup_state = \'completed\', setup_complete_time = COALESCE(setup_complete_time, CURRENT_TIMESTAMP),'
                . ' update_time = CURRENT_TIMESTAMP WHERE id = 1',
            );

            return;
        }
        $this->connection->executeStatement(
            'INSERT INTO sand_system_installation (id, host_version, setup_state, setup_complete_time)'
            . ' VALUES (1, \'1.0.0\', \'completed\', CURRENT_TIMESTAMP)',
        );
    }

    private function booleanValue(bool $value): int
    {
        // PostgreSQL/MySQL 的 boolean 输入都接受 0/1；PDO 对 false 直绑会转成空串。
        return $value ? 1 : 0;
    }

    /** @param array<string, mixed> $params */
    private function insertAndReturnId(string $sql, array $params, string $table): int
    {
        $platform = $this->connection->getDatabasePlatform();
        if ($platform instanceof PostgreSQLPlatform || $platform instanceof AbstractMySQLPlatform) {
            $inserted = SqlDialect::fromConnection($this->connection)->insertAndReturn(
                $this->connection,
                $sql,
                $params,
                $table,
                ['id'],
            );

            return is_numeric($inserted['id'] ?? null) ? (int) $inserted['id'] : 0;
        }
        $this->connection->executeStatement($sql, $params);
        $id = $this->connection->lastInsertId();

        return is_numeric($id) ? (int) $id : 0;
    }
}
