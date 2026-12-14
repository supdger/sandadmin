<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

/**
 * 导入批次写入契约。实现方必须按传入组织落库，并保证一次 write 内的批次整体成功或整体失败。
 *
 * @phpstan-import-type ImportValue from ImportField
 */
interface ImportBatchWriter
{
    /** @param list<array<string, ImportValue>> $rows */
    public function write(array $rows, string $orgKey, string $kind): void;
}
