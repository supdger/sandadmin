<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Tenancy;

use Sandadmin\Domain\Tenancy\OrgContextInterface;
use Sandadmin\Domain\Tenancy\OrgResolutionInput;
use Sandadmin\Domain\Tenancy\TenantContextProviderInterface;

/** 延迟装配组织 provider：容器启动不碰数据库配置，首次真实解析时才取本进程连接。 */
final class LazyTenantContextProvider implements TenantContextProviderInterface
{
    /** @var \Closure(): TenantContextProviderInterface */
    private readonly \Closure $factory;

    private ?TenantContextProviderInterface $inner = null;

    /** @param \Closure(): TenantContextProviderInterface $factory */
    public function __construct(\Closure $factory)
    {
        $this->factory = $factory;
    }

    public function resolveOrg(OrgResolutionInput $input): OrgContextInterface
    {
        if (!$this->inner instanceof TenantContextProviderInterface) {
            $factory = $this->factory;
            $inner = $factory->__invoke();
            if (!$inner instanceof TenantContextProviderInterface) {
                throw new \LogicException('组织 provider 工厂返回类型非法');
            }
            $this->inner = $inner;
        }

        return $this->inner->resolveOrg($input);
    }
}
