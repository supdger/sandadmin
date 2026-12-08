<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

use Channel\Client;

/**
 * 队列化投递包装：投递耗时移出 HTTP worker，存在与不存在账号的申请都立即得到同一响应。
 * 凭据只经本机内存队列交给专用投递进程，不进队列表、日志或常驻静态属性。
 */
final readonly class QueuedResetDelivery implements PasswordResetDelivery
{
    public const QUEUE = 'sandadmin_recovery_delivery';

    public function __construct(private readonly PasswordResetDelivery $inner)
    {
    }

    public function channel(): string
    {
        return $this->inner->channel();
    }

    public function available(): bool
    {
        return $this->inner->available() && RecoveryQueueCipher::fromEnvironment() !== null;
    }

    public function sendResetProof(string $target, string $proof): void
    {
        if (!self::runsInsideWorker()) {
            $this->inner->sendResetProof($target, $proof);
            return;
        }
        $cipher = RecoveryQueueCipher::fromEnvironment();
        if ($cipher === null) {
            error_log('找回投递排队异常 队列密钥未配置');
            return;
        }
        try {
            Client::connect('127.0.0.1', self::resolveChannelPort());
            Client::enqueue(self::QUEUE, [
                'envelope' => $cipher->seal($this->inner->channel(), $target, $proof),
            ]);
        } catch (\Throwable $error) {
            error_log('找回投递排队异常 ' . $error::class);
        }
    }

    private static function runsInsideWorker(): bool
    {
        return in_array(PHP_SAPI, ['cli', 'micro'], true) && class_exists(\Workerman\Worker::class, false);
    }

    private static function resolveChannelPort(): int
    {
        $value = function_exists('env') ? env('SANDADMIN_CHANNEL_PORT', 2206) : getenv('SANDADMIN_CHANNEL_PORT');
        $port = is_numeric($value) ? (int) $value : 2206;

        return max(1, $port);
    }
}
