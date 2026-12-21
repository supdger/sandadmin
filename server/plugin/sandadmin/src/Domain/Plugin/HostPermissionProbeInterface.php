<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin;

/** 宿主受控权限探针接口（controlled_service），替代插件直查用户/角色/权限表。 */
interface HostPermissionProbeInterface
{
    public function inOrg(int $orgId, int $actorId): bool;

    public function hasPermission(int $orgId, int $actorId, string $permission): bool;

    public function authzVersion(int $actorId): ?int;
}
