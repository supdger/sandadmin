<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Id;

/** 节点条件写结果：updated=false 表示条件冲突；提交未知不会构造本对象而是抛异常。 */
final readonly class IdNodeWrite
{
    public function __construct(
        public bool $updated,
        public IdClockSample $sample,
        public string $sessionId,
        public IdNodeTarget $target,
    ) {
    }
}
