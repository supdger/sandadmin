<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Resilience;

/** 熔断器打开或半开名额已满时的快速失败异常。 */
final class CircuitOpenException extends \RuntimeException
{
    public function __construct(
        public readonly string $circuit,
        public readonly int $retryAfterMs,
    ) {
        parent::__construct('下游依赖暂时不可用，请稍后再试');
    }
}
