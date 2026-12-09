<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Ai;

final readonly class AiRenderedPrompt
{
    public function __construct(
        public string $name,
        public int $version,
        public string $content,
    ) {
        if ($name === '' || $version < 1 || $content === '') {
            throw new \InvalidArgumentException('渲染结果不能为空');
        }
    }
}
