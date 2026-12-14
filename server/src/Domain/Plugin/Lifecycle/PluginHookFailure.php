<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin\Lifecycle;

/** 单个钩子的隔离失败；只留类名与消息，不把异常对象留在常驻进程报告里。 */
final readonly class PluginHookFailure
{
    public function __construct(
        public string $hookClass,
        public string $message,
    ) {
    }
}
