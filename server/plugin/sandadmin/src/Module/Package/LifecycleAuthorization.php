<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 网页申请的授权凭据：登记时留下会话与授权版本，执行器认领时按数据库现状复核。
 * 申请可能排队很久，登记当时有权不代表执行时仍有权。
 */
interface LifecycleAuthorization
{
    /**
     * 登记时的授权凭据；申请人此刻不是有效会话中的超级管理员时返回 null。
     *
     * @return array{user_id: int, session_id: int, authz_version: int}|null
     */
    public function snapshot(int $userId, int $sessionId): ?array;

    /** 申请人仍是超级管理员、原会话仍有效且登记后授权没有变过，才允许执行。 */
    public function permits(LifecycleTask $task): bool;
}
