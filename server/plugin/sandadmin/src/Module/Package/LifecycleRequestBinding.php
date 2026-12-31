<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/**
 * 生命周期申请的安全与并发绑定：网页会话、权限版本、预期状态代次、
 * 申请理由与一次性 sudo 授权编号。CLI/部署申请没有这些绑定，字段保持空。
 */
final readonly class LifecycleRequestBinding
{
    public function __construct(
        public ?int $sessionId = null,
        public ?int $authzVersion = null,
        public ?int $expectedStateVersion = null,
        public ?string $reason = null,
        public ?int $approvalId = null,
    ) {
    }
}
