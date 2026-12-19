<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** 组织成员与权限码判定端口；实现接内核权限体系，沙箱不自己解析身份。 */
interface AiPermissionProbe
{
    public function inOrg(int $orgId, int $actorId): bool;

    public function hasPermission(int $orgId, int $actorId, string $permission): bool;
}
