<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\command;

use PDO;
use Sandadmin\Infra\Db\SqlDialect;

/** 初始化管理员与安装状态；全部写操作幂等，重复执行不覆盖已有账号。 */
final class InstallAdmin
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
            if (!is_string($hash) || $hash === '') {
                throw new \RuntimeException('当前 PHP 不能生成 Argon2id 密码哈希');
            }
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
                throw new \RuntimeException('初始管理员创建后没有取到编号');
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
            ['name' => '总部'],
            'sand_system_dept',
            ['id'],
        );
        $created = is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0;
        if ($created <= 0) {
            throw new \RuntimeException('根部门创建后没有取到编号');
        }

        return $created;
    }

    private static function existingUserId(PDO $pdo, string $username, string $phone): int
    {
        $statement = $pdo->prepare(
            'SELECT id FROM sand_system_user WHERE delete_time IS NULL'
            . ' AND (phone = :phone OR (username IS NOT NULL AND lower(username) = lower(:username)))'
            . ' ORDER BY id LIMIT 1',
        );
        if ($statement === false) {
            throw new \RuntimeException('查询初始管理员失败');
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
            $pdo->exec(
                'UPDATE sand_system_installation SET setup_state = \'completed\','
                . ' setup_complete_time = CURRENT_TIMESTAMP, update_time = CURRENT_TIMESTAMP WHERE id = 1',
            );
            return;
        }
        $statement = $pdo->prepare(
            'INSERT INTO sand_system_installation (id, host_version, setup_state, setup_complete_time)'
            . ' VALUES (1, :version, \'completed\', CURRENT_TIMESTAMP)',
        );
        if ($statement === false || !$statement->execute(['version' => '1.0.0'])) {
            throw new \RuntimeException('写入安装状态失败');
        }
    }

    private static function assertAdminInput(string $username, string $phone, string $nickname, string $password): void
    {
        if (preg_match('/^[A-Za-z0-9_]{4,20}$/', $username) !== 1) {
            throw new \InvalidArgumentException('管理员账号必须是 4-20 位字母、数字或下划线');
        }
        if (preg_match('/^1[0-9]{10}$/', $phone) !== 1) {
            throw new \InvalidArgumentException('管理员手机号必须是 11 位、以 1 开头');
        }
        if (mb_strlen($nickname) < 1 || mb_strlen($nickname) > 20) {
            throw new \InvalidArgumentException('管理员姓名必须是 1-20 个字符');
        }
        if (strlen($password) < 8 || preg_match('/[A-Za-z]/', $password) !== 1 || preg_match('/[0-9]/', $password) !== 1) {
            throw new \InvalidArgumentException('管理员密码至少 8 位，并且要有字母和数字');
        }
    }
}
