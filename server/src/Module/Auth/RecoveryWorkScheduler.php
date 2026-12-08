<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

use Workerman\Timer;

/**
 * 找回申请投递前的查库、落票和发送整体移出请求路径。一次性定时器结束即释放；
 * 进程外测试环境没有事件循环时退回同步执行，账号、验证码和令牌不写日志。
 */
final class RecoveryWorkScheduler
{
    public function defer(RecoveryWork $work): void
    {
        try {
            Timer::add(0.01, function () use ($work): void {
                $this->runSafely($work);
            }, [], false);
        } catch (\RuntimeException) {
            $this->runSafely($work);
        }
    }

    private function runSafely(RecoveryWork $work): void
    {
        try {
            $work->run();
        } catch (\Throwable $error) {
            error_log('找回申请处理异常 ' . $error::class);
        }
    }
}
