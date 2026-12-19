<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Setup;

use PDO;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Infra\Db\SqlDialect;

/** 初始管理员与安装状态；全部写操作幂等，重复执行不覆盖已有账号。 */
final class InitialAdmin
{
    /**
     * @return array{state: string, user_id: int}
     */
    public static function create(
        PDO $pdo,
        string $username,
        string $phone,
        string $nickname,
        string $password,
    ): array {
        self::assertAdminInput($username, $phone, $nickname, $password);
        $dialect = SqlDialect::fromPdo($pdo);
        $started = !$pdo->inTransaction();
        if ($started) {
            $pdo->beginTransaction();
        }
        try {
            $deptId = self::deptId($pdo, $dialect);
            $existing = self::existingUserId($pdo, $username, $phone);
            if ($existing > 0) {
                self::markInstallationComplete($pdo);
                if ($started && $pdo->inTransaction()) {
                    $pdo->commit();
                }

                return ['state' => 'skipped', 'user_id' => $existing];
            }

            $hash = password_hash($password, PASSWORD_ARGON2ID);
            $row = $dialect->pdoInsertAndReturn(
                $pdo,
                'INSERT INTO sand_system_user (username, phone, nickname, dept_id, password_hash, password_policy_tier,'
                . ' must_change_password, is_super, is_admin, status)'
                . ' VALUES (:username, :phone, :nickname, :dept_id, :password_hash, \'admin\', false, true, true, 1)',
                [
                    'username' => $username,
                    'phone' => $phone,
                    'nickname' => $nickname,
                    'dept_id' => $deptId,
                    'password_hash' => $hash,
                ],
                'sand_system_user',
                ['id'],
            );
            $userId = is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0;
            if ($userId <= 0) {
                throw new \RuntimeException(ErrorText::detail('setup_admin_id_missing'));
            }
            self::markInstallationComplete($pdo);
            if ($started && $pdo->inTransaction()) {
                $pdo->commit();
            }

            return ['state' => 'created', 'user_id' => $userId];
        } catch (\Throwable $error) {
            if ($started && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    private static function deptId(PDO $pdo, SqlDialect $dialect): int
    {
        $statement = $pdo->query('SELECT id FROM sand_system_dept WHERE parent_id IS NULL ORDER BY id LIMIT 1');
        $id = $statement === false ? false : $statement->fetchColumn();
        if (is_numeric($id) && (int) $id > 0) {
            return (int) $id;
        }
        $row = $dialect->pdoInsertAndReturn(
            $pdo,
            'INSERT INTO sand_system_dept (name, sort, status) VALUES (:name, 0, 1)',
            ['name' => ErrorText::detail('setup_root_dept_name')],
            'sand_system_dept',
            ['id'],
        );
        $created = is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0;
        if ($created <= 0) {
            throw new \RuntimeException(ErrorText::detail('setup_dept_id_missing'));
        }

        return $created;
    }

    private static function existingUserId(PDO $pdo, string $username, string $phone): int
    {
        $statement = $pdo->prepare('SELECT id FROM sand_system_user WHERE delete_time IS NULL AND (phone = :phone OR (username IS NOT NULL AND lower(username) = lower(:username))) ORDER BY id LIMIT 1');
        if ($statement === false) {
            throw new \RuntimeException(ErrorText::detail('setup_admin_query_failed'));
        }
        $statement->execute(['phone' => $phone, 'username' => $username]);
        $id = $statement->fetchColumn();

        return is_numeric($id) ? (int) $id : 0;
    }

    private static function markInstallationComplete(PDO $pdo): void
    {
        $exists = $pdo->query('SELECT COUNT(*) FROM sand_system_installation WHERE id = 1');
        $count = $exists === false ? 0 : $exists->fetchColumn();
        if (is_numeric($count) && (int) $count > 0) {
            $pdo->exec("UPDATE sand_system_installation SET setup_state = 'completed', setup_complete_time = CURRENT_TIMESTAMP, update_time = CURRENT_TIMESTAMP WHERE id = 1");

            return;
        }
        $statement = $pdo->prepare("INSERT INTO sand_system_installation (id, host_version, setup_state, setup_complete_time) VALUES (1, :version, 'completed', CURRENT_TIMESTAMP)");
        if ($statement === false || !$statement->execute(['version' => '1.0.0'])) {
            throw new \RuntimeException(ErrorText::detail('setup_installation_write_failed'));
        }
    }

    private static function assertAdminInput(string $username, string $phone, string $nickname, string $password): void
    {
        if (preg_match('/^[A-Za-z0-9_]{4,20}$/', $username) !== 1) {
            throw new \InvalidArgumentException(ErrorText::detail('setup_admin_username_invalid'));
        }
        if (preg_match('/^1[0-9]{10}$/', $phone) !== 1) {
            throw new \InvalidArgumentException(ErrorText::detail('setup_admin_phone_invalid'));
        }
        if (mb_strlen($nickname) < 1 || mb_strlen($nickname) > 20) {
            throw new \InvalidArgumentException(ErrorText::detail('setup_admin_nickname_invalid'));
        }
        if (strlen($password) < 10 || preg_match('/[A-Za-z]/', $password) !== 1 || preg_match('/[0-9]/', $password) !== 1) {
            throw new \InvalidArgumentException(ErrorText::detail('setup_admin_password_invalid'));
        }
    }
}
