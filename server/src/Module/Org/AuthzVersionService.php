<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Org;

use Sandadmin\Application\Error\ErrorText;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Sandadmin\Domain\Auth\AuthzVersionOutbox;

/**
 * 权限版本唯一写入口。版本只走 `authz_version + 1` 原子递增；
 * outbox 追加与业务更新处在同一事务里，服务自身没有请求态。
 */
final class AuthzVersionService
{
    public const CAUSE_ROLE_CHANGED = 'role_changed';
    public const CAUSE_DATA_SCOPE_CHANGED = 'data_scope_changed';
    public const CAUSE_USER_ROLES_CHANGED = 'user_roles_changed';
    public const CAUSE_MENU_CHANGED = 'menu_changed';
    public const CAUSE_ACCOUNT_CHANGED = 'account_changed';

    private const CAUSE_PATTERN = '/^[a-z][a-z0-9_]{2,60}$/';

    public function __construct(
        private readonly Connection $connection,
        private readonly ?AuthzVersionOutbox $outbox = null,
    ) {
    }

    /** @param list<int> $userIds */
    public function bumpUsers(array $userIds, string $cause): int
    {
        $userIds = $this->positiveIds($userIds);
        if ($userIds === []) {
            return 0;
        }
        $this->assertCause($cause);
        $ownTransaction = $this->startTransaction();
        try {
            $changed = $this->bumpUsersAtomic($userIds, $cause);
            $this->commitTransaction($ownTransaction);

            return $changed;
        } catch (\Throwable $error) {
            $this->rollbackTransaction($ownTransaction);
            throw $error;
        }
    }

    /** 菜单等全局权限面变化：递增所有未删除用户，不写死具体版本值。 */
    public function bumpAllUsers(string $cause): int
    {
        $this->assertCause($cause);
        $ownTransaction = $this->startTransaction();
        try {
            $changed = (int) $this->connection->executeStatement(
                'UPDATE sand_system_user SET authz_version = authz_version + 1, update_time = CURRENT_TIMESTAMP'
                . ' WHERE delete_time IS NULL',
            );
            if ($changed > 0) {
                $this->outbox?->appendAll($cause);
            }
            $this->commitTransaction($ownTransaction);

            return $changed;
        } catch (\Throwable $error) {
            $this->rollbackTransaction($ownTransaction);
            throw $error;
        }
    }

    /**
     * 递增当前持有任一指定角色的未删除用户。先查主体再更新，outbox 只承载
     * 本次实际受影响的主体；两条语句在同一事务里。
     *
     * @param list<int> $roleIds
     */
    public function bumpRoleHolders(array $roleIds, string $cause): int
    {
        $roleIds = $this->positiveIds($roleIds);
        if ($roleIds === []) {
            return 0;
        }
        $this->assertCause($cause);
        $ownTransaction = $this->startTransaction();
        try {
            $userIds = [];
            foreach ($this->connection->iterateColumn(
                'SELECT DISTINCT ur.user_id FROM sand_system_user_role ur'
                . ' JOIN sand_system_user u ON u.id = ur.user_id AND u.delete_time IS NULL'
                . ' WHERE ur.role_id IN (:role_ids)',
                ['role_ids' => $roleIds],
                ['role_ids' => ArrayParameterType::INTEGER],
            ) as $userId) {
                if (is_numeric($userId) && (int) $userId > 0) {
                    $userIds[] = (int) $userId;
                }
            }
            $changed = $this->bumpUsersAtomic($userIds, $cause);
            $this->commitTransaction($ownTransaction);

            return $changed;
        } catch (\Throwable $error) {
            $this->rollbackTransaction($ownTransaction);
            throw $error;
        }
    }

    /**
     * 部门树变化只影响持「本部门及下级」角色、且本人部门落在新旧祖先链上的用户。
     *
     * @param list<int> $deptIds
     */
    public function bumpDeptTreeUsers(array $deptIds, string $cause): int
    {
        $deptIds = $this->positiveIds($deptIds);
        if ($deptIds === []) {
            return 0;
        }
        $this->assertCause($cause);
        $ownTransaction = $this->startTransaction();
        try {
            $userIds = [];
            foreach ($this->connection->iterateColumn(
                'SELECT DISTINCT ur.user_id FROM sand_system_user_role ur'
                . ' JOIN sand_system_role r ON r.id = ur.role_id AND r.data_scope = \'dept_and_child\''
                . ' JOIN sand_system_user u ON u.id = ur.user_id AND u.delete_time IS NULL'
                . ' WHERE u.dept_id IN (:dept_ids)',
                ['dept_ids' => $deptIds],
                ['dept_ids' => ArrayParameterType::INTEGER],
            ) as $userId) {
                if (is_numeric($userId) && (int) $userId > 0) {
                    $userIds[] = (int) $userId;
                }
            }
            $changed = $this->bumpUsersAtomic($userIds, $cause);
            $this->commitTransaction($ownTransaction);

            return $changed;
        } catch (\Throwable $error) {
            $this->rollbackTransaction($ownTransaction);
            throw $error;
        }
    }

    public function currentVersion(int $userId): ?int
    {
        if ($userId <= 0) {
            return null;
        }
        $raw = $this->connection->fetchOne(
            'SELECT authz_version FROM sand_system_user WHERE id = :id AND status = 1 AND delete_time IS NULL',
            ['id' => $userId],
        );

        return is_numeric($raw) ? (int) $raw : null;
    }

    /** @param list<int> $userIds */
    private function bumpUsersAtomic(array $userIds, string $cause): int
    {
        $userIds = $this->positiveIds($userIds);
        if ($userIds === []) {
            return 0;
        }
        $changed = (int) $this->connection->executeStatement(
            'UPDATE sand_system_user SET authz_version = authz_version + 1, update_time = CURRENT_TIMESTAMP'
            . ' WHERE id IN (:ids) AND delete_time IS NULL',
            ['ids' => $userIds],
            ['ids' => ArrayParameterType::INTEGER],
        );
        if ($changed > 0) {
            $this->outbox?->appendUsers($userIds, $cause);
        }

        return $changed;
    }

    private function startTransaction(): bool
    {
        if ($this->connection->isTransactionActive()) {
            return false;
        }
        $this->connection->beginTransaction();

        return true;
    }

    private function commitTransaction(bool $ownTransaction): void
    {
        if ($ownTransaction) {
            $this->connection->commit();
        }
    }

    private function rollbackTransaction(bool $ownTransaction): void
    {
        if ($ownTransaction && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
    }

    /**
     * @param list<int> $ids
     *
     * @return list<int>
     */
    private function positiveIds(array $ids): array
    {
        $result = [];
        foreach ($ids as $id) {
            if ($id > 0 && !in_array($id, $result, true)) {
                $result[] = $id;
            }
        }

        return $result;
    }

    private function assertCause(string $cause): void
    {
        if (preg_match(self::CAUSE_PATTERN, $cause) !== 1) {
            throw new \InvalidArgumentException(ErrorText::detail('authz_cause_invalid'));
        }
    }
}
