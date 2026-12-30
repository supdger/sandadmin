<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Package;

use Sandadmin\Contract\Generated\ErrorCodeRegistry;

/**
 * 租约心跳：执行器会长时间阻塞在单条迁移 SQL 里，进程内定时器触发不了，
 * 所以 fork 一个只做续租的子进程。子进程绝不触碰继承来的连接，
 * 退出一律 SIGKILL 自身（不跑析构，避免关掉父进程共享的套接字）；父进程消失即随之退出。
 */
final class LeaseHeartbeat
{
    private ?int $childPid = null;

    public static function supported(): bool
    {
        return function_exists('pcntl_fork') && function_exists('pcntl_waitpid')
            && function_exists('posix_kill') && function_exists('posix_getppid');
    }

    /** @param \Closure(): bool $renew 返回 false 表示租约已不可续，心跳结束 */
    public function start(\Closure $renew, int $intervalMs): void
    {
        $this->stop();
        $parentPid = (int) getmypid();
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new LifecycleException(ErrorCodeRegistry::LIFECYCLE_LEASE_LOST, 'lease', ['heartbeat fork failed']);
        }
        if ($pid === 0) {
            $this->beat($renew, $intervalMs, $parentPid);
        }
        $this->childPid = $pid;
    }

    public function running(): bool
    {
        return $this->childPid !== null;
    }

    public function stop(): void
    {
        if ($this->childPid === null) {
            return;
        }
        $pid = $this->childPid;
        $this->childPid = null;
        posix_kill($pid, SIGKILL);
        $status = 0;
        pcntl_waitpid($pid, $status);
    }

    /** @param \Closure(): bool $renew */
    private function beat(\Closure $renew, int $intervalMs, int $parentPid): never
    {
        try {
            // 子进程里回收垃圾会析构继承来的连接对象
            gc_disable();
            $next = hrtime(true) + $intervalMs * 1_000_000;
            while (posix_getppid() === $parentPid) {
                usleep(100_000);
                if (hrtime(true) < $next) {
                    continue;
                }
                if (!$renew->__invoke()) {
                    break;
                }
                $next = hrtime(true) + $intervalMs * 1_000_000;
            }
        } finally {
            posix_kill((int) getmypid(), SIGKILL);
            exit(1);
        }
    }
}
