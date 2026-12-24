<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Lifecycle;

/**
 * 独立生命周期业务执行器契约。
 * 由 LifecycleWorker 在认领申请单并复核申请人资格后调用，网页进程严禁直接调用。
 */
interface LifecycleHandler
{
    /**
     * 执行单条生命周期申请。
     *
     * @param array<string, mixed> $requestRow sand_system_lifecycle_request 行数据
     *
     * @return array{ok: bool, stage: string, error_code: ?string, error_message: ?string, rolled_back: bool}
     */
    public function execute(array $requestRow): array;
}
