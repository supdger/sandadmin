<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Domain\Plugin\Lifecycle;

/**
 * 升级中断现场的文件对齐结果。packageCompleted 为真表示包文件与安装账本
 * 已越过可回滚点，生命周期账本只能向前收尾；为假表示已回升级前版本。
 */
final readonly class UpgradeRecoveryResult
{
    /** @param list<string> $notes */
    public function __construct(
        public bool $packageCompleted,
        public array $notes = [],
    ) {
    }
}
