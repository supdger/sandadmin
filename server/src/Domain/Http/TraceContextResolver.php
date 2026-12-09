<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Http;

/**
 * 出站追踪上下文解析端口。resolve() 优先续接合法入站 traceparent；
 * Task/CLI 无请求上下文但有已绑定任务 trace_id 时续接该任务链路，
 * 否则返回 null 由调用方生成；requestId() 提供出站 X-Request-Id，
 * 无任何上下文（Task/CLI）时自行生成新 id。
 */
interface TraceContextResolver
{
    public function resolve(): ?TraceContext;

    public function requestId(): string;
}
