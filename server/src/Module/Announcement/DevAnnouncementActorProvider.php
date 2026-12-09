<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Announcement;

use Doctrine\DBAL\Connection;
use Sandadmin\Http\DevPrincipal;

/** 开发本机登录优先；无开发令牌时交给正式会话身份链。 */
final class DevAnnouncementActorProvider implements AnnouncementActorProvider
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ?AnnouncementActorProvider $fallback = null,
    ) {
    }

    public function actor(object $request): ?AnnouncementActor
    {
        $principal = (new DevPrincipal($this->connection))->resolve($request);
        if ($principal === null) {
            return $this->fallback?->actor($request);
        }

        return new AnnouncementActor($principal->userId, $principal->name, $principal->deptId, [], true);
    }
}
