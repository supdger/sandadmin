<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

/**
 * SandAI 持续增长表的应用层发号端口。生产实现必须是宿主租约雪花发号器，
 * 测试可注入确定序列；返回值是 64 位正整数，接口输出时转字符串。
 */
interface AiIdSource
{
    public function next(): int;
}
