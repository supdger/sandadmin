<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

final class ExportRequest
{
    public function __construct(
        public readonly string $orgKey,
        public readonly int $batchSize = 500,
    ) {
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,62}\z/', $orgKey) !== 1) {
            throw TransferException::badValue('org_key', '组织标识格式非法');
        }
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('导出批大小必须为正整数');
        }
    }
}
