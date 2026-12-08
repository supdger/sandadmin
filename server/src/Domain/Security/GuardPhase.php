<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Security;

/** 防爆破主体当前所处阶段。 */
enum GuardPhase: string
{
    case Clear = 'clear';
    case Cooling = 'cooling';
    case Locked = 'locked';
}
