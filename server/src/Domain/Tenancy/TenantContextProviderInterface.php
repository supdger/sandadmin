<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Tenancy;

/**
 * 租户/组织上下文注入口（M-06/R-7）。框架中间件只认本接口：
 * 宿主实现返回唯一固定组织，产品侧多组织由 SandIAM SDK 实现。
 * 实现方必须在这里完成存在性、启停状态和成员/授权校验；无法给出
 * 可信组织时抛 OrgContextException，禁止返回 null 或回落默认组织。
 */
interface TenantContextProviderInterface
{
    /**
     * @throws OrgContextException 缺失、非法、停用、越权或组织服务不可用
     */
    public function resolveOrg(OrgResolutionInput $input): OrgContextInterface;
}
