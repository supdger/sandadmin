<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Lifecycle;

use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Http\PrincipalProvider;

/** 由统一后台身份接缝解析生命周期详情可见身份。 */
final readonly class PrincipalLifecycleActorProvider implements LifecycleActorProvider
{
    public function __construct(private PrincipalProvider $principal)
    {
    }

    public function actor(object $request): ?LifecycleActor
    {
        $org = $this->principal->resolve($request);
        if ($org === null || $org->userId < 1) {
            return null;
        }
        $viewAll = $org->isSuper || $org->can(PermissionRegistry::PLUGIN_INDEX) || $org->can(PermissionRegistry::UPDATE_INDEX);

        return new LifecycleActor($org->userId, $viewAll);
    }
}
