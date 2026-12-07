<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

/**
 * 进程内已使用连接的执行单元边界（B2 草案）：HTTP、任务、定时器和 CLI 各自显式调用。
 * 实现只清理本执行单元实际触达的逻辑连接；单个连接清理失败不得中断其余连接清理，
 * 业务异常与各连接清理异常分别记录，不把清理异常覆盖成业务结果。
 */
interface ConnectionLifecycleInterface
{
    /** 新执行单元开始：重置探活标记，不提前建立任何数据库连接。 */
    public function beginUse(): void;

    /**
     * 执行单元收尾：断言没有事务和会话锁残留；发现残留先按该连接语义回滚或弃用，
     * 再让当前执行单元失败。提交结果不明的写入禁止自动重放。
     */
    public function assertNoTransactions(): void;
}
