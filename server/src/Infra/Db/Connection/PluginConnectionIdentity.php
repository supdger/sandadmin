<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

use Sandadmin\Module\Package\PluginRegistry;

/**
 * 内核在插件执行入口注入的连接身份。
 * 外部调用方无法直接构造或签发，只能由内核 PluginExecutionScope::execute() 在受控边界内签发并自动吊销；
 * 注册表每次取用都复核身份有效且插件仍处于内核 installed 状态。
 */
final class PluginConnectionIdentity
{
    private function __construct(
        private readonly string $code,
        private readonly PluginRegistry $registry,
        private readonly PluginIdentityState $state,
    ) {
    }

    /**
     * @internal 仅供内核 PluginExecutionScope::execute() 签发；通过调用栈验证禁止外部伪造。
     */
    public static function issueFromKernel(
        string $code,
        PluginRegistry $registry,
        PluginIdentityState $state,
        PluginExecutionScope $scope,
    ): self {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
        $callerClass = $trace[1]['class'] ?? null;
        if ($callerClass !== PluginExecutionScope::class) {
            throw new ConnectionAccessException('禁止绕过内核 PluginExecutionScope 伪造插件连接身份');
        }
        // 显式引用 $scope 确保调用方确实持有内核执行域实例
        unset($scope);

        return new self($code, $registry, $state);
    }

    public function isCurrentExecution(): bool
    {
        return $this->state->isActive();
    }

    public function isInstalled(): bool
    {
        return $this->registry->installedVersion($this->code) !== null;
    }

    public function code(): string
    {
        return $this->code;
    }
}
