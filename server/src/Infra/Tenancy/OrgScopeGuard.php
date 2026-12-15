<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Tenancy;

use Sandadmin\Domain\Tenancy\OrgContextException;
use Sandadmin\Domain\Tenancy\OrgContextInterface;
use Sandadmin\Http\OrgContextStore;

/**
 * 请求作用域复核：组织对象本身只是快照，不能证明当前执行单元仍属于它。
 * 缓存、存储与连接工厂每次取用时都必须走这里，请求结束后持有的旧对象
 * 会因上下文缺失或组织不一致而拒绝继续使用。
 */
final class OrgScopeGuard
{
    public static function requireActive(OrgContextInterface $org, ?OrgContextStore $contexts = null): void
    {
        $current = ($contexts ?? new OrgContextStore())->requireCurrent()->org();
        if (!self::sameOrganization($current, $org)) {
            throw OrgContextException::forbidden();
        }
    }

    private static function sameOrganization(OrgContextInterface $left, OrgContextInterface $right): bool
    {
        return $left->orgId() === $right->orgId()
            && $left->shardKey() === $right->shardKey()
            && $left->cachePrefix() === $right->cachePrefix()
            && $left->storagePrefix() === $right->storagePrefix();
    }
}
