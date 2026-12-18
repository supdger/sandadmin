<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace app\process;

use plugin\sandadmin\process\Task;
use Workerman\Timer;

/**
 * 0.x 定时任务进程的降级外壳：数据库不可达时保持 worker 存活并低频重试，
 * 不让旧插件在构造函数里触库失败后进入无限重启。
 */
final class LegacyCrontabWorker
{
    private ?Task $delegate = null;

    private bool $started = false;

    private ?string $failure = null;

    public function onWorkerStart(object $worker): void
    {
        Timer::add(10.0, function (): void {
            $this->startWhenReady();
        });
        $this->startWhenReady();
    }

    private function startWhenReady(): void
    {
        if ($this->started) {
            return;
        }
        try {
            if (!$this->delegate instanceof Task) {
                $this->delegate = new Task();
            }
            $this->delegate->onWorkerStart();
            $this->started = true;
            $this->failure = null;
        } catch (\Throwable $error) {
            // 旧定时任务是 0.x 兼容能力，不能反过来拖垮 1.x 宿主；错误签名变化才再次写日志。
            $signature = $error::class . ': ' . $error->getMessage();
            if ($signature !== $this->failure) {
                error_log('[sandadmin] 旧定时任务暂不可用，10 秒后重试：' . $error->getMessage());
                $this->failure = $signature;
            }
        }
    }
}
