<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/** 一次已成功安全变更的审计事实；对象不承载口令、密钥、验证码或恢复码。 */
final readonly class SecurityAuditEvent
{
    public function __construct(
        public int $actorId,
        public string $actorName,
        public string $action,
        public string $actionText,
        public int $targetUserId,
        public string $targetLabel,
        public string $requestId,
        public ?string $ip,
        public ?string $deviceLabel,
    ) {
        if ($this->actorId <= 0 || $this->targetUserId <= 0) {
            throw new \InvalidArgumentException('审计对象编号必须大于 0');
        }
        if ($this->actorName === '' || $this->action === '' || $this->actionText === '' || $this->targetLabel === '' || $this->requestId === '') {
            throw new \InvalidArgumentException('审计事实字段不能为空');
        }
    }
}
