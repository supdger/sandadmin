<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Tenancy;

/**
 * 宿主单组织 provider：部署只声明一个固定组织，未显式选择时解析到它，
 * 这不是多组织缺失时的默认回落；显式选择其他组织一律拒放。
 */
final class SingleOrgContextProvider implements TenantContextProviderInterface
{
    public function resolveOrg(OrgResolutionInput $input): OrgContextInterface
    {
        if ($input->requestedOrgId !== null && $input->requestedOrgId !== SingleOrgContext::DEFAULT_ORG_ID) {
            throw OrgContextException::forbidden();
        }

        return new SingleOrgContext();
    }
}
