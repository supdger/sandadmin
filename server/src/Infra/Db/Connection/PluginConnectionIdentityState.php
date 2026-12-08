<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

/** 插件连接身份共享状态：身份对象被复制时仍共用同一吊销点。 */
final class PluginConnectionIdentityState
{
    private bool $active = true;

    public function isActive(): bool
    {
        return $this->active;
    }

    public function revoke(): void
    {
        $this->active = false;
    }
}
