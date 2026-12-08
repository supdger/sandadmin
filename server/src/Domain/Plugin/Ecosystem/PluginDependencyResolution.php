<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin\Ecosystem;

/** 依赖解析结果：loadOrder 只有 problems 为空时才是可执行顺序。 */
final readonly class PluginDependencyResolution
{
    /**
     * @param list<string> $loadOrder
     * @param list<string> $problems
     */
    public function __construct(
        public array $loadOrder,
        public array $problems,
    ) {
    }

    public function ok(): bool
    {
        return $this->problems === [];
    }
}
