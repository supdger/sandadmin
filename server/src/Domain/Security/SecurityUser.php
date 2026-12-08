<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/** 双因素判定需要的后台账号快照；不含口令哈希。 */
final readonly class SecurityUser
{
    public function __construct(
        public int $id,
        public string $accountName,
        public bool $isAdmin,
        public bool $roleRequiresMfa,
    ) {
        if ($this->id <= 0) {
            throw new \InvalidArgumentException('用户编号必须大于 0');
        }
    }
}
