<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Task;

use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Http\PrincipalProvider;

/** 由统一后台身份接缝解析任务可见身份。 */
final readonly class PrincipalTaskActorProvider implements TaskActorProvider
{
    public function __construct(private PrincipalProvider $principal)
    {
    }

    public function actor(object $request): ?TaskActor
    {
        $org = $this->principal->resolve($request);
        if ($org === null || $org->userId < 1) {
            return null;
        }

        return new TaskActor(
            $org->userId,
            $org->isSuper || $org->can(PermissionRegistry::TASK_INDEX),
        );
    }
}
