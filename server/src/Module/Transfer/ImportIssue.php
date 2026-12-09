<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

final class ImportIssue
{
    public function __construct(
        public readonly int $line,
        public readonly string $field,
        public readonly string $code,
        public readonly string $message,
    ) {
    }

    /** @return array{line: int, field: string, code: string, message: string} */
    public function toArray(): array
    {
        return [
            'line' => $this->line,
            'field' => $this->field,
            'code' => $this->code,
            'message' => $this->message,
        ];
    }
}
