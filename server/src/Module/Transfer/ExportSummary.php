<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

final class ExportSummary
{
    /** @param list<string> $columns */
    public function __construct(
        public readonly int $rowsWritten,
        public readonly int $batchCount,
        public readonly array $columns,
    ) {
    }
}
