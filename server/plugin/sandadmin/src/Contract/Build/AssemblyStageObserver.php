<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Contract\Build;

/**
 * 不可变装配构建阶段观察者（用于可观测性与测试故障注入，避免动态 callable 调用）。
 */
interface AssemblyStageObserver
{
    public function onMemberWritten(string $member): void;
}
