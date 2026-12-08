<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/** 单个 AI 工具的执行端口；只有经沙箱校验后的参数才会传进来。 */
interface AiToolHandler
{
    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    public function handle(AiToolContext $context, array $arguments): array;
}
