<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

/**
 * 过期执行器接管裁决枚举。
 */
enum TakeoverDecision: string
{
    case AllowTakeover = 'allow_takeover';
    case DenyStillActive = 'deny_still_active';
    case ManualRecovery = 'manual_recovery';
}
