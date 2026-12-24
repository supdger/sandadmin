<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin;

/** 宿主受控组织统计查询接口（controlled_service），只返回聚合统计与当前操作人角色摘要。 */
interface HostOrgStatsQueryInterface
{
    /**
     * @return array{
     *     org_id: string,
     *     active_user_count: int,
     *     active_role_count: int,
     *     actor_role_count: int,
     *     actor_roles: list<array{id: string, name: string, code: string}>
     * }
     */
    public function summary(PluginTrustedIdentityInterface $identity, int $orgId = 1): array;
}
