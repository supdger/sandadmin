<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin;

/** 宿主受控任务队列摘要查询接口（controlled_service），替代插件直查 sand_system_task_run。 */
interface HostTaskSummaryQueryInterface
{
    /**
     * @return array{
     *     queued_count: int,
     *     running_count: int,
     *     succeeded_count: int,
     *     failed_count: int,
     *     cancelled_count: int,
     *     expired_lease_count: int,
     *     dead_letter_count: int,
     *     items: list<array{id: string, type: string, state: string, progress: int, error_message: string, create_time: string}>
     * }
     */
    public function summary(int $recentLimit = 5): array;
}
