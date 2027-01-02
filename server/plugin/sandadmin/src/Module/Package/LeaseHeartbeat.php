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
    private const STALL_SECONDS = 10;

    private ?int $childPid = null;

    /** @param int<1, max> $stallSeconds 单次续租最多卡多久，超过即由系统信号终止子进程 */
    public function __construct(private readonly int $stallSeconds = self::STALL_SECONDS)
    {
    }

    public static function supported(): bool
    {
        return function_exists('pcntl_fork') && function_exists('pcntl_waitpid')
            && function_exists('pcntl_alarm') && function_exists('pcntl_signal')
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
            // 父进程的处理函数会被继承，必须换回默认动作才能在阻塞调用里直接终止
            pcntl_signal(SIGALRM, SIG_DFL);
            $next = hrtime(true) + $intervalMs * 1_000_000;
            while (posix_getppid() === $parentPid) {
                usleep(100_000);
                if (hrtime(true) < $next) {
                    continue;
                }
                // 子进程继承了父进程的连接与文件锁。父进程死在持锁途中时，续租会等那把锁，
                // 而锁要等子进程退出才释放；限时退出后后继才能接管。
                pcntl_alarm($this->stallSeconds);
                $alive = $renew->__invoke();
                pcntl_alarm(0);
                if (!$alive) {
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
