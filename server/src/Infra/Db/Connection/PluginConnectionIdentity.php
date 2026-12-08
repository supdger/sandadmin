<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

use Sandadmin\Module\Package\PluginRegistry;

/**
 * 内核在插件执行入口注入的连接身份。
 * 外部调用方无法直接构造或签发，只能由宿主受信任调度内核经 PluginExecutionScope::dispatch() 签发并自动吊销；
 * 注册表每次取用都复核身份归属本注册表绑定的执行域、当前执行有效且插件仍处于内核 installed 状态。
 */
final class PluginConnectionIdentity
{
    private function __construct(
        private readonly string $code,
        private readonly PluginExecutionEntrypoint $entrypoint,
        private readonly PluginRegistry $registry,
        private readonly PluginIdentityState $state,
        private readonly PluginExecutionScope $scope,
    ) {
    }

    /**
     * @internal 仅供内核 PluginExecutionScope::dispatch() 签发；必须出示当前执行域登记的能力令牌。
     */
    public static function issueFromKernel(
        string $code,
        PluginExecutionEntrypoint $entrypoint,
        PluginRegistry $registry,
        PluginIdentityState $state,
        PluginExecutionScope $scope,
        PluginExecutionGrant $grant,
    ): self {
        if (!$scope->isActiveGrant($grant)) {
            throw new ConnectionAccessException('禁止绕过内核 PluginExecutionScope 伪造插件连接身份');
        }

        return new self($code, $entrypoint, $registry, $state, $scope);
    }

    public function isCurrentExecution(): bool
    {
        return $this->state->isActive();
    }

    public function isInstalled(): bool
    {
        return $this->registry->installedVersion($this->code) !== null;
    }

    public function belongsTo(PluginExecutionScope $scope): bool
    {
        return $this->scope === $scope;
    }

    public function entrypoint(): PluginExecutionEntrypoint
    {
        return $this->entrypoint;
    }

    public function code(): string
    {
        return $this->code;
    }
}
