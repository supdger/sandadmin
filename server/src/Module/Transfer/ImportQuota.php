<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

use Sandadmin\Application\Error\ErrorText;

final class ImportQuota
{
    public function __construct(
        public readonly int $maxBytes,
        public readonly int $maxRows,
        public readonly int $batchSize,
        public readonly int $maxIssues = 1000,
    ) {
        if ($maxBytes < 1 || $maxRows < 1 || $batchSize < 1 || $maxIssues < 1) {
            throw new \InvalidArgumentException(ErrorText::detail('import_quota_batch_positive_integer_required'));
        }
    }

    public function checkBytes(int $bytes): void
    {
        if ($bytes > $this->maxBytes) {
            throw TransferException::quotaBytes($this->maxBytes);
        }
    }

    public function checkRows(int $rows): void
    {
        if ($rows > $this->maxRows) {
            throw TransferException::quotaRows($this->maxRows);
        }
    }

    public function checkIssues(int $issues): void
    {
        if ($issues > $this->maxIssues) {
            throw TransferException::quotaIssues($this->maxIssues);
        }
    }
}
