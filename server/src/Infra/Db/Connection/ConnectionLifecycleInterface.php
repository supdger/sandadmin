<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

/** 执行单元连接边界：HTTP、任务、定时器和 CLI 显式开始与收尾。 */
interface ConnectionLifecycleInterface
{
    /** 新执行单元开始：重置探活标记，不提前建立任何数据库连接。 */
    public function beginUse(): void;

    /** 收尾清理本执行单元实际触达的连接；一个连接失败不得中断其余连接清理。 */
    public function assertNoTransactions(): void;
}
