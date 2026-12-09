<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Dictionary;

final class DictNode
{
    /** @param list<DictNode> $children */
    public function __construct(
        public readonly string $value,
        public readonly string $label,
        public readonly int $sort,
        public readonly array $children,
    ) {
    }
}
