<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Auth;

/**
 * 权限版本变更 outbox 契约。实现必须把事件写进与业务更新相同的本地事务；
 * relay 按事件编号去重，失败重投，绝不把未提交版本通知给 Redis。
 */
interface AuthzVersionOutbox
{
    /**
     * @param list<int> $userIds 本次版本递增的未删除用户
     */
    public function appendUsers(array $userIds, string $cause): void;

    /** 菜单等全局权限面变化时使用；relay 收到后做全员失效/重算。 */
    public function appendAll(string $cause): void;
}
