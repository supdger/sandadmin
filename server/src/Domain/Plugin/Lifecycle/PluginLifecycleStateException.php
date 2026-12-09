<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin\Lifecycle;

/** 非法状态跳转；这类失败说明调用方违反状态机，不能按业务失败静默放行。 */
final class PluginLifecycleStateException extends \LogicException
{
}
