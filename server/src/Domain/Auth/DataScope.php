<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Auth;

/** 角色数据范围；存储值与 sand_system_role.data_scope 的 CHECK 枚举一致。 */
enum DataScope: string
{
    case All = 'all';
    case DeptAndChild = 'dept_and_child';
    case Dept = 'dept';
    case SelfOnly = 'self';
    case Custom = 'custom';

    /** @throws DataScopeException 缺失或未知范围一律按完整性错误处理 */
    public static function parse(mixed $stored): self
    {
        if (!is_string($stored) || $stored === '') {
            throw new DataScopeException('数据范围缺失');
        }
        $scope = self::tryFrom($stored);
        if ($scope === null) {
            throw new DataScopeException('数据范围未知');
        }

        return $scope;
    }
}
