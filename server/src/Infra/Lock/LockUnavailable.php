<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Lock;

/**
 * 锁不可用：授予、续租、释放或 fencing 核验出现错误、结果不明或越权时抛出。
 * reason 取固定原因串，调用侧按原因决定告警与放弃路径，不重放业务写入。
 */
final class LockUnavailable extends \RuntimeException
{
    public function __construct(
        private readonly string $reason,
        string $message = '',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message === '' ? $reason : $message, 0, $previous);
    }

    /** 固定原因串：unregistered/frozen/expired/fence_mismatch/commit_unknown/release_unknown/grant_unknown/cross_backend/operation_timeout/session_broken。 */
    public function reason(): string
    {
        return $this->reason;
    }
}
