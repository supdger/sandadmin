<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Transfer;

use Sandadmin\Module\Transfer\ImportBatchWriter;

final class RecordingImportWriter implements ImportBatchWriter
{
    /** @var list<list<array<string, mixed>>> */
    public array $batches = [];

    public function write(array $rows, string $orgKey, string $kind): void
    {
        $this->batches[] = $rows;
    }
}
