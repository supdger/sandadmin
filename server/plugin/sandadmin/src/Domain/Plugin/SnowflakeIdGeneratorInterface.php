<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin;

/** 宿主受控雪花发号接口（controlled_service），替代插件直接依赖内核 Infra\Id 实现。 */
interface SnowflakeIdGeneratorInterface
{
    public function nextId(): int;

    public function nextIdString(): string;
}
