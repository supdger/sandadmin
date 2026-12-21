<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** 组织维度配置读取端口；实现必须把不同组织的读取与配额键严格分开。 */
interface AiOrgStore
{
    public function get(int $orgId): ?AiOrgConfig;
}
