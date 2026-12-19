<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Ai;

use Sandadmin\Infra\Http\SseUpstreamConnection;

/** 多轮工具调用间共享当前上游连接；定时器与关流监听始终操作最新一轮。 */
final class AiUpstreamConnectionHolder
{
    public ?SseUpstreamConnection $connection = null;
}
