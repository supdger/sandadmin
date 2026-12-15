<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Org;

use Doctrine\DBAL\Connection;
use Sandadmin\Module\Org\Exception\DeptNotEmptyException;
use Sandadmin\Module\Org\Exception\DeptStaleVersionException;
use Sandadmin\Module\Org\Exception\DeptNotFoundException;

/**
 * 删除部门（硬删除）及其表级联动：复检非空、删部门行、把数据范围指定集合
 * 因此变空的角色改为 self，全部在同一事务。role_dept 行由外键 CASCADE 清掉。
 */
final readonly class DeptDeletion
{
    private AuthzVersionService $versions;

    public function __construct(
        private Connection $connection,
        private DeptRepository $depts,
        private UserRepository $users,
        private RoleRepository $roles,
        ?AuthzVersionService $versions = null,
    ) {
        $this->versions = $versions ?? new AuthzVersionService($connection);
    }

    /**
     * 删除预检（GET /depts/{dept_id}/delete-check 的数据源）。
     * 口径与 delete() 事务内复检一致，但本方法不加锁、可能有读删竞态，
     * 最终判定以 delete() 的锁内复检为准。
     *
     * @param (\Closure(int): void)|null $afterVersionRead 首次取得部门版本后、返回预检前触发的同步钩子（仅用于并发交错测试）
     */
    public function check(int $deptId, ?\Closure $afterVersionRead = null): DeptDeleteCheck
    {
        return $this->buildCheck($deptId, $afterVersionRead);
    }

    /**
     * 删除部门。部门不存在抛 DeptNotFoundException；仍有未删除用户或下级
     * 部门抛 DeptNotEmptyException，整事务回滚。
     */
    public function delete(int $deptId, ?int $expectedVersion = null): void
    {
        $this->connection->transactional(function () use ($deptId, $expectedVersion): void {
            $locked = $this->depts->lockForUpdate($deptId);
            if ($locked === null) {
                throw new DeptNotFoundException('dept does not exist or has been deleted');
            }
            if ($expectedVersion !== null && $locked->version !== $expectedVersion) {
                throw new DeptStaleVersionException('dept version changed concurrently');
            }
            $check = $this->buildCheck($deptId);
            if ($check->childCount > 0 && $check->userCount > 0) {
                throw new DeptNotEmptyException('里面还有人。先删掉或移走下级部门，再把人调走');
            }
            if ($check->childCount > 0) {
                throw new DeptNotEmptyException('先删掉或移走下级部门');
            }
            if ($check->userCount > 0) {
                throw new DeptNotEmptyException('里面还有人。先把人调到别的部门，再来删除');
            }
            $soleRoleIds = array_column($check->affectedRoles, 'id');
            $customRoleIds = $this->roles->roleIdsUsingDept($deptId);
            $narrowedRoleIds = array_values(array_diff($customRoleIds, $soleRoleIds));
            if (!$this->depts->deleteWithVersion($deptId, $locked->version)) {
                if ($this->depts->find($deptId) === null) {
                    throw new DeptNotFoundException('dept does not exist or has been deleted');
                }
                throw new DeptStaleVersionException('dept version changed concurrently');
            }
            $this->versions->bumpRoleHolders($narrowedRoleIds, AuthzVersionService::CAUSE_DATA_SCOPE_CHANGED);
            $this->roles->scopeToSelf($soleRoleIds);
        });
    }

    /** 删除确认需要回传的当前业务版本；独立读取，最终删除仍由 If-Match 谓词裁决。 */
    public function version(int $deptId): int
    {
        $dept = $this->depts->find($deptId);
        if ($dept === null) {
            throw new DeptNotFoundException('dept does not exist or has been deleted');
        }

        return $dept->version;
    }

    /** @param (\Closure(int): void)|null $afterVersionRead */
    private function buildCheck(int $deptId, ?\Closure $afterVersionRead = null): DeptDeleteCheck
    {
        $dept = $this->depts->find($deptId);
        if ($dept === null) {
            throw new DeptNotFoundException('dept does not exist or has been deleted');
        }
        if ($afterVersionRead instanceof \Closure) {
            $afterVersionRead->__invoke($dept->version);
        }

        return new DeptDeleteCheck(
            $this->users->countInDept($deptId),
            $this->depts->countChildren($deptId),
            $this->roles->listSolelyScopedTo($deptId),
            $dept->version,
        );
    }
}
