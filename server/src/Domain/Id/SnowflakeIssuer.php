<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Id;

/** 雪花编号发号口；生产实现必须接宿主受租约约束的统一发号器。 */
interface SnowflakeIssuer
{
    public function next(): int;
}
