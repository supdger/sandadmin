<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/** 执行前复核申请绑定的真实会话与授权版本；返回契约错误码，null 表示放行。 */
interface LifecycleExecutionAuthorizer
{
    public function authorizationError(LifecycleTask $task): ?string;
}
