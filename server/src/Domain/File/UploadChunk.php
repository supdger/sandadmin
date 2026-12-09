<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\File;

use Sandadmin\Application\Error\ErrorText;

/** 已接收分片的校验账本；重复分片只有同尺寸同哈希才幂等。 */
final readonly class UploadChunk
{
    public function __construct(
        public int $index,
        public int $sizeBytes,
        public string $sha256,
    ) {
        if ($this->index < 0 || $this->sizeBytes < 1 || preg_match('/\A[0-9a-f]{64}\z/', $this->sha256) !== 1) {
            throw new \InvalidArgumentException(ErrorText::detail('chunk_ledger_format_invalid'));
        }
    }
}
