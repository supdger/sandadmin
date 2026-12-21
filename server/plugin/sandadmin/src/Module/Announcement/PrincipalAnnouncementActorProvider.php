<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Announcement;

use Sandadmin\Http\PrincipalProvider;

/** 把统一后台身份解析链给出的操作人收敛成公告与消息中心执行主体。 */
final readonly class PrincipalAnnouncementActorProvider implements AnnouncementActorProvider
{
    public function __construct(private PrincipalProvider $principal)
    {
    }

    public function actor(object $request): ?AnnouncementActor
    {
        $org = $this->principal->resolve($request);
        if ($org === null || $org->userId < 1) {
            return null;
        }

        return new AnnouncementActor(
            $org->userId,
            $org->name,
            $org->deptId,
            $org->permissions,
            $org->isSuper,
        );
    }
}
