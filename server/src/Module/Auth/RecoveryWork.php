<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

/** 可延迟执行的找回申请工作；实现类不得保存明文令牌到日志或静态属性。 */
interface RecoveryWork
{
    public function run(): void;
}
