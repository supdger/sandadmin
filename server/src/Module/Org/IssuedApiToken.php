<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Org;

/** 机器令牌明文只在签发响应出现一次；落库与日志只许使用摘要。 */
final readonly class IssuedApiToken
{
    public function __construct(
        public int $id,
        public string $token,
    ) {
    }
}
