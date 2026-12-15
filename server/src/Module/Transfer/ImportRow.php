<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

final class ImportRow
{
    /**
     * @param array<string, mixed> $values
     */
    public function __construct(
        public readonly int $line,
        public readonly array $values,
        public readonly int $bytes,
        public readonly ?string $source = null,
    ) {
    }
}
