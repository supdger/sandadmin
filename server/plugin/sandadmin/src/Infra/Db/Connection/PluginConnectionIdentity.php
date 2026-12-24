<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Infra\Db\Connection;

use Sandadmin\Domain\Plugin\PluginKernelIdentity;
use Sandadmin\Domain\Plugin\PluginRuntimeStatusInterface;
use Sandadmin\Domain\Plugin\PluginTrustedIdentityInterface;
use Sandadmin\Module\Package\PluginRegistry;

/**
 * 内核在插件执行入口注入的连接身份。
 * 外部调用方无法直接构造或签发，只能由 PluginExecutionScope 的类型化入口（HTTP/文件/任务/流式短期域）
 * 在「签发-调用登记处理器-吊销」原子序列内签发并自动吊销；
 * 注册表每次取用都复核身份归属本注册表绑定的执行域、当前执行有效且插件具备权威执行资格。
 */
final class PluginConnectionIdentity implements PluginTrustedIdentityInterface
{
    private function __construct(
        private readonly string $code,
        private readonly PluginExecutionEntrypoint $entrypoint,
        private readonly PluginRegistry $registry,
        private readonly PluginIdentityState $state,
        private readonly PluginExecutionScope $scope,
        private readonly int $stateVersion,
        private readonly PluginKernelIdentity $kernelIdentity,
    ) {
        if ($kernelIdentity->pluginCode !== $code) {
            throw new ConnectionAccessException('插件连接身份与内核身份主体混配');
        }
        if ($stateVersion > 0 && $kernelIdentity->pluginStateVersion > 0 && $kernelIdentity->pluginStateVersion !== $stateVersion) {
            throw new ConnectionAccessException('插件连接身份与内核身份状态版本混配');
        }
    }

    /**
     * @internal 仅供内核 PluginExecutionScope 类型化入口在原子序列内签发；必须出示当前执行域登记的能力令牌。
     */
    public static function issueFromKernel(
        string $code,
        PluginExecutionEntrypoint $entrypoint,
        PluginRegistry $registry,
        PluginIdentityState $state,
        PluginExecutionScope $scope,
        PluginExecutionGrant $grant,
        int $stateVersion,
        PluginKernelIdentity $kernelIdentity,
    ): self {
        if (!$scope->isActiveGrant($grant)) {
            throw new ConnectionAccessException('禁止绕过内核 PluginExecutionScope 伪造插件连接身份');
        }

        return new self($code, $entrypoint, $registry, $state, $scope, max(0, $stateVersion), $kernelIdentity);
    }

    public function isCurrentExecution(): bool
    {
        return $this->state->isActive();
    }

    /**
     * 权威执行资格复核：当账本实现 PluginRuntimeStatusInterface 时按 0 延迟执行资格
     * 与状态版本一致性判定，确保停用插件即使在已签发请求内再次取库也会立即被拒。
     */
    public function isExecutable(): bool
    {
        if (!$this->isCurrentExecution()) {
            return false;
        }
        if ($this->releaseId() === '' || $this->releaseId() !== $this->scope->assemblyReleaseId()) {
            return false;
        }
        if ($this->registry instanceof PluginRuntimeStatusInterface) {
            $snapshot = $this->registry->runtimeSnapshot($this->code);
            if (!$snapshot instanceof \Sandadmin\Domain\Plugin\PluginRuntimeSnapshot || !$snapshot->isExecutable()) {
                return false;
            }
            if ($snapshot->releaseId === '' || $snapshot->releaseId !== $this->releaseId()) {
                return false;
            }
            if ($this->stateVersion > 0 && $snapshot->stateVersion !== $this->stateVersion) {
                return false;
            }

            return true;
        }

        // 权威运行状态不可证明时 fail-closed，installedVersion 不作为执行资格证据。
        return false;
    }

    /** 兼容既有 ConnectionRegistry::pluginDatabase 校验入口，收口至权威执行资格判定。 */
    public function isInstalled(): bool
    {
        return $this->isExecutable();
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

    public function stateVersion(): int
    {
        return $this->stateVersion;
    }

    public function releaseId(): string
    {
        return $this->kernelIdentity->assemblyReleaseId;
    }

    public function kernelIdentity(): PluginKernelIdentity
    {
        return $this->kernelIdentity;
    }

    public function actorId(): string
    {
        return $this->kernelIdentity->actorId;
    }

    public function orgId(): int
    {
        return $this->kernelIdentity->orgId;
    }

    public function authzVersion(): int
    {
        return $this->kernelIdentity->authzVersion;
    }

    public function requestId(): string
    {
        return $this->kernelIdentity->requestId;
    }

    public function sessionId(): string
    {
        return $this->kernelIdentity->sessionId;
    }
}
