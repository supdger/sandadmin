<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/**
 * 平台后台双因素策略：管理员账号强制；普通账号默认可选，
 * 任一启用角色要求绑定时也必须开启。产品用户体系不在此判定。
 */
final readonly class MfaPolicy
{
    public function __construct(
        public bool $required,
        public string $reason,
    ) {
        if (!in_array($this->reason, ['admin', 'role', 'optional'], true)) {
            throw new \InvalidArgumentException('双因素策略原因非法');
        }
    }

    public static function decide(SecurityUser $user): self
    {
        if ($user->isAdmin) {
            return new self(true, 'admin');
        }
        if ($user->roleRequiresMfa) {
            return new self(true, 'role');
        }

        return new self(false, 'optional');
    }

    public function mustEnroll(bool $enabled): bool
    {
        return $this->required && !$enabled;
    }
}
