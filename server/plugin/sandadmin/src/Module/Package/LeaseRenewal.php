<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Infra\Lock\DatabaseLease;
use Sandadmin\Infra\Lock\DatabaseLeaseLock;
use Sandadmin\Infra\Lock\LockUnavailable;

/** 心跳子进程独占的续租动作：在独立连接上反复延长同一张租约。 */
final class LeaseRenewal
{
    private ?DatabaseLeaseLock $lock = null;

    /** @param \Closure(): DatabaseLeaseLock $lockFactory */
    public function __construct(
        private readonly \Closure $lockFactory,
        private DatabaseLease $lease,
    ) {
    }

    /** 返回 false 表示租约已过期或易主，不再续租。 */
    public function renew(): bool
    {
        try {
            $this->lock ??= ($this->lockFactory)();
            $this->lease = $this->lock->renew($this->lease);
        } catch (LockUnavailable $error) {
            // 会话或提交结果类错误下一拍换新连接重试，旧会话的等待上限可能已丢失
            $this->lock = null;

            return !in_array($error->reason(), ['expired', 'fence_mismatch'], true);
        } catch (\Throwable) {
            $this->lock = null;

            return true;
        }

        return true;
    }
}
