<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

/** 唯一生命周期认领执行入口；网页 Worker 与 CLI 都只能经此入口认领。 */
interface LifecycleClaimExecutor
{
    /** @return array{claimed: bool, task: ?LifecycleTask, result: mixed} */
    public function claimAndExecute(?string $publicId = null): array;
}
