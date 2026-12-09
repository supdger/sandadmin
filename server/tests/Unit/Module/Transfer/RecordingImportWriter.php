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

    public int $failures = 0;

    public function write(array $rows, string $orgKey, string $kind): void
    {
        if ($this->failures > 0) {
            $this->failures--;
            throw new \RuntimeException('批次写入失败');
        }
        $this->batches[] = $rows;
    }
}
