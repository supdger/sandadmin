<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

use Workerman\Timer;

/**
 * 非阻塞投递包装：投递耗时移出请求路径，存在与不存在账号的申请都立即得到同一响应。
 * 一次性定时器执行完即释放；凭据不进队列表、日志或常驻静态属性。
 */
final readonly class QueuedResetDelivery implements PasswordResetDelivery
{
    public function __construct(private readonly PasswordResetDelivery $inner)
    {
    }

    public function channel(): string
    {
        return $this->inner->channel();
    }

    public function available(): bool
    {
        return $this->inner->available();
    }

    public function sendResetProof(string $target, string $proof): void
    {
        try {
            Timer::add(0.05, function () use ($target, $proof): void {
                try {
                    $this->inner->sendResetProof($target, $proof);
                } catch (\Throwable $error) {
                    error_log('找回投递异常 ' . $error::class);
                }
            }, [], false);
        } catch (\RuntimeException) {
            $this->inner->sendResetProof($target, $proof);
        }
    }
}
