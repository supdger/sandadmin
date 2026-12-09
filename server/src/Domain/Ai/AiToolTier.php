<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

enum AiToolTier: string
{
    case Read = 'read';
    case Write = 'write';
    case HighRisk = 'high_risk';
}
