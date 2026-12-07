<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/** 见证端尚未 seal 的窗口预留；超过预算后只能转冻结，不能自动撤销或降低水位。 */
final readonly class WitnessPending
{
    public function __construct(
        public string $operationId,
        public int $newUntilMs,
        public int $deadlineMonoMs,
    ) {
    }
}
