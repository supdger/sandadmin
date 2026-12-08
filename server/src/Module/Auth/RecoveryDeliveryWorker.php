<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Auth;

use Channel\Client;
use Workerman\Timer;

/** 找回投递专用进程：SMTP/短信网关的阻塞网络 I/O 不进入 HTTP worker。 */
final class RecoveryDeliveryWorker
{
    /** @var array<string, PasswordResetDelivery> */
    private array $deliveries = [];

    private readonly ?RecoveryQueueCipher $cipher;

    /** @param list<PasswordResetDelivery>|null $deliveries */
    public function __construct(?array $deliveries = null, ?RecoveryQueueCipher $cipher = null)
    {
        $this->cipher = $cipher ?? RecoveryQueueCipher::fromEnvironment();
        foreach ($deliveries ?? [EmailResetDelivery::fromConfig(), WebhookSmsDelivery::fromConfig()] as $delivery) {
            if ($delivery->available()) {
                $this->deliveries[$delivery->channel()] = $delivery;
            }
        }
    }

    public function onWorkerStart(object $worker): void
    {
        if ($this->deliveries === []) {
            return;
        }
        Client::connect('127.0.0.1', self::resolveChannelPort());
        $this->watchQueue();
        // Channel 客户端重连时只恢复事件订阅，不恢复队列 watcher；周期重挂保证恢复消费。
        Timer::add(1.0, function (): void {
            $this->watchQueue();
        });
    }

    private function watchQueue(): void
    {
        Client::watch(QueuedResetDelivery::QUEUE, function (mixed $data): void {
            $this->handle($data);
        });
    }

    public function handle(mixed $data): void
    {
        if (!is_array($data) || $this->cipher === null) {
            return;
        }
        $envelope = $data['envelope'] ?? '';
        if (!is_string($envelope)) {
            return;
        }
        $payload = $this->cipher->open($envelope);
        if ($payload === null) {
            return;
        }
        $channel = $payload['channel'];
        $target = $payload['target'];
        $proof = $payload['proof'];
        $delivery = $this->deliveries[$channel] ?? null;
        if (!$delivery instanceof PasswordResetDelivery || !$delivery->available()) {
            return;
        }
        try {
            $delivery->sendResetProof($target, $proof);
        } catch (\Throwable $error) {
            error_log('找回投递异常 ' . $error::class);
        }
    }

    private static function resolveChannelPort(): int
    {
        $value = function_exists('env') ? env('SANDADMIN_CHANNEL_PORT', 2206) : getenv('SANDADMIN_CHANNEL_PORT');
        $port = is_numeric($value) ? (int) $value : 2206;

        return max(1, $port);
    }
}
