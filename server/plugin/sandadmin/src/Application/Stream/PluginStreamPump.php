<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Application\Stream;

use Sandadmin\Domain\Stream\StreamCloseReason;
use Sandadmin\Domain\Stream\StreamEvent;
use Sandadmin\Domain\Stream\StreamTicker;

/**
 * 插件 SSE 的生产方：按拍执行宿主登记的流式短期操作并写出事件，每拍都重新核验权限、
 * 插件状态与装配代次。操作入参为 {cursor}，返回 {events: [{id, event, data}], done?: bool}。
 */
final class PluginStreamPump
{
    private const INTERVAL_SECONDS = 1.0;

    private function __construct()
    {
    }

    public static function attach(StreamSession $session, StreamTicker $ticker, string $operationKey, string $cursor): void
    {
        // 开流即被撤权/停用时会话已关，关闭监听不会再触发，不能挂定时器。
        if ($session->isClosed()) {
            return;
        }
        $pull = static function () use ($session, $operationKey, &$cursor): void {
            // 背压时不取数：游标不前进，恢复后从原位置继续，不丢事件。
            if ($session->closeReason() !== null || $session->isPaused()) {
                return;
            }
            try {
                $batch = $session->runScopedOperation($operationKey, ['cursor' => $cursor]);
                if (!is_array($batch) || !is_array($batch['events'] ?? null)) {
                    throw new \RuntimeException('plugin stream operation must return an events list');
                }
                foreach ($batch['events'] as $event) {
                    if (!is_array($event) || !is_string($event['id'] ?? null)
                        || !is_string($event['event'] ?? null) || !is_string($event['data'] ?? null)) {
                        throw new \RuntimeException('plugin stream event shape is invalid');
                    }
                    if (!$session->send(new StreamEvent($event['id'], $event['event'], $event['data']))) {
                        return;
                    }
                    $cursor = $event['id'];
                }
                if (($batch['done'] ?? false) === true) {
                    $session->close(StreamCloseReason::Completed);
                }
            } catch (\Throwable $error) {
                // 撤权/停用已由会话按自身原因关流，这里只兜底其余失败。
                error_log('plugin stream operation failed ' . $error::class . ': ' . $error->getMessage());
                $session->close(StreamCloseReason::Failed);
            }
        };
        // 首拍走定时器：事件帧必须排在控制器返回的 SSE 响应头之后。
        $first = $ticker->after(0.001, $pull);
        $repeat = $ticker->every(self::INTERVAL_SECONDS, $pull);
        $session->addCloseListener(static function () use ($ticker, $first, $repeat): void {
            $ticker->cancel($first);
            $ticker->cancel($repeat);
        });
    }
}
