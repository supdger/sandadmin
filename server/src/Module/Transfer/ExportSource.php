<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Transfer;

/** 游标分批导出数据源；实现必须按 orgKey 限定查询，不得一次取回全量结果。 */
interface ExportSource
{
    public function orgKey(): string;

    public function batch(?string $cursor, int $limit): ExportBatch;
}
