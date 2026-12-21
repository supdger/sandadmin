<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Stream;

/** 流式会话取消状态机：Active -> Cancelling -> Cancelled。 */
enum StreamCancellationState: string
{
    case Active = 'active';
    case Cancelling = 'cancelling';
    case Cancelled = 'cancelled';
}
