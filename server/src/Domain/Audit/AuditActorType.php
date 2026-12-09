<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/** 审计操作人身份来源；anonymous 只用于登录前或身份尚未确认的认证事件。 */
enum AuditActorType: string
{
    case User = 'user';
    case Machine = 'machine';
    case System = 'system';
    case Anonymous = 'anonymous';
}
