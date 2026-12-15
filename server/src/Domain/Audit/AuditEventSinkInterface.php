<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Audit;

/**
 * 审计落盘端口。appendBatch 必须同事务、同原子批次追加：要么全写入并推进链头，
 * 要么全失败；返回前必须完成持久提交，禁止把外层未提交事务/保存点当作确认，
 * 禁止逐条部分成功后吞错。实现可换库表、列式库、搜索引擎或 WORM。
 */
interface AuditEventSinkInterface
{
    /** @param list<AuditEvent> $events */
    public function appendBatch(array $events): void;
}
