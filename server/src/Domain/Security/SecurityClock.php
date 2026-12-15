<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/** 安全组件的时间口：测试固定时间，运行实现恒为 UTC。 */
interface SecurityClock
{
    public function now(): \DateTimeImmutable;
}
