<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\File;

use Sandadmin\Domain\File\FileActor;
use Sandadmin\Domain\File\FileActorProvider;
use Sandadmin\Http\PrincipalProvider;

/** 把内核身份解析链给出的后台操作人收敛成文件模块执行主体。 */
final readonly class PrincipalFileActorProvider implements FileActorProvider
{
    public function __construct(private PrincipalProvider $principal)
    {
    }

    public function actor(object $request): ?FileActor
    {
        $actor = $this->principal->resolve($request);
        if ($actor === null || $actor->userId < 1) {
            return null;
        }
        $permissions = $actor->permissions;
        if ($actor->isSuper && !in_array('*', $permissions, true)) {
            $permissions[] = '*';
        }

        return new FileActor($actor->userId, $permissions);
    }
}
