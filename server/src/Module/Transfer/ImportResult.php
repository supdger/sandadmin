<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

final class ImportResult
{
    /**
     * @param list<ImportIssue> $issues
     */
    public function __construct(
        public readonly int $rowsRead,
        public readonly int $rowsAccepted,
        public readonly int $rowsDuplicate,
        public readonly int $batchCount,
        public readonly array $issues,
    ) {
    }

    public function hasErrors(): bool
    {
        return $this->issues !== [];
    }

    /** @return list<array{line: int, field: string, code: string, message: string}> */
    public function issueList(): array
    {
        $issues = [];
        foreach ($this->issues as $issue) {
            $issues[] = $issue->toArray();
        }

        return $issues;
    }
}
