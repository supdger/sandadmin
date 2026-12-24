<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

/**
 * 插件任务处理器已开始执行后抛出 PluginDisabledException 的边界证据。
 * 只由 PluginExecutionScope::dispatchTask 在处理器调用内层包装抛出，原异常经 previous 保留；
 * 与执行前资格核验抛出的未包装 PluginDisabledException 严格区分，
 * 执行器据此按 handler_failed 终态处理，绝不把已运行的任务释放回队列。
 */
final class PluginHandlerDisabledException extends \RuntimeException
{
    public function __construct(
        public readonly string $pluginCode,
        \Throwable $previous,
    ) {
        parent::__construct('插件任务处理器执行中抛出停用异常', 0, $previous);
    }
}
