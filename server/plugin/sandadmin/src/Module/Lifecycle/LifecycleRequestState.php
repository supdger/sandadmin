<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Lifecycle;

/** 生命周期申请单执行状态，取值与 sand_system_lifecycle_request.state 约束一致。 */
enum LifecycleRequestState: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Recovering = 'recovering';
    case Cancelled = 'cancelled';

    public function isTerminal(): bool
    {
        return $this === self::Succeeded || $this === self::Failed || $this === self::Cancelled;
    }
}
